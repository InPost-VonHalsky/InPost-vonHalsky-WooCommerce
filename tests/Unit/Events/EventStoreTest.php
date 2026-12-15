<?php
/**
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Tests\Unit\Events;

use Inpost\VonHalsky\Events\EventStore;
use Inpost\VonHalsky\Tests\Support\FakeWpdb;
use PHPUnit\Framework\TestCase;

/**
 * The class docblock names the invariant directly: dedup is `INSERT IGNORE` against the unique event id,
 * not SELECT-then-INSERT, so that two concurrent Action Scheduler workers processing the same event both
 * see one of them win. record_offer_event()/record_order_event() return true only when *this* call's
 * insert actually affected a row — these tests exercise both outcomes via $wpdb->rows_affected.
 */
final class EventStoreTest extends TestCase {

	private FakeWpdb $wpdb;
	private EventStore $store;

	protected function setUp(): void {
		parent::setUp();

		$this->wpdb      = new FakeWpdb();
		$GLOBALS['wpdb'] = $this->wpdb;
		$this->store     = new EventStore();
	}

	private function offer_event( array $overrides = array() ): array {
		return array_replace(
			array(
				'event_id'    => 'ev-1',
				'type'        => 'published',
				'occurred_at' => '2026-01-02T03:04:05Z',
				'entity_id'   => 'off-9',
				'external_id' => '',
			),
			$overrides
		);
	}

	public function test_record_offer_event_claims_the_event_when_the_insert_affects_a_row(): void {
		$this->wpdb->rows_affected = 1;

		self::assertTrue( $this->store->record_offer_event( $this->offer_event(), 'pl' ) );
	}

	public function test_record_offer_event_reports_a_loss_when_the_unique_key_rejects_the_insert(): void {
		// This is the concurrent-worker case: MySQL accepted the row the first time and this worker's
		// duplicate INSERT IGNORE affected zero rows.
		$this->wpdb->rows_affected = 0;

		self::assertFalse( $this->store->record_offer_event( $this->offer_event(), 'pl' ) );
	}

	public function test_record_offer_event_uses_insert_ignore_and_upcases_the_type(): void {
		$this->wpdb->rows_affected = 1;

		$this->store->record_offer_event( $this->offer_event( array( 'type' => 'published' ) ), 'pl' );

		$prepared = $this->wpdb->calls_to( 'prepare' );
		self::assertStringContainsString( 'INSERT IGNORE INTO', $prepared[0]['args'][0] );
		self::assertContains( 'PUBLISHED', $prepared[0]['args'][1] );
	}

	public function test_record_offer_event_refuses_an_event_with_no_id_without_touching_the_database(): void {
		self::assertFalse( $this->store->record_offer_event( $this->offer_event( array( 'event_id' => '' ) ), 'pl' ) );
		self::assertEmpty( $this->wpdb->calls );
	}

	public function test_record_offer_event_stores_a_null_external_id_when_blank(): void {
		$this->wpdb->rows_affected = 1;

		$this->store->record_offer_event( $this->offer_event( array( 'external_id' => '' ) ), 'pl' );

		// A blank external_id becomes SQL NULL (inlined, not bound), never the empty string.
		$sql = $this->wpdb->calls_to( 'prepare' )[0]['args'][0];
		self::assertMatchesRegularExpression( '/`external_offer_id`.*NULL/', $sql );
	}

	public function test_record_order_event_omits_the_wc_order_id_when_not_given(): void {
		$this->wpdb->rows_affected = 1;

		$this->store->record_order_event(
			array( 'event_id' => 'oe-1', 'type' => 'sent', 'entity_id' => 'ord-1' ),
			'pl'
		);

		// A missing/zero wc_order_id must become SQL NULL rather than the integer 0, which would read as
		// "linked to order 0".
		$sql = $this->wpdb->calls_to( 'prepare' )[0]['args'][0];
		self::assertMatchesRegularExpression( '/`wc_order_id`.*NULL/', $sql );
		self::assertNotContains( 0, $this->wpdb->calls_to( 'prepare' )[0]['args'][1] );
	}

	public function test_record_order_event_binds_a_positive_wc_order_id(): void {
		$this->wpdb->rows_affected = 1;

		$this->store->record_order_event(
			array( 'event_id' => 'oe-1', 'type' => 'sent', 'entity_id' => 'ord-1' ),
			'pl',
			42
		);

		self::assertContains( 42, $this->wpdb->calls_to( 'prepare' )[0]['args'][1] );
	}

	public function test_has_offer_event_is_false_for_a_blank_id(): void {
		self::assertFalse( $this->store->has_offer_event( '' ) );
		self::assertEmpty( $this->wpdb->calls );
	}

	public function test_has_offer_event_reflects_whether_get_var_found_a_row(): void {
		$this->wpdb->next_get_var = 1;
		self::assertTrue( $this->store->has_offer_event( 'ev-1' ) );

		$this->wpdb->next_get_var = null;
		self::assertFalse( $this->store->has_offer_event( 'ev-1' ) );
	}

	public function test_link_order_events_rejects_blank_id_or_non_positive_wc_order_id(): void {
		self::assertSame( 0, $this->store->link_order_events( '', 5 ) );
		self::assertSame( 0, $this->store->link_order_events( 'ord-1', 0 ) );
		self::assertEmpty( $this->wpdb->calls );
	}

	public function test_link_order_events_only_touches_rows_still_unlinked(): void {
		$this->wpdb->next_query_result = 1;

		$this->store->link_order_events( 'ord-1', 42 );

		$sql = $this->wpdb->calls_to( 'prepare' )[0]['args'][0];
		self::assertStringContainsString( 'wc_order_id IS NULL', $sql );
	}

	public function test_counts_reports_both_streams(): void {
		$this->wpdb->get_var_queue = array( 3, 5 );

		self::assertSame( array( 'offer' => 3, 'order' => 5 ), $this->store->counts() );
	}

	public function test_purge_older_than_sums_both_tables(): void {
		$this->wpdb->next_query_result = 4;

		self::assertSame( 8, $this->store->purge_older_than( 90 ) );
	}
}
