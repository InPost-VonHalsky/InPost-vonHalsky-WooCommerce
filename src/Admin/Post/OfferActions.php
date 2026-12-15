<?php
/**
 * Offer row and bulk action handlers (F10).
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Admin\Post;

use Inpost\VonHalsky\Admin\Menu;
use Inpost\VonHalsky\Admin\Screen\BulkAttributeScreen;
use Inpost\VonHalsky\Offer\BulkAttributeEditService;
use Inpost\VonHalsky\Log\Logger;
use Inpost\VonHalsky\Offer\BulkResult;
use Inpost\VonHalsky\Offer\OfferLifecycle;
use Inpost\VonHalsky\Offer\OfferRefresher;
use Inpost\VonHalsky\Offer\SendOfferService;
use Inpost\VonHalsky\Scheduler\Scheduler;
use Inpost\VonHalsky\Support\AdminNotices;
use Inpost\VonHalsky\Support\Security;

defined( 'ABSPATH' ) || exit;

/**
 * Applies offer operations from the list screen.
 *
 * Single-row actions run inline: one API call is fast enough that a merchant clicking "close" expects the page
 * to come back with the answer.
 *
 * Bulk actions are queued. Forty offers is forty API calls, which no PHP request should attempt — the source
 * modules do exactly that from their mass actions, and the failure mode is a timeout partway through with no
 * record of which offers were processed. Queueing means the merchant gets an immediate acknowledgement and the
 * work drains in the background where a failure is retried rather than lost. The acknowledgement says
 * "queued" rather than "done", so nobody reads it as confirmation that the offers are live.
 *
 * Draft toggling is the exception: it touches no API, so queueing it would add latency for nothing.
 */
final class OfferActions {

	public const HOOK_BULK            = 'inpost_vh_bulk_offer_operation';
	public const HOOK_FOLLOWUP_CLOSE  = 'inpost_vh_followup_close_offer';
	public const HOOK_FOLLOWUP_REOPEN = 'inpost_vh_followup_reopen_offer';

	/**
	 * Offers per queued batch.
	 */
	private const BATCH = 10;

	/**
	 * Transient key prefix for a merchant's last bulk-run report, suffixed with their user id.
	 */
	private const RESULT_TRANSIENT = 'inpost_vh_bulk_result_';

	/**
	 * How long a finished report waits to be read before it expires unseen.
	 */
	private const RESULT_TTL = HOUR_IN_SECONDS;

	/**
	 * Constructor.
	 *
	 * @param SendOfferService $sender    Sender.
	 * @param OfferLifecycle   $lifecycle Lifecycle operations.
	 * @param OfferRefresher   $refresher Refresher.
	 * @param Scheduler        $scheduler Scheduler.
	 * @param Logger           $logger    Logger.
	 */
	public function __construct(
		private SendOfferService $sender,
		private OfferLifecycle $lifecycle,
		private OfferRefresher $refresher,
		private Scheduler $scheduler,
		private Logger $logger
	) {}

	/**
	 * Register the handlers.
	 */
	public function register(): void {
		add_action( 'admin_post_inpost_vh_offer_action', array( $this, 'single' ) );

		// The queued batch handler runs outside the admin, in an Action Scheduler worker.
		add_action( self::HOOK_BULK, array( $this, 'run_batch' ), 10, 3 );
		add_action( self::HOOK_FOLLOWUP_CLOSE, array( $this, 'run_close_followup' ), 10, 2 );
		add_action( self::HOOK_FOLLOWUP_REOPEN, array( $this, 'run_reopen_followup' ), 10, 2 );
	}

	/**
	 * One offer, one operation.
	 */
	public function single(): void {
		Security::require_cap();
		Security::verify_nonce( 'inpost_vh_offer_action' );

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- nonce verified above.
		$operation = isset( $_REQUEST['op'] ) ? sanitize_key( wp_unslash( (string) $_REQUEST['op'] ) ) : '';
		$offer_id  = isset( $_REQUEST['offer'] ) ? absint( wp_unslash( $_REQUEST['offer'] ) ) : 0;
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		if ( $offer_id <= 0 ) {
			AdminNotices::error( __( 'Nie wskazano oferty.', 'inpost-vonhalsky' ) );

			$this->back();
		}
		if ( in_array( $operation, array( 'close', 'reopen' ), true ) && ! $this->scheduler->available() ) {
			AdminNotices::error( __( 'Action Scheduler jest niedostępny — operacja nie została wykonana.', 'inpost-vonhalsky' ) );
			$this->back();
		}

		$result = $this->apply( $operation, $offer_id );

		if ( $result['ok'] && ! empty( $result['pending'] ) && in_array( $operation, array( 'close', 'reopen' ), true ) ) {
			$this->schedule_followup( $operation, $offer_id, 0 );
		}

		if ( $result['ok'] ) {
			AdminNotices::success( $result['message'] );
		} else {
			AdminNotices::error( $result['message'] );
		}

		$this->back();
	}

	/**
	 * Many offers, one operation.
	 *
	 * Called by the offers screen rather than routed through admin-post.php, and that is forced rather than
	 * chosen: WP_List_Table renders its bulk selector as `<select name="action">`, while admin-post.php
	 * dispatches on `$_REQUEST['action']`. The two cannot coexist — posting the list form to admin-post.php
	 * would route on the bulk operation name and never reach a handler. So the form posts back to the screen,
	 * which invokes this before rendering.
	 */
	public function handle_bulk(): void {
		if ( ! Security::can() ) {
			return;
		}

		// WP_List_Table's bulk form uses this nonce action.
		Security::verify_nonce( 'bulk-inpost_offers', '_wpnonce' );

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- nonce verified above.
		$operation = isset( $_REQUEST['action'] ) && '-1' !== $_REQUEST['action']
			? sanitize_key( wp_unslash( (string) $_REQUEST['action'] ) )
			: '';

		if ( '' === $operation && isset( $_REQUEST['action2'] ) && '-1' !== $_REQUEST['action2'] ) {
			$operation = sanitize_key( wp_unslash( (string) $_REQUEST['action2'] ) );
		}

		$offer_ids = isset( $_REQUEST['offer_ids'] )
			? array_map( 'absint', (array) wp_unslash( $_REQUEST['offer_ids'] ) )
			: array();
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$offer_ids = array_values( array_filter( $offer_ids ) );

		if ( '' === $operation ) {
			// An ordinary page load, or a filter submission. Nothing to do.
			return;
		}

		if ( array() === $offer_ids ) {
			AdminNotices::warning( __( 'Nie zaznaczono żadnej oferty.', 'inpost-vonhalsky' ) );

			$this->back();
		}

		// Bulk attribute edit has its own screen (GOKINT-1137): hand the selection over and go there.
		if ( 'edit_attributes' === $operation ) {
			if ( count( $offer_ids ) > BulkAttributeEditService::MAX_OFFERS ) {
				AdminNotices::warning(
					sprintf(
						/* translators: %d: maximum offers */
						__( 'Atrybuty można edytować naraz w najwyżej %d ofertach. Zaznacz mniej ofert.', 'inpost-vonhalsky' ),
						BulkAttributeEditService::MAX_OFFERS
					)
				);

				$this->back();
			}

			wp_safe_redirect( Menu::url( Menu::PAGE_BULK_ATTRIBUTES, array( 'token' => BulkAttributeScreen::store_selection( $offer_ids ) ) ) );
			exit;
		}

		if ( ! in_array( $operation, $this->supported_operations(), true ) ) {
			AdminNotices::error( __( 'Nieznana operacja.', 'inpost-vonhalsky' ) );

			$this->back();
		}

		// Draft toggling touches no API, so there is nothing to gain from queueing it.
		if ( in_array( $operation, array( 'mark_draft', 'unmark_draft' ), true ) ) {
			$result = $this->lifecycle->bulk( $operation, $offer_ids );

			AdminNotices::success(
				sprintf(
					/* translators: %d: number of offers */
					_n( 'Zaktualizowano %d ofertę.', 'Zaktualizowano %d ofert.', $result['ok'], 'inpost-vonhalsky' ),
					$result['ok']
				)
			);

			$this->back();
		}

		if ( ! $this->scheduler->available() ) {
			AdminNotices::error(
				__( 'Action Scheduler jest niedostępny, więc operacji masowych nie można zakolejkować.', 'inpost-vonhalsky' )
			);

			$this->back();
		}

		$user_id = get_current_user_id();

		set_transient(
			self::RESULT_TRANSIENT . $user_id,
			BulkResult::start( $this->operation_label( $operation ), count( $offer_ids ) ),
			self::RESULT_TTL
		);

		$batches = array_chunk( $offer_ids, self::BATCH );

		foreach ( $batches as $batch ) {
			$this->scheduler->enqueue_async( self::HOOK_BULK, array( $operation, $batch, $user_id ), false );
		}

		$this->logger->info(
			'Queued a bulk offer operation.',
			array(
				'operation' => $operation,
				'offers'    => count( $offer_ids ),
				'batches'   => count( $batches ),
			)
		);

		AdminNotices::success(
			sprintf(
				/* translators: 1: operation label, 2: number of offers */
				__( 'Zakolejkowano operację „%1$s” dla %2$d ofert. Postęp zobaczysz odświeżając tę listę.', 'inpost-vonhalsky' ),
				$this->operation_label( $operation ),
				count( $offer_ids )
			)
		);

		$this->back();
	}

	/**
	 * Run one queued batch.
	 *
	 * @param string                 $operation Operation.
	 * @param array<int, int|string> $offer_ids Offer ids.
	 * @param int                    $user_id   Merchant who queued the run, for the report they'll read back.
	 */
	public function run_batch( string $operation, array $offer_ids, int $user_id = 0 ): void {
		$offer_ids = array_values( array_filter( array_map( 'absint', (array) $offer_ids ) ) );

		if ( '' === $operation || array() === $offer_ids ) {
			return;
		}

		$ok       = 0;
		$failures = array();

		foreach ( $offer_ids as $offer_id ) {
			try {
				$result = $this->apply( $operation, $offer_id );
			} catch ( \Throwable $e ) {
				$result = array(
					'ok'      => false,
					'message' => __( 'Nieoczekiwany błąd podczas operacji na ofercie.', 'inpost-vonhalsky' ),
				);
				$this->logger->error(
					'Bulk offer item failed with an exception.',
					array(
						'operation' => $operation,
						'offer_id'  => $offer_id,
						'error'     => $e->getMessage(),
					)
				);
			}

			if ( $result['ok'] ) {
				++$ok;
				if ( ! empty( $result['pending'] ) && in_array( $operation, array( 'close', 'reopen' ), true ) ) {
					$this->schedule_followup( $operation, $offer_id, 0 );
				}
			} else {
				$failures[] = array(
					'offer_id' => $offer_id,
					'message'  => (string) $result['message'],
				);
			}
		}

		$this->logger->info(
			'Ran a bulk offer batch.',
			array(
				'operation' => $operation,
				'ok'        => $ok,
				'failed'    => count( $failures ),
			)
		);

		$this->record_batch_result( $user_id, $ok, $failures );
	}

	/**
	 * Fold one batch's outcome into the merchant's queued report.
	 *
	 * Read-modify-write against a transient: two batches from the same run could in principle race and lose
	 * an update. Bulk selections are chunked at {@see self::BATCH} = 10, so a run is rarely more than a
	 * handful of batches, and this report is purely informational (offer statuses themselves are written by
	 * {@see self::apply()}, not by this method) — not worth a DB-backed atomic counter for that.
	 *
	 * ponytail: last-write-wins under concurrent batches; move to an atomic counter (a dedicated row, like
	 * Sync\SyncRunRepository) if Action Scheduler concurrency is ever raised for this hook.
	 *
	 * @param int                                             $user_id  Merchant who queued the run.
	 * @param int                                             $ok       Offers that succeeded in this batch.
	 * @param array<int, array{offer_id:int, message:string}> $failures Offers that failed in this batch.
	 */
	private function record_batch_result( int $user_id, int $ok, array $failures ): void {
		if ( $user_id <= 0 ) {
			return;
		}

		$key    = self::RESULT_TRANSIENT . $user_id;
		$report = get_transient( $key );

		if ( ! is_array( $report ) ) {
			// The report expired or was already read before this batch landed; nothing to fold into.
			return;
		}

		set_transient( $key, BulkResult::merge( $report, $ok, $failures ), self::RESULT_TTL );
	}

	/**
	 * The merchant's last bulk run, once every queued batch has reported in.
	 *
	 * Consumed on read: a merchant refreshing the list again should not see the same report twice.
	 *
	 * @param int $user_id Current user id.
	 *
	 * @return array<string, mixed>|null
	 */
	public function latest_result( int $user_id ): ?array {
		if ( $user_id <= 0 ) {
			return null;
		}

		$key    = self::RESULT_TRANSIENT . $user_id;
		$report = get_transient( $key );

		if ( ! is_array( $report ) || ! BulkResult::is_complete( $report ) ) {
			return null;
		}

		delete_transient( $key );

		return $report;
	}

	/**
	 * Apply one operation to one offer.
	 *
	 * The single source of truth for what each operation means, shared by the row actions, the queued batches
	 * and WP-CLI — so they cannot drift apart.
	 *
	 * @param string $operation Operation.
	 * @param int    $offer_id  Offer id.
	 *
	 * @return array{ok:bool, message:string}
	 */
	public function apply( string $operation, int $offer_id ): array {
		switch ( $operation ) {
			case 'send':
				// The merchant picked these offers and asked for them to go out, drafts included — the same
				// rule as the form's "Save and send". Validation still blocks, and says why.
				$result = $this->sender->send( $offer_id, publish: true );

				return array(
					'ok'      => (bool) $result['sent'],
					'message' => (string) $result['message'],
				);

			case 'refresh':
				$refreshed = $this->refresher->refresh( $offer_id );

				return array(
					'ok'      => $refreshed,
					'message' => $refreshed
						? __( 'Odświeżono stan oferty z InPost.', 'inpost-vonhalsky' )
						: __( 'Nie udało się odświeżyć oferty.', 'inpost-vonhalsky' ),
				);

			case 'close':
				return $this->lifecycle->close( $offer_id );

			case 'reopen':
				return $this->lifecycle->reopen( $offer_id );

			case 'mark_draft':
				return $this->lifecycle->set_draft( $offer_id, true );

			case 'unmark_draft':
				return $this->lifecycle->set_draft( $offer_id, false );

			case 'delete':
				return $this->lifecycle->delete( $offer_id );

			default:
				return array(
					'ok'      => false,
					'message' => __( 'Nieznana operacja.', 'inpost-vonhalsky' ),
				);
		}
	}

	/**
	 * Schedule a bounded lifecycle refresh.
	 *
	 * @param string $operation close or reopen.
	 * @param int    $offer_id  Offer id.
	 * @param int    $step      Retry step.
	 */
	private function schedule_followup( string $operation, int $offer_id, int $step ): void {
		$delays = array( 30, 90, 300, 900, 3600 );
		if ( ! isset( $delays[ $step ] ) ) {
			return;
		}

		$hook = 'close' === $operation ? self::HOOK_FOLLOWUP_CLOSE : self::HOOK_FOLLOWUP_REOPEN;
		$this->scheduler->schedule_single( time() + $delays[ $step ], $hook, array( $offer_id, $step ), true );
	}

	/**
	 * Run a close follow-up.
	 *
	 * @param int $offer_id Offer id.
	 * @param int $step     Retry step.
	 */
	public function run_close_followup( int $offer_id, int $step = 0 ): void {
		$this->run_followup( 'close', $offer_id, $step );
	}

	/**
	 * Run a reopen follow-up.
	 *
	 * @param int $offer_id Offer id.
	 * @param int $step     Retry step.
	 */
	public function run_reopen_followup( int $offer_id, int $step = 0 ): void {
		$this->run_followup( 'reopen', $offer_id, $step );
	}

	/**
	 * Refresh and continue while the target status is not confirmed.
	 *
	 * @param string $operation close or reopen.
	 * @param int    $offer_id  Offer id.
	 * @param int    $step      Retry step.
	 */
	private function run_followup( string $operation, int $offer_id, int $step ): void {
		if ( $this->refresher->refresh( $offer_id ) && $this->lifecycle->is_at_target( $operation, $offer_id ) ) {
			return;
		}

		$this->schedule_followup( $operation, $offer_id, $step + 1 );
	}

	/**
	 * Operations the bulk handler accepts.
	 *
	 * @return string[]
	 */
	private function supported_operations(): array {
		return array( 'send', 'close', 'reopen', 'mark_draft', 'unmark_draft', 'refresh', 'delete' );
	}

	/**
	 * A label for an operation.
	 *
	 * @param string $operation Operation.
	 */
	private function operation_label( string $operation ): string {
		return match ( $operation ) {
			'send'         => __( 'wyślij do InPost', 'inpost-vonhalsky' ),
			'close'        => __( 'zamknij', 'inpost-vonhalsky' ),
			'reopen'       => __( 'wznów', 'inpost-vonhalsky' ),
			'refresh'      => __( 'odśwież', 'inpost-vonhalsky' ),
			'mark_draft'   => __( 'oznacz jako robocze', 'inpost-vonhalsky' ),
			'unmark_draft' => __( 'oznacz jako gotowe', 'inpost-vonhalsky' ),
			'delete'       => __( 'usuń', 'inpost-vonhalsky' ),
			default        => $operation,
		};
	}

	/**
	 * Back to the offers list, preserving the view the merchant was on.
	 */
	private function back(): never {
		$args = array();

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only redirect state.
		foreach ( array( 'view', 'status', 's', 'paged' ) as $key ) {
			if ( isset( $_REQUEST[ $key ] ) && '' !== $_REQUEST[ $key ] ) {
				$args[ $key ] = sanitize_text_field( wp_unslash( (string) $_REQUEST[ $key ] ) );
			}
		}
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		wp_safe_redirect( Menu::url( Menu::PAGE_OFFERS, $args ) );
		exit;
	}
}
