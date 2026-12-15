<?php
/**
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Tests\Unit\Sync;

use Inpost\VonHalsky\Db\Schema;
use Inpost\VonHalsky\Sync\SyncRunRepository;
use Inpost\VonHalsky\Tests\Support\FakeWpdb;
use PHPUnit\Framework\TestCase;

/**
 * Repository test against a fake $wpdb: no real database, just assertions on what SQL/data the repository
 * attempted to send and how it reacts to canned rows.
 */
final class SyncRunRepositoryTest extends TestCase {

	private FakeWpdb $wpdb;
	private SyncRunRepository $repository;

	protected function setUp(): void {
		parent::setUp();

		$this->wpdb              = new FakeWpdb();
		$GLOBALS['wpdb']         = $this->wpdb;
		$this->repository        = new SyncRunRepository();
	}

	public function test_start_inserts_a_running_row_and_returns_its_id(): void {
		$run_id = $this->repository->start( SyncRunRepository::TYPE_CATEGORIES, 'pl' );

		self::assertSame( 1, $run_id );

		$insert = $this->wpdb->calls_to( 'insert' );
		self::assertCount( 1, $insert );
		self::assertSame( Schema::table( Schema::SYNC_RUN ), $insert[0]['args'][0] );
		self::assertSame( SyncRunRepository::TYPE_CATEGORIES, $insert[0]['args'][1]['type'] );
		self::assertSame( SyncRunRepository::STATUS_RUNNING, $insert[0]['args'][1]['status'] );
		self::assertSame( 'categories:pl', $insert[0]['args'][1]['run_key'] );
	}

	public function test_start_refuses_a_second_run_of_the_same_kind(): void {
		// current() reports a live run already holding the slot, and reclaim_stale()'s own
		// query()/get_row() calls must not be misread as that check.
		$this->wpdb->next_get_row = array(
			'run_id'     => 7,
			'type'       => SyncRunRepository::TYPE_CATEGORIES,
			'language'   => 'pl',
			'status'     => SyncRunRepository::STATUS_RUNNING,
			'processed'  => 0,
			'errors'     => 0,
			'stats'      => '{}',
		);

		$run_id = $this->repository->start( SyncRunRepository::TYPE_CATEGORIES, 'pl' );

		self::assertNull( $run_id, 'A live run of the same type/language must act as a mutex.' );
		self::assertEmpty( $this->wpdb->calls_to( 'insert' ) );
	}

	public function test_current_returns_null_when_no_row_is_found(): void {
		$this->wpdb->next_get_row = null;

		self::assertNull( $this->repository->current( SyncRunRepository::TYPE_ORDERS ) );
	}

	public function test_current_hydrates_numeric_fields_and_decodes_stats(): void {
		$this->wpdb->next_get_row = array(
			'run_id'    => '9',
			'type'      => SyncRunRepository::TYPE_EVENTS,
			'processed' => '12',
			'errors'    => '3',
			'current_level' => '2',
			'stats'     => '{"pages":4}',
		);

		$run = $this->repository->current( SyncRunRepository::TYPE_EVENTS );

		self::assertNotNull( $run );
		self::assertSame( 9, $run['run_id'] );
		self::assertSame( 12, $run['processed'] );
		self::assertSame( 3, $run['errors'] );
		self::assertSame( 2, $run['current_level'] );
		self::assertSame( array( 'pages' => 4 ), $run['stats'] );
	}

	public function test_is_running_is_false_for_a_finished_run(): void {
		$this->wpdb->next_get_row = array(
			'run_id' => 3,
			'status' => SyncRunRepository::STATUS_COMPLETED,
			'processed' => 0,
			'errors' => 0,
			'current_level' => 0,
			'stats' => '{}',
		);

		self::assertFalse( $this->repository->is_running( 3 ) );
	}

	public function test_is_running_is_false_for_an_unknown_run(): void {
		$this->wpdb->next_get_row = null;

		self::assertFalse( $this->repository->is_running( 999 ) );
	}

	public function test_progress_increments_counters_instead_of_overwriting_them(): void {
		$this->repository->progress( 5, array( 'phase' => 'walking' ), 10, 1 );

		$prepared = $this->wpdb->calls_to( 'prepare' );
		self::assertNotEmpty( $prepared );

		[ $sql, $args ] = $prepared[0]['args'];

		self::assertStringContainsString( 'processed = processed + %d', $sql );
		self::assertStringContainsString( 'errors = errors + %d', $sql );
		self::assertStringContainsString( '`phase` = %s', $sql );
		// Params are positional: table, heartbeat, phase, processed increment, errors increment, run_id.
		self::assertSame( array( 'walking', 10, 1, 5 ), array_slice( $args, 2 ) );
	}

	public function test_progress_on_a_non_positive_run_id_does_nothing(): void {
		$this->repository->progress( 0, array( 'phase' => 'x' ) );

		self::assertEmpty( $this->wpdb->calls );
	}

	public function test_finish_updates_status_and_message(): void {
		$this->repository->finish( 4, SyncRunRepository::STATUS_FAILED, 'boom' );

		$update = $this->wpdb->calls_to( 'update' );
		self::assertCount( 1, $update );
		[ $table, $data, $where ] = $update[0]['args'];

		self::assertSame( SyncRunRepository::STATUS_FAILED, $data['status'] );
		self::assertSame( 'boom', $data['message'] );
		self::assertSame( array( 'run_id' => 4 ), $where );
	}

	public function test_fail_delegates_to_finish_with_the_failed_status(): void {
		$this->repository->fail( 4, 'oops' );

		$update = $this->wpdb->calls_to( 'update' );
		self::assertSame( SyncRunRepository::STATUS_FAILED, $update[0]['args'][1]['status'] );
	}

	public function test_reclaim_stale_marks_quiet_runs_as_failed(): void {
		$this->wpdb->next_query_result = 2;

		$reclaimed = $this->repository->reclaim_stale();

		self::assertSame( 2, $reclaimed );

		$query = $this->wpdb->calls_to( 'query' );
		self::assertCount( 1, $query );
		self::assertStringContainsString( 'heartbeat_at IS NULL OR heartbeat_at <', $query[0]['args'][0] );
	}
}
