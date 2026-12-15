<?php
/**
 * Command polling and finalisation (F09).
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Offer;

use Inpost\VonHalsky\Api\OffersService;
use Inpost\VonHalsky\Db\Query;
use Inpost\VonHalsky\Log\Logger;

defined( 'ABSPATH' ) || exit;

/**
 * Polls in-flight offer commands and applies CommandDecision's verdict.
 *
 * This class is the mechanical half of the state machine: CommandDecision decides, this performs. Keeping the
 * decision separate is what allowed the tricky cases — a failed poll must not consume retry budget, an absent
 * status is not a failure — to be tested without an API.
 *
 * Runs on a schedule (every few minutes by default). Each pass takes a bounded batch, so a backlog drains
 * over several passes rather than one pass running until it times out.
 */
final class CommandPoller {

	/**
	 * Constructor.
	 *
	 * @param OfferRepository  $offers      Offer repository.
	 * @param OffersService    $api         Offers API.
	 * @param OfferRefresher   $refresher   Refresher.
	 * @param SendOfferService $sender      Sender, for resubmission.
	 * @param Logger           $logger      Logger.
	 * @param int              $max_retries Retry budget.
	 */
	public function __construct(
		private OfferRepository $offers,
		private OffersService $api,
		private OfferRefresher $refresher,
		private SendOfferService $sender,
		private Logger $logger,
		private int $max_retries = CommandDecision::DEFAULT_MAX_RETRIES
	) {}

	/**
	 * Poll a batch of pending commands.
	 *
	 * @param int $limit Batch size.
	 *
	 * @return array{polled:int, finalised:int, waiting:int, retried:int, gave_up:int}
	 */
	public function run( int $limit = 50 ): array {
		$offers = $this->offers->pending_commands( $limit );

		$counts = array(
			'polled'    => 0,
			'finalised' => 0,
			'waiting'   => 0,
			'retried'   => 0,
			'gave_up'   => 0,
		);

		foreach ( $offers as $offer ) {
			++$counts['polled'];

			$outcome = $this->poll_one( $offer );

			switch ( $outcome ) {
				case CommandDecision::FINALISE:
					++$counts['finalised'];
					break;
				case CommandDecision::RETRY:
					++$counts['retried'];
					break;
				case CommandDecision::GIVE_UP:
					++$counts['gave_up'];
					break;
				default:
					++$counts['waiting'];
					break;
			}
		}

		if ( $counts['polled'] > 0 ) {
			$this->logger->info( 'Polled offer commands.', $counts );
		}

		return $counts;
	}

	/**
	 * Poll one offer's command.
	 *
	 * @param array<string, mixed> $offer Offer row.
	 *
	 * @return string The decision that was applied.
	 */
	public function poll_one( array $offer ): string {
		$offer_id   = (int) $offer['entity_id'];
		$command_id = trim( (string) ( $offer['inpost_command_id'] ?? '' ) );

		if ( '' === $command_id ) {
			// Nothing to poll. Clear the tracking columns so this row stops appearing in the batch.
			$this->offers->save_remote(
				$offer_id,
				array(
					'command_status'    => null,
					'inpost_command_id' => null,
				)
			);

			return CommandDecision::ABANDON;
		}

		$response = $this->api->command_status( $command_id );

		$decision = CommandDecision::decide(
			$response->success ? $this->api->extract_command_status( $response ) : null,
			(int) ( $offer['command_retry_count'] ?? 0 ),
			$this->max_retries,
			$response->success
		);

		$this->apply( $offer, $decision );

		return (string) $decision['action'];
	}

	/**
	 * Persist and act on a decision.
	 *
	 * @param array<string, mixed> $offer    Offer row.
	 * @param array<string, mixed> $decision Decision from CommandDecision::decide().
	 */
	private function apply( array $offer, array $decision ): void {
		$offer_id = (int) $offer['entity_id'];
		$action   = (string) $decision['action'];

		$remote = array(
			'command_retry_count' => (int) $decision['retry_count'],
			'last_api_sync_at'    => Query::now(),
		);

		if ( CommandDecision::WAIT !== $action ) {
			$remote['command_status'] = CommandDecision::persisted_status( $action );
		}

		$offer_status = CommandDecision::offer_status( $action );

		if ( null !== $offer_status ) {
			$remote['status'] = $offer_status;
		}

		if ( ! empty( $decision['clear_offer_id'] ) ) {
			// The offer was never created, so the id we stored optimistically is meaningless. Leaving it would
			// send the resubmission down the PATCH branch, against an offer that does not exist.
			$remote['inpost_offer_id']   = null;
			$remote['inpost_command_id'] = null;
		}

		if ( CommandDecision::FINALISE === $action ) {
			// The command is done; nothing left to track.
			$remote['inpost_command_id'] = null;
		}

		$this->offers->save_remote( $offer_id, $remote );

		$message = CommandDecision::explain( $decision, $this->max_retries );

		$log_context = array(
			'offer_id'    => $offer_id,
			'action'      => $action,
			'reason'      => $decision['reason'],
			'retry_count' => $decision['retry_count'],
		);

		switch ( $action ) {
			case CommandDecision::FINALISE:
				$this->logger->info( 'Offer command succeeded.', $log_context );

				// The API is authoritative about what the offer now is; asking is cheaper than guessing.
				$this->refresher->refresh( $offer_id );
				break;

			case CommandDecision::RETRY:
				$this->logger->warning( 'Offer command failed; resubmitting.', $log_context );

				// Resubmit immediately rather than waiting for the resync job: the merchant has already been
				// told the offer is on its way, and a create that failed within budget should not sit idle.
				$result = $this->sender->send( $offer_id );

				if ( ! $result['sent'] ) {
					$this->logger->warning(
						'Resubmission did not go through.',
						$log_context + array( 'send_action' => $result['action'] )
					);
				}
				break;

			case CommandDecision::GIVE_UP:
				$this->logger->error( 'Offer command failed permanently.', $log_context + array( 'message' => $message ) );

				/**
				 * Fires when an offer exhausts its create retry budget.
				 *
				 * @param int   $offer_id Local offer id.
				 * @param array $decision The final decision.
				 */
				do_action( 'inpost_vh_offer_create_failed', $offer_id, $decision );
				break;

			default:
				$this->logger->debug( 'Offer command still in flight.', $log_context );
				break;
		}
	}
}
