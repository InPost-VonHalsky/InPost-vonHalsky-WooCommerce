<?php
/**
 * WP-CLI: run the category sync to completion in one blocking process.
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Cli;

use Inpost\VonHalsky\Sync\CategorySyncService;
use Inpost\VonHalsky\Sync\SyncRunRepository;

defined( 'ABSPATH' ) || exit;

/**
 * The direct sibling of AttributeSyncCommand — same reasoning, same drive-the-queue loop, applied to
 * SyncRunRepository::TYPE_CATEGORIES instead of TYPE_ATTRIBUTES.
 *
 * One addition: CategorySyncService::run_finalise() automatically starts an attribute run once the leaves
 * are known. That cascade is real work happening in the background, so this command follows it into a
 * second poll loop rather than declaring success the moment the category run itself completes — otherwise
 * "wp inpost-vh sync-categories" would exit 0 while an attribute import was still quietly running.
 */
final class SyncCategoriesCommand {

	/**
	 * A run whose heartbeat has not moved for this many consecutive loop iterations is presumed wedged.
	 */
	private const STALL_ITERATIONS = 20;

	/**
	 * Constructor.
	 *
	 * @param CategorySyncService $categories Category sync service.
	 * @param SyncRunRepository   $runs       Run bookkeeping.
	 */
	public function __construct(
		private CategorySyncService $categories,
		private SyncRunRepository $runs
	) {}

	/**
	 * Run the category sync to completion, following the automatic cascade into the attribute sync.
	 *
	 * ## OPTIONS
	 *
	 * [--restart]
	 * : Cancel any category sync already in progress and start a fresh one, instead of resuming it.
	 *
	 * [--language=<language>]
	 * : Language to sync, when starting a new run. Defaults to the configured API language.
	 *
	 * ## EXAMPLES
	 *
	 *     wp inpost-vh sync-categories
	 *     wp inpost-vh sync-categories --restart
	 *
	 * @param array<int, string>   $args       Positional args (unused).
	 * @param array<string, mixed> $assoc_args Named args.
	 */
	public function __invoke( array $args, array $assoc_args ): void {
		set_time_limit( 0 );

		$language = isset( $assoc_args['language'] ) ? (string) $assoc_args['language'] : null;

		$run = $this->runs->current( SyncRunRepository::TYPE_CATEGORIES, $language );

		if ( null !== $run && ! empty( $assoc_args['restart'] ) ) {
			\WP_CLI::log( sprintf( 'Cancelling run #%d to restart.', $run['run_id'] ) );
			$this->runs->cancel( (int) $run['run_id'] );
			$run = null;
		}

		if ( null === $run ) {
			$run_id = $this->categories->start( $language );

			if ( null === $run_id ) {
				\WP_CLI::error( 'Could not start the category sync — check that the connection is configured.' );

				return;
			}

			\WP_CLI::log( sprintf( 'Started run #%d.', $run_id ) );
		} else {
			$run_id = (int) $run['run_id'];
			\WP_CLI::log( sprintf( 'Resuming run #%d.', $run_id ) );
		}

		$driven = $this->drive( $run_id, 'wp inpost-vh sync-categories' );

		if ( $driven['stalled'] ) {
			// drive() already reported the stall; nothing more to say.
			return;
		}

		$run = $driven['run'];

		if ( null === $run ) {
			\WP_CLI::error( 'Run disappeared unexpectedly.' );

			return;
		}

		if ( SyncRunRepository::STATUS_COMPLETED !== $run['status'] ) {
			\WP_CLI::error(
				sprintf( 'Run #%d finished with status "%s": %s', $run_id, $run['status'], (string) ( $run['message'] ?? '' ) )
			);

			return;
		}

		// The category run finished; check whether it cascaded into a fresh attribute run and, if so, follow
		// it to completion too before declaring the command done.
		$language    = $language ?? (string) $run['language'];
		$cascade     = $this->runs->current( SyncRunRepository::TYPE_ATTRIBUTES, $language );
		$run_message = (string) ( $run['message'] ?? 'Category sync completed.' );

		if ( null === $cascade ) {
			\WP_CLI::success( $run_message );

			return;
		}

		\WP_CLI::log(
			sprintf( 'Category sync completed; attribute sync cascaded as run #%d — continuing.', $cascade['run_id'] )
		);

		$driven_cascade = $this->drive( (int) $cascade['run_id'], 'wp inpost-vh sync-attributes' );

		if ( $driven_cascade['stalled'] ) {
			return;
		}

		$attribute_run = $driven_cascade['run'];

		if ( null === $attribute_run ) {
			\WP_CLI::error( 'The cascaded attribute run disappeared unexpectedly.' );

			return;
		}

		if ( SyncRunRepository::STATUS_COMPLETED !== $attribute_run['status'] ) {
			\WP_CLI::error(
				sprintf(
					'%s Cascaded attribute run #%d finished with status "%s": %s',
					$run_message,
					$attribute_run['run_id'],
					$attribute_run['status'],
					(string) ( $attribute_run['message'] ?? '' )
				)
			);

			return;
		}

		\WP_CLI::success(
			sprintf( '%s %s', $run_message, (string) ( $attribute_run['message'] ?? 'Attribute sync completed.' ) )
		);
	}

	/**
	 * Drive a run's Action Scheduler chain to completion, exactly like a WP-Cron tick would, just without
	 * the minute-long gaps between ticks.
	 *
	 * `stalled` is reported separately from a plain "run disappeared" outcome because drive() already emits
	 * \WP_CLI::error() for a stall itself — the caller must not emit a second, contradictory error message
	 * on top of it.
	 *
	 * @param int    $run_id      Run id.
	 * @param string $action_name The scheduled action's context label, for logging.
	 *
	 * @return array{run: array<string, mixed>|null, stalled: bool}
	 */
	private function drive( int $run_id, string $action_name ): array {
		$last_processed = -1;
		$stalled_for    = 0;

		while ( true ) {
			$run = $this->runs->find( $run_id );

			if ( null === $run || SyncRunRepository::STATUS_RUNNING !== $run['status'] ) {
				break;
			}

			do_action( 'action_scheduler_run_queue', $action_name );

			$run = $this->runs->find( $run_id );

			if ( null === $run ) {
				break;
			}

			\WP_CLI::log(
				sprintf( 'processed=%d errors=%d phase=%s', $run['processed'], $run['errors'], $run['phase'] )
			);

			if ( (int) $run['processed'] === $last_processed ) {
				++$stalled_for;

				if ( $stalled_for >= self::STALL_ITERATIONS ) {
					\WP_CLI::error(
						sprintf(
							'No progress for %d iterations — likely rate-limited or stuck. Check the InPost rate-limit status and logs; run the command again to resume once resolved.',
							self::STALL_ITERATIONS
						)
					);

					return array(
						'run'     => null,
						'stalled' => true,
					);
				}
			} else {
				$stalled_for = 0;
			}

			$last_processed = (int) $run['processed'];
		}

		return array(
			'run'     => $this->runs->find( $run_id ),
			'stalled' => false,
		);
	}
}
