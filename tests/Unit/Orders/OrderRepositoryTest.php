<?php
/**
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Tests\Unit\Orders;

use Inpost\VonHalsky\Orders\OrderRepository;
use Inpost\VonHalsky\Tests\Support\FakeWpdb;
use PHPUnit\Framework\TestCase;

/**
 * claim_for_conversion() is the class's stated centrepiece: a conditional UPDATE that is the sole mutual
 * exclusion against importing one marketplace order twice. These tests assert the WHERE clause it builds
 * admits/refuses conversion in exactly the states the docblock lists, using the affected-row count as the
 * only signal — the same signal a concurrent worker relies on.
 */
final class OrderRepositoryTest extends TestCase {

	private FakeWpdb $wpdb;
	private OrderRepository $repository;

	protected function setUp(): void {
		parent::setUp();

		$this->wpdb        = new FakeWpdb();
		$GLOBALS['wpdb']   = $this->wpdb;
		$this->repository  = new OrderRepository();
	}

	public function test_claim_for_conversion_succeeds_when_the_update_affects_a_row(): void {
		$this->wpdb->next_query_result = 1;

		self::assertTrue( $this->repository->claim_for_conversion( 'ord-1' ) );
	}

	public function test_claim_for_conversion_fails_when_nothing_matched(): void {
		// Zero rows affected means someone else already holds the claim, or a WooCommerce order already
		// exists — the mutex denying every loser.
		$this->wpdb->next_query_result = 0;

		self::assertFalse( $this->repository->claim_for_conversion( 'ord-1' ) );
	}

	public function test_claim_for_conversion_refuses_a_blank_id_without_touching_the_database(): void {
		self::assertFalse( $this->repository->claim_for_conversion( '' ) );
		self::assertEmpty( $this->wpdb->calls );
	}

	public function test_claim_for_conversion_where_clause_admits_null_failed_skipped_and_stale_running(): void {
		$this->repository->claim_for_conversion( 'ord-1' );

		$prepared = $this->wpdb->calls_to( 'prepare' );
		[ $sql, $args ] = $prepared[0]['args'];

		self::assertStringContainsString( 'wc_order_id IS NULL', $sql );
		self::assertStringContainsString( 'conversion_state IS NULL', $sql );
		self::assertStringContainsString( 'conversion_state IN ( %s, %s )', $sql );
		self::assertStringContainsString( 'conversion_started_at IS NULL OR conversion_started_at <', $sql );
		self::assertSame(
			array( OrderRepository::CONVERSION_FAILED, OrderRepository::CONVERSION_SKIPPED, OrderRepository::CONVERSION_RUNNING ),
			array_slice( $args, 5, 3 )
		);
	}

	public function test_save_ignores_a_payload_without_an_inpost_order_id(): void {
		$affected = $this->repository->save( array(), 'org-1', 'pl' );

		self::assertSame( 0, $affected );
		self::assertEmpty( $this->wpdb->calls );
	}

	public function test_save_writes_the_normalised_row_and_defaults_currency(): void {
		$this->wpdb->next_query_result = 1;

		$this->repository->save(
			array( 'inpost_order_id' => 'ord-1', 'status' => 'accepted', 'buyer_email' => 'a@b.pl', 'total_amount' => '10.00' ),
			'org-1',
			'pl'
		);

		$insert = $this->wpdb->calls_to( 'prepare' );
		self::assertNotEmpty( $insert );

		// insert_on_duplicate binds every column value positionally; currency defaults to PLN when blank.
		$values = $insert[0]['args'][1];
		self::assertContains( 'ord-1', $values );
		self::assertContains( 'ACCEPTED', $values );
		self::assertContains( 'PLN', $values );
	}

	/**
	 * Stage listed every order of a sync under the second it was fetched, so 40 orders "created" at 10:50:42.
	 */
	public function test_save_stores_when_the_buyer_placed_the_order_and_corrects_it_on_resync(): void {
		$this->repository->save(
			array( 'inpost_order_id' => 'ord-1', 'status' => 'ACCEPTED', 'created_at' => '2026-10-01T12:05:59+02:00' ),
			'org-1',
			'pl'
		);

		[ $sql, $values ] = $this->wpdb->calls_to( 'prepare' )[0]['args'];
		self::assertContains( '2026-10-01 10:05:59', $values );
		self::assertMatchesRegularExpression( '/ON DUPLICATE KEY UPDATE.*`created_at`/s', $sql );
	}

	public function test_save_without_an_api_date_keeps_the_first_stored_created_at(): void {
		$this->repository->save( array( 'inpost_order_id' => 'ord-1', 'status' => 'ACCEPTED' ), 'org-1', 'pl' );

		$sql = $this->wpdb->calls_to( 'prepare' )[0]['args'][0];
		self::assertMatchesRegularExpression( '/ON DUPLICATE KEY UPDATE(?!.*`created_at`)/s', $sql );
	}

	public function test_mark_converted_clears_the_error_and_sets_the_wc_order_id(): void {
		$this->repository->mark_converted( 'ord-1', 42 );

		$update = $this->wpdb->calls_to( 'update' );
		self::assertSame( 42, $update[0]['args'][1]['wc_order_id'] );
		self::assertSame( OrderRepository::CONVERSION_DONE, $update[0]['args'][1]['conversion_state'] );
		self::assertNull( $update[0]['args'][1]['conversion_error'] );
	}

	public function test_mark_failed_truncates_a_very_long_error(): void {
		$this->repository->mark_failed( 'ord-1', str_repeat( 'x', 3000 ) );

		$update = $this->wpdb->calls_to( 'update' );
		self::assertSame( 2000, mb_strlen( (string) $update[0]['args'][1]['conversion_error'] ) );
		self::assertSame( OrderRepository::CONVERSION_FAILED, $update[0]['args'][1]['conversion_state'] );
	}

	public function test_mark_skipped_is_distinct_from_failed(): void {
		$this->repository->mark_skipped( 'ord-1', 'cancelled by buyer' );

		$update = $this->wpdb->calls_to( 'update' );
		self::assertSame( OrderRepository::CONVERSION_SKIPPED, $update[0]['args'][1]['conversion_state'] );
	}

	public function test_mark_skipped_distinguishes_query_errors_from_noop_updates(): void {
		$this->wpdb->next_update_result = 0;
		self::assertTrue( $this->repository->mark_skipped( 'ord-1', 'cancelled by buyer' ) );

		$this->wpdb->next_update_result = false;
		self::assertFalse( $this->repository->mark_skipped( 'ord-1', 'cancelled by buyer' ) );
	}

	public function test_find_hydrates_wc_order_id_and_decodes_order_data(): void {
		$this->wpdb->next_get_row = array(
			'entity_id'   => '3',
			'items_count' => '2',
			'wc_order_id' => null,
			'order_data'  => '{"a":1}',
		);

		$order = $this->repository->find( 'ord-1' );

		self::assertSame( 3, $order['entity_id'] );
		self::assertSame( 2, $order['items_count'] );
		self::assertNull( $order['wc_order_id'] );
		self::assertSame( array( 'a' => 1 ), $order['order_data'] );
	}

	public function test_find_by_wc_order_rejects_a_non_positive_id(): void {
		self::assertNull( $this->repository->find_by_wc_order( 0 ) );
		self::assertEmpty( $this->wpdb->calls );
	}

	public function test_save_lines_skips_rows_without_an_order_item_id(): void {
		$written = $this->repository->save_lines(
			'ord-1',
			array(
				array( 'order_item_id' => 5, 'inpost_offer_id' => 'off-1', 'quantity' => 1, 'price' => '10.00' ),
				array( 'inpost_offer_id' => 'off-2' ),
			)
		);

		self::assertSame( 1, $written );
	}

	public function test_stats_defaults_every_bucket_to_zero_when_the_row_is_empty(): void {
		$this->wpdb->next_get_row = array();

		self::assertSame(
			array( 'total' => 0, 'converted' => 0, 'pending' => 0, 'failed' => 0, 'skipped' => 0 ),
			$this->repository->stats()
		);
	}

	public function test_pending_conversion_includes_failed_but_not_skipped(): void {
		$this->repository->pending_conversion( 10 );

		$prepared = $this->wpdb->calls_to( 'prepare' );
		[ $sql, $args ] = $prepared[0]['args'];

		self::assertStringContainsString( 'wc_order_id IS NULL', $sql );
		self::assertSame( array( OrderRepository::CONVERSION_FAILED, 10 ), array_slice( $args, 1 ) );
	}
}
