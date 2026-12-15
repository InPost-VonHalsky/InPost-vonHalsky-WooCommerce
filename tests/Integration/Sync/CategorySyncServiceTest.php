<?php
/**
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Tests\Integration\Sync;

use Inpost\VonHalsky\Db\Schema;
use Inpost\VonHalsky\Scheduler\Scheduler;
use Inpost\VonHalsky\Sync\CategorySyncService;
use Inpost\VonHalsky\Sync\SyncRunRepository;
use Inpost\VonHalsky\Tests\Integration\Support\MockInpostApi;
use Inpost\VonHalsky\Tests\Support\ApiStackFactory;

/**
 * A category the walk cannot expand must not keep the run alive forever.
 *
 * Every frontier batch re-queued its own level, and a node whose fetch failed stayed in the frontier, so one
 * category that always failed was fetched again in every batch: the run never finished, never handed off to
 * the attribute sync, and blocked every later run because each batch refreshed its heartbeat.
 */
final class CategorySyncServiceTest extends \WP_UnitTestCase {

	/** Batches the driver runs before calling the chain a loop. */
	private const MAX_BATCHES = 5;

	private CategorySyncService $service;
	private SyncRunRepository $runs;
	private MockInpostApi $api;

	public function setUp(): void {
		parent::setUp();

		$this->service = ApiStackFactory::category_sync_service();
		$this->runs    = new SyncRunRepository();
		$this->api     = new MockInpostApi();
	}

	public function tearDown(): void {
		$this->api->uninstall();
		parent::tearDown();
	}

	public function test_a_category_inpost_no_longer_lists_is_not_expanded(): void {
		// Stored by an earlier run; today's tree no longer has it, so finalise is what should retire it.
		$this->category( 'gone-l3', 3, '2020-01-01 00:00:00' );

		$this->api->queue_json( 200, array( array( 'id' => 'root-a', 'leaf' => true, 'name' => 'A', 'children' => array() ) ) );
		$this->queue_errors( 404 );
		$this->api->install();

		$run_id = $this->start_run();
		$this->service->run_root( $run_id );
		$this->drain_frontier();

		self::assertSame( 0, $this->pending( CategorySyncService::HOOK_FRONTIER ), 'The walk is still re-queuing a frontier batch.' );
		self::assertCount( 1, $this->api->requests(), 'Only the root fetch should reach the API.' );
		self::assertSame( 1, $this->pending( CategorySyncService::HOOK_FINALISE ) );
	}

	public function test_a_category_that_keeps_failing_ends_the_run_instead_of_looping(): void {
		$this->queue_errors( 404 );
		$this->api->install();

		$run_id = $this->start_run();
		$this->category( 'broken-l3', 3, (string) $this->runs->started_at( $run_id ) );

		$this->service->run_frontier( $run_id, 3 );
		$this->drain_frontier();

		self::assertSame( 0, $this->pending( CategorySyncService::HOOK_FRONTIER ), 'The walk is still re-queuing a frontier batch.' );
		self::assertCount( 1, $this->api->requests() );
		self::assertSame( SyncRunRepository::STATUS_FAILED, $this->runs->find( $run_id )['status'] );
		self::assertSame( 0, $this->pending( CategorySyncService::HOOK_FINALISE ), 'A failed walk must not retire anything.' );
	}

	public function test_a_rate_limited_batch_is_retried_later_not_straight_away(): void {
		$this->queue_errors( 429 );
		$this->api->install();

		$run_id = $this->start_run();
		$this->category( 'busy-l3', 3, (string) $this->runs->started_at( $run_id ) );

		$this->service->run_frontier( $run_id, 3 );

		$actions = $this->pending_actions( CategorySyncService::HOOK_FRONTIER );

		self::assertCount( 1, $actions );

		// An async action has no date: it runs on the next queue pass, i.e. straight away.
		$date = reset( $actions )->get_schedule()->get_date();

		self::assertNotNull( $date, 'The batch was re-queued to run immediately.' );
		self::assertGreaterThanOrEqual( time() + 30, $date->getTimestamp() );
		self::assertSame( SyncRunRepository::STATUS_RUNNING, $this->runs->find( $run_id )['status'] );
	}

	/**
	 * Run queued frontier batches the way Action Scheduler would, up to MAX_BATCHES.
	 */
	private function drain_frontier(): void {
		for ( $i = 0; $i < self::MAX_BATCHES; $i++ ) {
			$actions = $this->pending_actions( CategorySyncService::HOOK_FRONTIER );

			if ( array() === $actions ) {
				return;
			}

			$args = reset( $actions )->get_args();
			as_unschedule_action( CategorySyncService::HOOK_FRONTIER, $args, Scheduler::GROUP );
			$this->service->run_frontier( ...$args );
		}
	}

	/**
	 * @return array<int, \ActionScheduler_Action>
	 */
	private function pending_actions( string $hook ): array {
		return as_get_scheduled_actions(
			array(
				'hook'     => $hook,
				'group'    => Scheduler::GROUP,
				'status'   => \ActionScheduler_Store::STATUS_PENDING,
				'per_page' => -1,
			)
		);
	}

	private function pending( string $hook ): int {
		return count( $this->pending_actions( $hook ) );
	}

	private function queue_errors( int $status ): void {
		// One more than the driver can consume, so an empty mock queue never masks the real behaviour.
		for ( $i = 0; $i <= self::MAX_BATCHES + 1; $i++ ) {
			$this->api->queue_json( $status, array( 'message' => 'error' ) );
		}
	}

	private function start_run(): int {
		$run_id = $this->runs->start( SyncRunRepository::TYPE_CATEGORIES, 'pl', CategorySyncService::PHASE_ROOT );
		self::assertNotNull( $run_id );

		return $run_id;
	}

	private function category( string $id, int $level, string $synced_at ): void {
		global $wpdb;

		$wpdb->insert(
			Schema::table( Schema::CATEGORY_MAPPING ),
			array(
				'inpost_category_id' => $id,
				'name'               => $id,
				'level'              => $level,
				'is_leaf'            => 0,
				'is_active'          => 1,
				'language'           => 'pl',
				'created_at'         => $synced_at,
				'updated_at'         => $synced_at,
				'synced_at'          => $synced_at,
			)
		);
	}
}
