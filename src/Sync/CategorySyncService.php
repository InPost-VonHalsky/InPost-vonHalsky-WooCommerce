<?php
/**
 * Category synchronisation (F03).
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Sync;

use Inpost\VonHalsky\Api\ApiErrorHandler;
use Inpost\VonHalsky\Api\CategoriesService;
use Inpost\VonHalsky\Config\Settings;
use Inpost\VonHalsky\Log\Logger;
use Inpost\VonHalsky\Scheduler\Scheduler;

defined( 'ABSPATH' ) || exit;

/**
 * Imports the InPost category tree as a chain of resumable batches.
 *
 * The API caps `depth` at 3, and the real catalogue is deeper than that, so the tree cannot be fetched in
 * one call. Magento solves this with an unbounded recursive walk inside a single long-lived process. That
 * is not available here — a WordPress request has a timeout — so the same walk is expressed as a chain of
 * Action Scheduler actions:
 *
 *     root batch  -> fetch depth 3 from the top, save, resolve parents
 *     frontier N  -> expand up to BATCH nodes at level N, save, mark true leaves
 *                    more at N?  -> frontier N again
 *                    else deeper? -> frontier N+1
 *                    else         -> finalise
 *     finalise    -> resolve parents, retire orphans, hand off to the attribute sync
 *
 * Each action re-derives its work from the database (see CategoryFrontier), so the chain has no serialised
 * state to lose. A batch that dies is simply retried, and a batch that half-succeeded leaves the frontier
 * smaller than it found it. That is the whole reason the frontier is a query.
 *
 * The `started_at` on the run row is what allows the final batch to retire orphans against the moment the
 * FIRST batch began, minutes and dozens of actions earlier.
 */
final class CategorySyncService {

	public const HOOK_ROOT     = 'inpost_vh_sync_categories_root';
	public const HOOK_FRONTIER = 'inpost_vh_sync_categories_frontier';
	public const HOOK_FINALISE = 'inpost_vh_sync_categories_finalise';

	public const PHASE_ROOT     = 'root';
	public const PHASE_FRONTIER = 'frontier';
	public const PHASE_FINALISE = 'finalise';

	/**
	 * Constructor.
	 *
	 * @param Settings             $settings   Settings.
	 * @param CategoriesService    $api        Categories API.
	 * @param CategoryUpserter     $upserter   Persistence.
	 * @param CategoryFrontier     $frontier   Frontier queries.
	 * @param SyncRunRepository    $runs       Run bookkeeping.
	 * @param AttributeSyncService $attributes Attribute sync, invoked on completion.
	 * @param Scheduler            $scheduler  Scheduler.
	 * @param Logger               $logger     Logger.
	 */
	public function __construct(
		private Settings $settings,
		private CategoriesService $api,
		private CategoryUpserter $upserter,
		private CategoryFrontier $frontier,
		private SyncRunRepository $runs,
		private AttributeSyncService $attributes,
		private Scheduler $scheduler,
		private Logger $logger
	) {}

	/**
	 * Register the batch handlers.
	 */
	public function register(): void {
		add_action( self::HOOK_ROOT, array( $this, 'run_root' ), 10, 1 );
		add_action( self::HOOK_FRONTIER, array( $this, 'run_frontier' ), 10, 2 );
		add_action( self::HOOK_FINALISE, array( $this, 'run_finalise' ), 10, 1 );

		// The recurring scheduled job starts a run; it does no work itself.
		// start() returns the run id for callers that want it; an action callback must return nothing.
		$that = $this;
		add_action(
			'inpost_vh_sync_categories',
			static function () use ( $that ): void {
				$that->start();
			}
		);
	}

	/**
	 * Begin a run.
	 *
	 * @param string|null $language Language override.
	 *
	 * @return int|null Run id, or null when a run is already in progress.
	 */
	public function start( ?string $language = null ): ?int {
		$language = $language ?? $this->settings->api_language();

		if ( ! $this->settings->is_configured() ) {
			$this->logger->info( 'Skipping category sync: the integration is not configured.' );

			return null;
		}

		$run_id = $this->runs->start( SyncRunRepository::TYPE_CATEGORIES, $language, self::PHASE_ROOT );

		if ( null === $run_id ) {
			$this->logger->info( 'A category sync is already running; not starting another.' );

			return null;
		}

		// Drop cached category responses so the run cannot build on a stale tree.
		$this->api->flush_cache();

		$this->logger->info(
			'Category sync started.',
			array(
				'run_id'   => $run_id,
				'language' => $language,
			)
		);

		$this->scheduler->enqueue_async( self::HOOK_ROOT, array( $run_id ) );

		return $run_id;
	}

	/**
	 * Fetch the top of the tree.
	 *
	 * @param int $run_id Run id.
	 */
	public function run_root( int $run_id ): void {
		$run = $this->guard( $run_id );

		if ( null === $run ) {
			return;
		}

		$language = (string) $run['language'];

		$response = $this->api->list_categories( null, CategoriesService::MAX_API_DEPTH, $language, false );

		if ( ! $response->success ) {
			// A failed root fetch means there is nothing to build on, so the run ends rather than limping
			// into a frontier walk over an empty table — which would look like "the catalogue is empty".
			$this->runs->fail( $run_id, (string) $response->error );

			$this->logger->error(
				'Category sync aborted: the root fetch failed.',
				array(
					'run_id' => $run_id,
					'error'  => $response->error,
					'status' => $response->status_code,
				)
			);

			return;
		}

		$collected = CategoryTreeCollector::collect( $response->data, $language );

		$saved = $this->upserter->save( $collected['rows'] );

		if ( false === $saved ) {
			$message = __( 'Nie udało się zapisać katalogu kategorii InPost w bazie danych.', 'inpost-vonhalsky' );
			$this->runs->fail( $run_id, $message );
			$this->logger->error( 'Category sync aborted: storing the root categories failed.', array( 'run_id' => $run_id ) );

			return;
		}

		$this->upserter->resolve_parents( $language );

		$this->runs->progress(
			$run_id,
			array(
				'phase'         => self::PHASE_FRONTIER,
				'current_level' => 0,
			),
			count( $collected['rows'] )
		);

		$this->runs->merge_stats(
			$run_id,
			array(
				'root_rows'   => count( $collected['rows'] ),
				'root_saved'  => $saved,
				'root_leaves' => count( $collected['leaves'] ),
				'max_level'   => (int) $collected['max_level'],
			)
		);

		$this->logger->info(
			'Category root fetched.',
			array(
				'run_id' => $run_id,
				'rows'   => count( $collected['rows'] ),
				'leaves' => count( $collected['leaves'] ),
			)
		);

		$this->advance( $run_id, $language, 0, (string) $run['started_at'] );
	}

	/**
	 * Expand one batch of frontier nodes.
	 *
	 * @param int $run_id Run id.
	 * @param int $level  Level to expand.
	 */
	public function run_frontier( int $run_id, int $level ): void {
		$run = $this->guard( $run_id );

		if ( null === $run ) {
			return;
		}

		$language = (string) $run['language'];

		if ( $level > CategoryFrontier::MAX_LEVEL ) {
			$this->logger->warning(
				'Frontier walk hit the depth ceiling; finishing.',
				array(
					'run_id' => $run_id,
					'level'  => $level,
				)
			);

			$this->scheduler->enqueue_async( self::HOOK_FINALISE, array( $run_id ) );

			return;
		}

		$nodes = $this->frontier->next( $language, $level, (string) $run['started_at'], CategoryFrontier::BATCH );

		if ( array() === $nodes ) {
			$this->advance( $run_id, $language, $level, (string) $run['started_at'] );

			return;
		}

		$rows     = array();
		$leaves   = array();
		$errors   = 0;
		$expanded = 0;
		$failure  = null;

		foreach ( $nodes as $node ) {
			$response = $this->api->get_category(
				$node['inpost_category_id'],
				CategoriesService::MAX_API_DEPTH,
				$language,
				false
			);

			if ( ! $response->success ) {
				++$errors;
				$failure = $response;

				$this->logger->warning(
					'Could not expand a category.',
					array(
						'run_id'      => $run_id,
						'category_id' => $node['inpost_category_id'],
						'error'       => $response->error,
					)
				);

				// Left in the frontier deliberately: the next batch retries it rather than silently treating it
				// as a leaf. A batch in which nothing expands ends below instead of retrying forever.
				continue;
			}

			$collected = CategoryTreeCollector::collect( $response->data, $language, null, $node['level'] );

			// The node itself comes back in its own response; its children are what matter.
			$children = array_filter(
				$collected['rows'],
				static fn( array $row ): bool => (string) $row['inpost_category_id'] !== $node['inpost_category_id']
			);

			if ( array() === $children ) {
				// The API says this branch has no children after all. Marking it a leaf is what removes it
				// from the frontier — without this the walk would re-fetch it forever.
				$leaves[] = $node['inpost_category_id'];
			} else {
				$rows = array_merge( $rows, $children );
			}

			++$expanded;
		}

		if ( array() !== $rows ) {
			$saved = $this->upserter->save( $rows );

			if ( false === $saved ) {
				$message = __( 'Nie udało się zapisać katalogu kategorii InPost w bazie danych.', 'inpost-vonhalsky' );
				$this->runs->fail( $run_id, $message );
				$this->logger->error( 'Category sync aborted: storing a category batch failed.', array( 'run_id' => $run_id ) );

				return;
			}

			$this->upserter->resolve_parents( $language );
		}

		if ( array() !== $leaves ) {
			$this->frontier->mark_leaves( $leaves, $language );
		}

		$this->runs->progress(
			$run_id,
			array(
				'phase'         => self::PHASE_FRONTIER,
				'current_level' => $level,
			),
			$expanded,
			$errors
		);

		$this->runs->merge_stats(
			$run_id,
			array(
				'expanded'      => $expanded,
				'children_rows' => count( $rows ),
				'leaves_marked' => count( $leaves ),
			)
		);

		if ( null !== $failure && 0 === $expanded ) {
			// A rate limit always lifts, so wait for it rather than spin through the closed gate.
			if ( ApiErrorHandler::RATE_LIMITED === $failure->error_type ) {
				$this->scheduler->schedule_single( time() + ( $failure->retry_after ?? 60 ), self::HOOK_FRONTIER, array( $run_id, $level ), false );

				return;
			}

			// Every node failed, so the same batch again would fail the same way, forever. Failing the run
			// leaves the catalogue untouched: finalise would retire these branches' stored subtrees.
			$this->runs->fail( $run_id, (string) $failure->error );

			$this->logger->error(
				'Category sync aborted: no category in the batch could be expanded.',
				array(
					'run_id' => $run_id,
					'level'  => $level,
					'errors' => $errors,
					'error'  => $failure->error,
				)
			);

			return;
		}

		// Same level again: there may be more nodes in this batch's wake. Dedup must be off here — the
		// currently-executing batch is itself still "running" in Action Scheduler's eyes until this call
		// returns, so a unique check would match against itself and silently drop the continuation, stalling
		// the whole run mid-level (only visible once a level has more than CategoryFrontier::BATCH nodes).
		$this->scheduler->enqueue_async( self::HOOK_FRONTIER, array( $run_id, $level ), false );
	}

	/**
	 * Close the run: resolve, retire, hand off.
	 *
	 * @param int $run_id Run id.
	 */
	public function run_finalise( int $run_id ): void {
		$run = $this->runs->find( $run_id );

		if ( null === $run ) {
			return;
		}

		$language   = (string) $run['language'];
		$started_at = (string) $run['started_at'];

		$this->runs->progress( $run_id, array( 'phase' => self::PHASE_FINALISE ) );

		// One last pass, in case a late batch inserted a child before its parent.
		$this->upserter->resolve_parents( $language );

		$unresolved = $this->upserter->unresolved_parents( $language );

		$orphans = $this->upserter->deactivate_orphans( $language, $started_at );

		$this->runs->merge_stats(
			$run_id,
			array(
				'orphans_deactivated' => $orphans['deactivated'],
				'orphans_skipped'     => $orphans['skipped'],
				'orphan_reason'       => $orphans['reason'],
				'unresolved_parents'  => $unresolved,
			)
		);

		$stats = $this->upserter->stats( $language );

		$message = sprintf(
			/* translators: 1: total categories, 2: leaf categories */
			__( 'Zaimportowano %1$d kategorii, w tym %2$d końcowych.', 'inpost-vonhalsky' ),
			$stats['active'],
			$stats['leaves']
		);

		if ( $orphans['skipped'] && 'guard_tripped' === $orphans['reason'] ) {
			$message .= ' ' . __( 'Wycofywanie nieobecnych kategorii wstrzymano — odpowiedź API wyglądała na niekompletną.', 'inpost-vonhalsky' );
		}

		$this->runs->finish( $run_id, SyncRunRepository::STATUS_COMPLETED, $message );

		$this->logger->info(
			'Category sync finished.',
			array(
				'run_id'    => $run_id,
				'active'    => $stats['active'],
				'leaves'    => $stats['leaves'],
				'processed' => (int) $run['processed'],
				'errors'    => (int) $run['errors'],
			)
		);

		/**
		 * Fires after a category sync completes.
		 *
		 * @param int    $run_id   Run id.
		 * @param string $language Language.
		 * @param array  $stats    Catalogue counts.
		 */
		do_action( 'inpost_vh_categories_synced', $run_id, $language, $stats );

		// Attributes are only meaningful once the leaves are known, so the handoff happens here rather than
		// on its own schedule.
		if ( $stats['leaves'] > 0 ) {
			$this->attributes->start( $language );
		}
	}

	/**
	 * Decide what comes after a level.
	 *
	 * @param int    $run_id   Run id.
	 * @param string $language Language.
	 * @param int    $level    Level just finished.
	 * @param string $since    Start of the run: only children stored by this run count as expanded.
	 */
	private function advance( int $run_id, string $language, int $level, string $since ): void {
		$next = $this->frontier->next_pending_level( $language, $level, $since );

		if ( null === $next ) {
			$this->scheduler->enqueue_async( self::HOOK_FINALISE, array( $run_id ) );

			return;
		}

		$this->scheduler->enqueue_async( self::HOOK_FRONTIER, array( $run_id, $next ) );
	}

	/**
	 * Confirm a run is still live, and refresh its heartbeat.
	 *
	 * Every batch calls this first, which is what makes cancellation cooperative: flipping the run's status
	 * stops the chain at the next batch instead of requiring the queue to be purged.
	 *
	 * @param int $run_id Run id.
	 *
	 * @return array<string, mixed>|null
	 */
	private function guard( int $run_id ): ?array {
		$run = $this->runs->find( $run_id );

		if ( null === $run ) {
			$this->logger->warning( 'Category sync batch for an unknown run; dropping.', array( 'run_id' => $run_id ) );

			return null;
		}

		if ( SyncRunRepository::STATUS_RUNNING !== $run['status'] ) {
			$this->logger->info(
				'Category sync batch for a run that is no longer active; dropping.',
				array(
					'run_id' => $run_id,
					'status' => $run['status'],
				)
			);

			return null;
		}

		$this->runs->progress( $run_id );

		return $run;
	}
}
