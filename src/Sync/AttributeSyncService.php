<?php
/**
 * Attribute and dictionary synchronisation (F04).
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Sync;

use Inpost\VonHalsky\Api\CategoriesService;
use Inpost\VonHalsky\Config\Settings;
use Inpost\VonHalsky\Db\Schema;
use Inpost\VonHalsky\Log\Logger;
use Inpost\VonHalsky\Scheduler\Scheduler;

defined( 'ABSPATH' ) || exit;

/**
 * Imports attributes, category relations and dictionary options, one batch of leaf categories at a time.
 *
 * There is one API call per leaf category and a real catalogue has thousands of them, so this is the
 * longest-running job in the plugin. Magento parallelises it by spawning operating-system processes
 * (`bin/magento inpost:attributes:sync-worker`, 300s timeout each, results parsed back off stdout). That
 * has no WordPress equivalent and should not be emulated — the same throughput comes from letting Action
 * Scheduler run several batches concurrently, which it already does, without the plugin managing
 * processes.
 *
 * Batches select their work with AttributeUpserter::pending_leaves(), the same "still to do is a query"
 * approach as the category frontier, so the chain is resumable and cannot drift.
 *
 * Orphan retirement happens exactly once, in the final batch. Doing it per batch would be catastrophic:
 * attributes are global, so judging them against one category's payload would retire nearly all of them
 * on the first batch and un-retire them on the next.
 */
final class AttributeSyncService {

	public const HOOK_BATCH    = 'inpost_vh_sync_attributes_batch';
	public const HOOK_FINALISE = 'inpost_vh_sync_attributes_finalise';

	/**
	 * Leaf categories per batch.
	 *
	 * One API call each, so this is the per-action API budget. Lower than the category frontier's batch
	 * because attribute payloads are larger and carry embedded dictionaries.
	 */
	public const BATCH = 15;

	/**
	 * Run scope: every active leaf (the first sync) or only leaves linked to a shop category (later syncs).
	 */
	public const SCOPE_ALL    = 'all';
	public const SCOPE_MAPPED = 'mapped';

	/**
	 * Option prefix (followed by the language) marking a full run that was started and has not finished yet,
	 * so an interrupted first sync is resumed in full rather than falling back to mapped categories only.
	 */
	public const FULL_PENDING_OPTION = 'inpost_vh_attribute_full_sync_pending_';

	/**
	 * Fetches the attributes of one leaf category outside a run (GOKINT-1136).
	 */
	public const HOOK_ONE = 'inpost_vh_sync_category_attributes';

	/**
	 * Constructor.
	 *
	 * @param Settings          $settings  Settings.
	 * @param CategoriesService $api       Categories API.
	 * @param AttributeUpserter $upserter  Persistence.
	 * @param SyncRunRepository $runs      Run bookkeeping.
	 * @param Scheduler         $scheduler Scheduler.
	 * @param Logger            $logger    Logger.
	 */
	public function __construct(
		private Settings $settings,
		private CategoriesService $api,
		private AttributeUpserter $upserter,
		private SyncRunRepository $runs,
		private Scheduler $scheduler,
		private Logger $logger
	) {}

	/**
	 * Register the batch handlers.
	 */
	public function register(): void {
		add_action( self::HOOK_BATCH, array( $this, 'run_batch' ), 10, 1 );
		add_action( self::HOOK_FINALISE, array( $this, 'run_finalise' ), 10, 1 );
		add_action( self::HOOK_ONE, array( $this, 'sync_category_action' ), 10, 2 );
	}

	/**
	 * Action Scheduler entry point for sync_category().
	 *
	 * @param string|mixed $inpost_category_id InPost category id.
	 * @param string|mixed $language           Language.
	 */
	public function sync_category_action( $inpost_category_id, $language = '' ): void {
		$this->sync_category( $inpost_category_id, $language );
	}

	/**
	 * Fetch and store the attributes of one leaf category.
	 *
	 * After the first full sync, runs only refresh categories linked to a shop category; an offer moved to a
	 * leaf whose attributes were never fetched (offer category change) gets them here.
	 *
	 * @param string|mixed $inpost_category_id InPost category id.
	 * @param string|mixed $language           Language, the configured one when empty.
	 *
	 * @return bool Whether the category's attributes are stored now.
	 */
	public function sync_category( $inpost_category_id, $language = '' ): bool {
		global $wpdb;

		$inpost_category_id = (string) $inpost_category_id;
		$language           = '' !== (string) $language ? (string) $language : $this->settings->api_language();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, one row.
		$entity_id = (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT entity_id FROM %i WHERE inpost_category_id = %s AND language = %s AND is_leaf = 1 LIMIT 1',
				Schema::table( Schema::CATEGORY_MAPPING ),
				$inpost_category_id,
				$language
			)
		);

		if ( $entity_id <= 0 ) {
			return false;
		}

		$leaf     = array(
			'entity_id'          => $entity_id,
			'inpost_category_id' => $inpost_category_id,
		);
		$response = $this->api->list_category_attributes( $inpost_category_id, $language );

		if ( ! $response->success ) {
			$this->logger->warning(
				'Could not fetch attributes for a category.',
				array(
					'category_id' => $inpost_category_id,
					'error'       => $response->error,
				)
			);

			return false;
		}

		$attributes = AttributeNormalizer::normalize_list( $response->data );

		if ( array() === $attributes ) {
			return false !== $this->upserter->mark_leaves_without_attributes( array( $leaf ) );
		}

		if ( false === $this->upserter->save_attributes( $attributes, $language ) ) {
			return false;
		}

		$id_map = $this->upserter->resolve_ids(
			array_map( static fn( array $a ): string => (string) $a['inpost_attribute_id'], $attributes ),
			$language
		);

		return false !== $this->upserter->save_relations( $inpost_category_id, $entity_id, $attributes, $id_map )
			&& false !== $this->upserter->save_dictionary( $attributes, $id_map, $language );
	}

	/**
	 * Begin a run.
	 *
	 * @param string|null $language Language override.
	 *
	 * @return int|null Run id, or null when one is already in progress.
	 */
	public function start( ?string $language = null ): ?int {
		$language = $language ?? $this->settings->api_language();

		if ( ! $this->settings->is_configured() ) {
			return null;
		}

		$scope  = $this->scope_for( $language );
		$run_id = $this->runs->start( SyncRunRepository::TYPE_ATTRIBUTES, $language, 'batching', array( 'scope' => $scope ) );

		if ( null === $run_id ) {
			$this->logger->info( 'An attribute sync is already running; not starting another.' );

			return null;
		}

		if ( self::SCOPE_ALL === $scope ) {
			update_option( self::FULL_PENDING_OPTION . $language, '1', false );
		}

		$this->logger->info(
			'Attribute sync started.',
			array(
				'run_id'   => $run_id,
				'language' => $language,
				'scope'    => $scope,
			)
		);

		$this->scheduler->enqueue_async( self::HOOK_BATCH, array( $run_id ) );

		return $run_id;
	}

	/**
	 * Process one batch of leaf categories.
	 *
	 * @param int $run_id Run id.
	 */
	public function run_batch( int $run_id ): void {
		$run = $this->guard( $run_id );

		if ( null === $run ) {
			return;
		}

		$language   = (string) $run['language'];
		$started_at = (string) $run['started_at'];

		$all    = self::SCOPE_ALL === ( $run['stats']['scope'] ?? self::SCOPE_MAPPED );
		$leaves = $this->upserter->pending_leaves( $language, $started_at, self::BATCH, $all );

		if ( array() === $leaves ) {
			$this->scheduler->enqueue_async( self::HOOK_FINALISE, array( $run_id ) );

			return;
		}

		$processed = 0;
		$errors    = 0;
		$relations = 0;
		$options   = 0;
		$empty     = array();

		foreach ( $leaves as $leaf ) {
			$response = $this->api->list_category_attributes( $leaf['inpost_category_id'], $language );

			if ( ! $response->success ) {
				++$errors;

				$this->logger->warning(
					'Could not fetch attributes for a category.',
					array(
						'run_id'      => $run_id,
						'category_id' => $leaf['inpost_category_id'],
						'error'       => $response->error,
					)
				);

				// Left pending on purpose: a transient failure is retried next run rather than recorded as
				// "this category has no attributes", which would block publication with no explanation.
				continue;
			}

			$attributes = AttributeNormalizer::normalize_list( $response->data );

			if ( array() === $attributes ) {
				// A genuinely attribute-free category. It must be marked, or it stays pending forever.
				$empty[] = $leaf;
				++$processed;
				continue;
			}

			if ( false === $this->upserter->save_attributes( $attributes, $language ) ) {
				++$errors;
				$this->logger->error(
					'Attribute sync could not store definitions.',
					array(
						'run_id'      => $run_id,
						'category_id' => $leaf['inpost_category_id'],
					)
				);

				continue;
			}
			$uuids  = array_map(
				static fn( array $a ): string => (string) $a['inpost_attribute_id'],
				$attributes
			);
			$id_map = $this->upserter->resolve_ids( $uuids, $language );

			$written_relations = $this->upserter->save_relations(
				$leaf['inpost_category_id'],
				$leaf['entity_id'],
				$attributes,
				$id_map
			);

			if ( false === $written_relations ) {
				++$errors;
				$this->logger->error(
					'Attribute sync could not store category relations.',
					array(
						'run_id'      => $run_id,
						'category_id' => $leaf['inpost_category_id'],
					)
				);

				continue;
			}

			$written_options = $this->upserter->save_dictionary( $attributes, $id_map, $language );

			if ( false === $written_options ) {
				++$errors;
				$this->logger->error(
					'Attribute sync could not store dictionary options.',
					array(
						'run_id'      => $run_id,
						'category_id' => $leaf['inpost_category_id'],
					)
				);

				continue;
			}

			$relations += $written_relations;
			$options   += $written_options;
			++$processed;
		}

		$empty_count = count( $empty );

		if ( array() !== $empty && false === $this->upserter->mark_leaves_without_attributes( $empty ) ) {
			$errors     += $empty_count;
			$processed  -= $empty_count;
			$empty_count = 0;
			$this->logger->error(
				'Attribute sync could not mark empty categories.',
				array(
					'run_id' => $run_id,
					'count'  => count( $empty ),
				)
			);
		}

		$this->runs->progress( $run_id, array( 'phase' => 'batching' ), $processed, $errors );

		$this->runs->merge_stats(
			$run_id,
			array(
				'categories_done'   => $processed,
				'relations_written' => $relations,
				'options_written'   => $options,
				'categories_empty'  => $empty_count,
			)
		);

		// Nothing advanced and nothing failed cleanly: without this the chain would spin on the same batch.
		if ( 0 === $processed && count( $leaves ) === $errors ) {
			$this->logger->warning(
				'Every category in the batch failed; ending the run so it can be retried on the next schedule.',
				array(
					'run_id' => $run_id,
					'batch'  => count( $leaves ),
				)
			);

			$this->runs->fail( $run_id, __( 'Wszystkie kategorie w partii zakończyły się błędem API.', 'inpost-vonhalsky' ) );

			return;
		}

		// Dedup must be off here — the currently-executing batch is itself still "running" in Action
		// Scheduler's eyes until this call returns, so a unique check would match against itself and
		// silently drop the continuation, stalling the run (see CategorySyncService::run_frontier() for
		// the same failure mode).
		$this->scheduler->enqueue_async( self::HOOK_BATCH, array( $run_id ), false );
	}

	/**
	 * Retire orphans once, then close the run.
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

		$this->runs->progress( $run_id, array( 'phase' => 'finalise' ) );

		$orphans = $this->upserter->deactivate_orphans( $language, $started_at );

		$stats = $this->upserter->stats( $language );

		$this->runs->merge_stats(
			$run_id,
			array(
				'attributes_retired' => $orphans['attributes'],
				'relations_retired'  => $orphans['relations'],
				'orphans_skipped'    => $orphans['skipped'],
			)
		);

		$message = sprintf(
			/* translators: 1: attribute count, 2: relation count, 3: required count */
			__( 'Zsynchronizowano %1$d atrybutów, %2$d powiązań z kategoriami (%3$d wymaganych).', 'inpost-vonhalsky' ),
			$stats['active'],
			$stats['relations'],
			$stats['required']
		);

		$this->runs->finish( $run_id, SyncRunRepository::STATUS_COMPLETED, $message );

		// The full first sync is done: from now on runs only refresh mapped categories.
		if ( self::SCOPE_ALL === ( $run['stats']['scope'] ?? self::SCOPE_MAPPED ) ) {
			delete_option( self::FULL_PENDING_OPTION . $language );
		}

		$this->logger->info(
			'Attribute sync finished.',
			array(
				'run_id'    => $run_id,
				'processed' => (int) $run['processed'],
				'errors'    => (int) $run['errors'],
				'active'    => $stats['active'],
				'relations' => $stats['relations'],
			)
		);

		/**
		 * Fires after an attribute sync completes.
		 *
		 * @param int    $run_id   Run id.
		 * @param string $language Language.
		 * @param array  $stats    Attribute counts.
		 */
		do_action( 'inpost_vh_attributes_synced', $run_id, $language, $stats );
	}

	/**
	 * Which leaves a new run covers.
	 *
	 * The first sync fetches the attributes of every InPost leaf category, so the whole catalogue can be
	 * browsed and mapped. Later syncs only refresh categories linked to a shop category: a full pass is about
	 * 8,000 API calls (36 minutes on stage). A first sync that was interrupted stays full until it finishes.
	 *
	 * @param string $language Language.
	 */
	public function scope_for( string $language ): string {
		if ( '1' === (string) get_option( self::FULL_PENDING_OPTION . $language, '' ) ) {
			return self::SCOPE_ALL;
		}

		return 0 === (int) ( $this->upserter->stats( $language )['active'] ?? 0 ) ? self::SCOPE_ALL : self::SCOPE_MAPPED;
	}

	/**
	 * Confirm the run is live and refresh its heartbeat.
	 *
	 * @param int $run_id Run id.
	 *
	 * @return array<string, mixed>|null
	 */
	private function guard( int $run_id ): ?array {
		$run = $this->runs->find( $run_id );

		if ( null === $run || SyncRunRepository::STATUS_RUNNING !== $run['status'] ) {
			return null;
		}

		$this->runs->progress( $run_id );

		return $run;
	}
}
