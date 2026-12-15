<?php
/**
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Tests\Integration\Events;

use Inpost\VonHalsky\Events\EventStore;

/**
 * The unit suite's EventStoreTest asserts the right SQL gets sent (INSERT IGNORE, NULL-inlining); this
 * proves the invariant that actually matters, against real MySQL: a duplicate event id really is rejected
 * by the unique key, and record_offer_event() reports that loss correctly rather than only being
 * plausible-by-construction.
 */
final class EventStoreTest extends \WP_UnitTestCase {

	public function test_a_duplicate_event_id_is_rejected_by_the_real_unique_key(): void {
		$store = new EventStore();

		$event = array(
			'event_id'    => 'evt-real-1',
			'type'        => 'published',
			'occurred_at' => '2026-01-02T03:04:05Z',
			'entity_id'   => 'off-9',
		);

		self::assertTrue( $store->record_offer_event( $event, 'pl' ), 'The first insert must claim the event.' );
		self::assertFalse(
			$store->record_offer_event( $event, 'pl' ),
			'A second insert of the same event id must be rejected by the unique key, not silently duplicated.'
		);

		global $wpdb;
		$table = \Inpost\VonHalsky\Db\Schema::table( \Inpost\VonHalsky\Db\Schema::OFFER_EVENT );
		$count = (int) $wpdb->get_var(
			$wpdb->prepare( "SELECT COUNT(*) FROM `{$table}` WHERE inpost_offer_event_id = %s", 'evt-real-1' )
		);

		self::assertSame( 1, $count, 'Exactly one row must exist, not two.' );
	}

	public function test_has_offer_event_reflects_a_real_row(): void {
		$store = new EventStore();

		self::assertFalse( $store->has_offer_event( 'evt-real-2' ) );

		$store->record_offer_event( array( 'event_id' => 'evt-real-2', 'type' => 'closed', 'entity_id' => 'off-1' ), 'pl' );

		self::assertTrue( $store->has_offer_event( 'evt-real-2' ) );
	}

	public function test_link_order_events_only_updates_unlinked_rows(): void {
		$store = new EventStore();

		$store->record_order_event( array( 'event_id' => 'oe-real-1', 'type' => 'sent', 'entity_id' => 'ord-1' ), 'pl' );
		$store->record_order_event( array( 'event_id' => 'oe-real-2', 'type' => 'sent', 'entity_id' => 'ord-1' ), 'pl', 99 );

		$updated = $store->link_order_events( 'ord-1', 42 );

		// Only the still-unlinked row (oe-real-1) is touched; oe-real-2 already has wc_order_id=99.
		self::assertSame( 1, $updated );

		global $wpdb;
		$table = \Inpost\VonHalsky\Db\Schema::table( \Inpost\VonHalsky\Db\Schema::ORDER_EVENT );
		$linked = $wpdb->get_col(
			$wpdb->prepare( "SELECT wc_order_id FROM `{$table}` WHERE inpost_order_event_id IN (%s, %s) ORDER BY inpost_order_event_id", 'oe-real-1', 'oe-real-2' )
		);

		self::assertSame( array( '42', '99' ), $linked );
	}
}
