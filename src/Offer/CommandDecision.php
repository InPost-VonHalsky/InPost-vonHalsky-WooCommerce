<?php
/**
 * The asynchronous command state machine (F09).
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Offer;

defined( 'ABSPATH' ) || exit;

/**
 * Decides what to do about an in-flight offer command, as a pure function.
 *
 * Creating an offer is asynchronous: POST returns an offerId AND a commandId, and the command's real outcome
 * arrives only when you poll it. Four things can come back, and each demands something different:
 *
 *   SUCCESS  the offer exists      -> finalise, reset the retry counter, refresh from the API
 *   PENDING  still processing      -> wait; touch nothing
 *   FAILURE  the offer was NEVER   -> discard the offer id we optimistically stored, count the attempt,
 *            created                  and either resubmit or give up
 *   (error)  we could not ask      -> wait; explicitly do NOT count this against the retry budget
 *
 * That last distinction is the one worth being careful about. A network blip while polling is not the
 * offer failing, and charging it to the retry counter means a few minutes of API trouble can exhaust the
 * budget and permanently park a perfectly good offer in ERROR_NOT_CREATED.
 *
 * **The PrestaShop port does not implement any of this.** Its getOfferCommandStatus() is dead code, it has
 * no command columns, and it relies on re-ticking a `require_api_sync` flag — so a create that failed is
 * indistinguishable from one still in flight, and a genuinely broken offer is retried forever. That gap is
 * documented as its single biggest functional shortfall, which is why this exists as its own tested class
 * rather than as branches inside a cron method.
 *
 * Pure and static: no HTTP, no database, no WordPress. Given a poll result and a retry count, it returns
 * what should happen. The caller performs it.
 */
final class CommandDecision {

	/** Command finished successfully. */
	public const FINALISE = 'finalise';

	/** Still in flight; check again next run. */
	public const WAIT = 'wait';

	/** Failed, budget remains: resubmit as a fresh create. */
	public const RETRY = 'retry';

	/** Failed, budget exhausted: park for manual attention. */
	public const GIVE_UP = 'give_up';

	/** The command id is unusable; stop tracking it. */
	public const ABANDON = 'abandon';

	/** Command statuses as the API reports them. */
	public const STATUS_PENDING = 'PENDING';
	public const STATUS_SUCCESS = 'SUCCESS';
	public const STATUS_FAILURE = 'FAILURE';

	/**
	 * Default retry budget, matching the source module's create_command_max_retries.
	 */
	public const DEFAULT_MAX_RETRIES = 3;

	/**
	 * Decide what to do.
	 *
	 * @param string|null $command_status Status from the API, or null when the poll itself failed.
	 * @param int         $retry_count    Attempts already charged for this offer.
	 * @param int         $max_retries    Retry budget.
	 * @param bool        $poll_succeeded Whether the poll call itself completed.
	 *
	 * @return array{action:string, retry_count:int, reason:string, clear_offer_id:bool, counts_attempt:bool}
	 */
	public static function decide(
		?string $command_status,
		int $retry_count,
		int $max_retries = self::DEFAULT_MAX_RETRIES,
		bool $poll_succeeded = true
	): array {
		$retry_count = max( 0, $retry_count );
		$max_retries = max( 0, $max_retries );

		// The poll failed — we learned nothing about the command.
		if ( ! $poll_succeeded ) {
			return self::result( self::WAIT, $retry_count, 'poll_failed', false, false );
		}

		$status = null === $command_status ? '' : strtoupper( trim( $command_status ) );

		if ( self::STATUS_SUCCESS === $status ) {
			// Reset the counter: this offer is done, and a future update should start with a clean budget.
			return self::result( self::FINALISE, 0, 'success', false, false );
		}

		if ( self::STATUS_PENDING === $status || '' === $status ) {
			// An empty status is treated as pending rather than as failure. The API occasionally answers a
			// freshly-created command with no status field, and assuming failure there would discard an
			// offer id that is about to become valid.
			return self::result( self::WAIT, $retry_count, '' === $status ? 'status_absent' : 'pending', false, false );
		}

		if ( self::STATUS_FAILURE === $status ) {
			$next = $retry_count + 1;

			if ( $next > $max_retries ) {
				return self::result( self::GIVE_UP, $next, 'retries_exhausted', true, true );
			}

			// The offer was never created, so the id we stored optimistically is meaningless and must be
			// cleared — otherwise the resubmission would take the PATCH branch and update an offer that does
			// not exist.
			return self::result( self::RETRY, $next, 'failure_retrying', true, true );
		}

		// An unrecognised status. Do not guess: keep waiting and let a human see it in the logs. Treating
		// unknown as failure would risk discarding live offers on an API vocabulary change.
		return self::result( self::WAIT, $retry_count, 'unknown_status', false, false );
	}

	/**
	 * Whether a decision ends the command's life.
	 *
	 * @param string $action Decision action.
	 */
	public static function is_terminal( string $action ): bool {
		return in_array( $action, array( self::FINALISE, self::GIVE_UP, self::ABANDON ), true );
	}

	/**
	 * The command_status to persist for a decision.
	 *
	 * @param string $action Decision action.
	 *
	 * @return string|null Null clears the column, meaning "no command in flight".
	 */
	public static function persisted_status( string $action ): ?string {
		return match ( $action ) {
			self::FINALISE => self::STATUS_SUCCESS,
			self::GIVE_UP  => self::STATUS_FAILURE,
			self::RETRY    => self::STATUS_FAILURE,
			self::ABANDON  => null,
			default        => self::STATUS_PENDING,
		};
	}

	/**
	 * The offer status to persist for a decision, or null to leave it alone.
	 *
	 * @param string $action Decision action.
	 *
	 * @return string|null
	 */
	public static function offer_status( string $action ): ?string {
		return match ( $action ) {
			// FINALISE deliberately does not set a status: the very next step refreshes the offer from the
			// API, which is authoritative. Writing PUBLISHED here would be a guess that briefly contradicts
			// what InPost actually decided.
			self::GIVE_UP => OfferStatus::ERROR_NOT_CREATED,
			default       => null,
		};
	}

	/**
	 * A human-readable explanation, for the offer's message column and the log.
	 *
	 * @param array<string, mixed> $decision Decision.
	 * @param int                  $max_retries Retry budget, for the message.
	 */
	public static function explain( array $decision, int $max_retries = self::DEFAULT_MAX_RETRIES ): string {
		$reason = (string) ( $decision['reason'] ?? '' );
		$count  = (int) ( $decision['retry_count'] ?? 0 );

		return match ( $reason ) {
			'success'           => __( 'InPost potwierdził utworzenie oferty.', 'inpost-vonhalsky' ),
			'pending'           => __( 'InPost jeszcze przetwarza zgłoszenie.', 'inpost-vonhalsky' ),
			'status_absent'     => __( 'InPost nie podał jeszcze statusu komendy — czekamy.', 'inpost-vonhalsky' ),
			'poll_failed'       => __( 'Nie udało się sprawdzić statusu komendy; próba nie została policzona.', 'inpost-vonhalsky' ),
			'failure_retrying'  => sprintf(
				/* translators: 1: attempt number, 2: retry budget */
				__( 'Utworzenie oferty nie powiodło się — ponawiam (próba %1$d z %2$d).', 'inpost-vonhalsky' ),
				$count,
				$max_retries
			),
			'retries_exhausted' => sprintf(
				/* translators: %d: retry budget */
				__( 'Utworzenie oferty nie powiodło się %d razy — oferta wymaga ręcznej weryfikacji.', 'inpost-vonhalsky' ),
				$max_retries
			),
			'unknown_status'    => __( 'InPost zwrócił nieznany status komendy — czekamy i logujemy.', 'inpost-vonhalsky' ),
			default             => '',
		};
	}

	/**
	 * Build a decision.
	 *
	 * @param string $action         Action.
	 * @param int    $retry_count    Resulting retry count.
	 * @param string $reason         Machine-readable reason.
	 * @param bool   $clear_offer_id Whether the stored InPost offer id must be discarded.
	 * @param bool   $counts_attempt Whether this consumed retry budget.
	 *
	 * @return array{action:string, retry_count:int, reason:string, clear_offer_id:bool, counts_attempt:bool}
	 */
	private static function result( string $action, int $retry_count, string $reason, bool $clear_offer_id, bool $counts_attempt ): array {
		return array(
			'action'         => $action,
			'retry_count'    => $retry_count,
			'reason'         => $reason,
			'clear_offer_id' => $clear_offer_id,
			'counts_attempt' => $counts_attempt,
		);
	}
}
