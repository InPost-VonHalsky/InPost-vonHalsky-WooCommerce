<?php
/**
 * WP-CLI: drain the offer/order event streams to completion in one blocking process.
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Cli;

use Inpost\VonHalsky\Config\Settings;
use Inpost\VonHalsky\Events\EventCursor;
use Inpost\VonHalsky\Events\EventSyncService;

defined( 'ABSPATH' ) || exit;

/**
 * Drives EventSyncService::run() in a loop instead of waiting for the every-few-minutes WP-Cron tick.
 *
 * EventSyncService::run() is bounded to EventSyncService::MAX_PAGES per call by design — a backlog is
 * meant to be drained across several runs, not in one unbounded walk. This command supplies the "several
 * runs" itself, in one sitting, stopping once EventCursor::is_catching_up() says the gap is closed (or a
 * stall guard trips, the same safeguard the sync-attributes/sync-categories commands use).
 *
 * A run() call that returns swept=false because another worker already holds the stream's lease is
 * treated as "no progress" for stalling purposes — a concurrent Action-Scheduler-driven sweep holding the
 * lease is a real, if unlikely, possibility, and it should read as a stall rather than spin forever.
 */
final class SyncEventsCommand {

	/**
	 * A stream that has not progressed for this many consecutive iterations is presumed wedged.
	 */
	private const STALL_ITERATIONS = 20;

	/**
	 * Constructor.
	 *
	 * @param EventSyncService $events   Event sync service.
	 * @param EventCursor      $cursors  Cursor storage.
	 * @param Settings         $settings Settings.
	 */
	public function __construct(
		private EventSyncService $events,
		private EventCursor $cursors,
		private Settings $settings
	) {}

	/**
	 * Drain the offer and/or order event streams to completion.
	 *
	 * ## OPTIONS
	 *
	 * [--stream=<stream>]
	 * : Which stream to drain: offer, order, or both. Defaults to both.
	 * ---
	 * default: both
	 * options:
	 *   - offer
	 *   - order
	 *   - both
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp inpost-vh sync-events
	 *     wp inpost-vh sync-events --stream=order
	 *
	 * @param array<int, string>   $args       Positional args (unused).
	 * @param array<string, mixed> $assoc_args Named args.
	 */
	public function __invoke( array $args, array $assoc_args ): void {
		set_time_limit( 0 );

		$requested = isset( $assoc_args['stream'] ) ? (string) $assoc_args['stream'] : 'both';

		if ( ! in_array( $requested, array( 'offer', 'order', 'both' ), true ) ) {
			\WP_CLI::error( 'Invalid --stream value. Valid values are: offer, order, both.' );

			return;
		}

		$streams = match ( $requested ) {
			'offer' => array( EventCursor::STREAM_OFFER ),
			'order' => array( EventCursor::STREAM_ORDER ),
			'both'  => array( EventCursor::STREAM_OFFER, EventCursor::STREAM_ORDER ),
		};

		$organization_id = $this->settings->organization_id();
		$language        = $this->settings->api_language();

		$totals = array();
		$failed = false;

		foreach ( $streams as $stream ) {
			$total       = 0;
			$last_events = -1;
			$stalled_for = 0;

			while ( true ) {
				$result = $this->events->run( $stream );
				$total += $result['events'];

				\WP_CLI::log(
					sprintf(
						'stream=%s swept=%s events=%d pages=%d reason=%s',
						$stream,
						$result['swept'] ? 'yes' : 'no',
						$result['events'],
						$result['pages'],
						'' !== $result['reason'] ? $result['reason'] : '-'
					)
				);

				if ( ! $this->cursors->is_catching_up( $stream, $organization_id, $language ) ) {
					break;
				}

				if ( $result['events'] === $last_events ) {
					++$stalled_for;

					if ( $stalled_for >= self::STALL_ITERATIONS ) {
						\WP_CLI::warning(
							sprintf(
								'Stream "%s" made no progress for %d iterations — leaving it for the next scheduled run.',
								$stream,
								self::STALL_ITERATIONS
							)
						);
						$failed = true;
						break;
					}
				} else {
					$stalled_for = 0;
				}

				$last_events = $result['events'];
			}

			$totals[ $stream ] = $total;
		}

		$summary = array();

		foreach ( $totals as $stream => $count ) {
			$summary[] = sprintf( '%s=%d', $stream, $count );
		}

		if ( $failed ) {
			\WP_CLI::error( sprintf( 'One or more streams did not fully catch up (%s).', implode( ', ', $summary ) ) );

			return;
		}

		\WP_CLI::success( sprintf( 'Caught up (%s events processed).', implode( ', ', $summary ) ) );
	}
}
