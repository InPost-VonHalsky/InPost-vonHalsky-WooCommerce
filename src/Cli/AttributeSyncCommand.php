<?php
/**
 * WP-CLI: run the attribute sync to completion in one blocking process.
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Cli;

use Inpost\VonHalsky\Sync\AttributeSyncService;
use Inpost\VonHalsky\Sync\SyncRunRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Drives AttributeSyncService's Action Scheduler chain directly instead of relying on WP-Cron ticks.
 *
 * A web request has a hard execution-time ceiling, so it can never run a multi-thousand-category import to
 * completion; Action Scheduler's normal path works around that by chaining single batches across many
 * WP-Cron invocations. That is correct for a "fire and forget" background job, but it means the run only
 * advances once a minute, waiting on WP-Cron between chunks. WP-CLI has no such ceiling, so this command
 * repeatedly calls the same `action_scheduler_run_queue` action a normal cron tick would call — reusing
 * every existing partitioning/dedup/rate-limit safeguard untouched — in a tight loop until the run's own
 * status says it is done, so the whole import happens in one sitting instead of one chunk per minute.
 */
final class AttributeSyncCommand {

	/**
	 * A run whose heartbeat has not moved for this many consecutive loop iterations is presumed wedged
	 * (e.g. every partition permanently rate-limited) and the command exits with an error rather than
	 * spinning forever.
	 */
	private const STALL_ITERATIONS = 20;

	/**
	 * Constructor.
	 *
	 * @param AttributeSyncService $attributes Attribute sync service.
	 * @param SyncRunRepository    $runs       Run bookkeeping.
	 */
	public function __construct(
		private AttributeSyncService $attributes,
		private SyncRunRepository $runs
	) {}

	/**
	 * Run the attribute sync to completion.
	 *
	 * ## OPTIONS
	 *
	 * [--restart]
	 * : Cancel any attribute sync already in progress and start a fresh one, instead of resuming it.
	 *
	 * [--language=<language>]
	 * : Language to sync, when starting a new run. Defaults to the configured API language.
	 *
	 * ## EXAMPLES
	 *
	 *     wp inpost-vh sync-attributes
	 *     wp inpost-vh sync-attributes --restart
	 *
	 * @param array<int, string>   $args       Positional args (unused).
	 * @param array<string, mixed> $assoc_args Named args.
	 */
	public function __invoke( array $args, array $assoc_args ): void {
		set_time_limit( 0 );

		$language = isset( $assoc_args['language'] ) ? (string) $assoc_args['language'] : null;

		$run = $this->runs->current( SyncRunRepository::TYPE_ATTRIBUTES, $language );

		if ( null !== $run && ! empty( $assoc_args['restart'] ) ) {
			\WP_CLI::log( sprintf( 'Cancelling run #%d to restart.', $run['run_id'] ) );
			$this->runs->cancel( (int) $run['run_id'] );
			$run = null;
		}

		if ( null === $run ) {
			$run_id = $this->attributes->start( $language );

			if ( null === $run_id ) {
				// WP_CLI::error() halts the process, so there is nothing to return to.
				\WP_CLI::error( 'Could not start the attribute sync — check that the connection is configured.' );
			}

			\WP_CLI::log( sprintf( 'Started run #%d.', $run_id ) );
		} else {
			$run_id = (int) $run['run_id'];
			\WP_CLI::log( sprintf( 'Resuming run #%d.', $run_id ) );
		}

		$last_processed = -1;
		$stalled_for    = 0;

		while ( true ) {
			$run = $this->runs->find( $run_id );

			if ( null === $run || SyncRunRepository::STATUS_RUNNING !== $run['status'] ) {
				break;
			}

			// This is exactly what a WP-Cron tick would fire — same partitioning, same dedup, same
			// rate-limit gate. Looping it here just removes the minute-long gaps between ticks.
			do_action( 'action_scheduler_run_queue', 'wp inpost-vh sync-attributes' );

			$run = $this->runs->find( $run_id );

			if ( null === $run ) {
				break;
			}

			\WP_CLI::log(
				sprintf(
					'processed=%d errors=%d phase=%s',
					$run['processed'],
					$run['errors'],
					$run['phase']
				)
			);

			if ( (int) $run['processed'] === $last_processed ) {
				++$stalled_for;

				if ( $stalled_for >= self::STALL_ITERATIONS ) {
					\WP_CLI::error(
						sprintf(
							'No progress for %d iterations — likely rate-limited or stuck. Check the InPost rate-limit status and logs; run "wp inpost-vh sync-attributes" again to resume once resolved.',
							self::STALL_ITERATIONS
						)
					);
				}
			} else {
				$stalled_for = 0;
			}

			$last_processed = (int) $run['processed'];
		}

		$run = $this->runs->find( $run_id );

		if ( null === $run ) {
			\WP_CLI::error( 'Run disappeared unexpectedly.' );
		}

		if ( SyncRunRepository::STATUS_COMPLETED === $run['status'] ) {
			\WP_CLI::success( (string) ( $run['message'] ?? 'Attribute sync completed.' ) );

			return;
		}

		\WP_CLI::error( sprintf( 'Run #%d finished with status "%s": %s', $run_id, $run['status'], (string) ( $run['message'] ?? '' ) ) );
	}
}
