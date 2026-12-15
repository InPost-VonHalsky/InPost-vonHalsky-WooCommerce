<?php
/**
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Tests\Unit\Sync;

use Inpost\VonHalsky\Config\Settings;
use Inpost\VonHalsky\Log\Logger;
use Inpost\VonHalsky\Sync\CategoryUpserter;
use Inpost\VonHalsky\Tests\Support\FakeWpdb;
use PHPUnit\Framework\TestCase;

/**
 * Pins deactivate_orphans()'s safety valve (F03): the single guard standing between a truncated API
 * response and silently wiping most of a merchant's category catalogue/mappings. Boundary cases matter
 * more than the happy path here — a ">" that regresses to ">=", or a swapped candidates/total, would not
 * be caught by any other test in this repo before this file existed.
 */
final class CategoryUpserterTest extends TestCase {

	private FakeWpdb $wpdb;
	private CategoryUpserter $upserter;

	protected function setUp(): void {
		parent::setUp();

		$GLOBALS['inpost_vh_test_options'] = array();

		$this->wpdb       = new FakeWpdb();
		$GLOBALS['wpdb']  = $this->wpdb;
		$this->upserter   = new CategoryUpserter( new Logger( new Settings() ) );
	}

	private function seed_counts( int $total, int $candidates ): void {
		$this->wpdb->get_var_queue = array( $total, $candidates );
	}

	public function test_empty_started_at_is_skipped_without_touching_the_database(): void {
		$result = $this->upserter->deactivate_orphans( 'pl', '' );

		self::assertTrue( $result['skipped'] );
		self::assertSame( 'no_start_time', $result['reason'] );
		self::assertSame( array(), $this->wpdb->calls );
	}

	public function test_zero_candidates_deactivates_nothing_and_is_not_flagged_as_skipped(): void {
		$this->seed_counts( 100, 0 );

		$result = $this->upserter->deactivate_orphans( 'pl', '2026-01-01 00:00:00' );

		self::assertFalse( $result['skipped'] );
		self::assertSame( 0, $result['deactivated'] );
		self::assertEmpty( $this->wpdb->calls_to( 'query' ) );
	}

	public function test_below_the_row_floor_the_guard_does_not_apply_even_at_a_high_ratio(): void {
		// 47/49 ~= 96%, well past the ratio, but under ORPHAN_GUARD_MIN_ROWS: early setup, not an outage.
		$this->seed_counts( CategoryUpserter::ORPHAN_GUARD_MIN_ROWS - 1, CategoryUpserter::ORPHAN_GUARD_MIN_ROWS - 3 );
		$this->wpdb->next_query_result = CategoryUpserter::ORPHAN_GUARD_MIN_ROWS - 3;

		$result = $this->upserter->deactivate_orphans( 'pl', '2026-01-01 00:00:00' );

		self::assertFalse( $result['skipped'] );
		self::assertSame( CategoryUpserter::ORPHAN_GUARD_MIN_ROWS - 3, $result['deactivated'] );
	}

	public function test_exactly_half_does_not_trip_the_guard(): void {
		// candidates/total > 0.5 is strict, so a 50/50 split must still be allowed through.
		$this->seed_counts( 100, 50 );
		$this->wpdb->next_query_result = 50;

		$result = $this->upserter->deactivate_orphans( 'pl', '2026-01-01 00:00:00' );

		self::assertFalse( $result['skipped'] );
		self::assertSame( 50, $result['deactivated'] );
	}

	public function test_just_over_half_trips_the_guard_and_deactivates_nothing(): void {
		$this->seed_counts( 100, 51 );

		$result = $this->upserter->deactivate_orphans( 'pl', '2026-01-01 00:00:00' );

		self::assertTrue( $result['skipped'] );
		self::assertSame( 'guard_tripped', $result['reason'] );
		self::assertSame( 0, $result['deactivated'] );
		self::assertSame( 51, $result['candidates'] );
		self::assertSame( 100, $result['total'] );
		self::assertEmpty( $this->wpdb->calls_to( 'query' ), 'A tripped guard must not issue the UPDATE at all.' );
	}

	public function test_just_under_half_does_not_trip_the_guard(): void {
		$this->seed_counts( 100, 49 );
		$this->wpdb->next_query_result = 49;

		$result = $this->upserter->deactivate_orphans( 'pl', '2026-01-01 00:00:00' );

		self::assertFalse( $result['skipped'] );
		self::assertSame( 49, $result['deactivated'] );
	}
}
