<?php
/**
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Tests\Unit\Orders;

use Inpost\VonHalsky\Config\Settings;
use Inpost\VonHalsky\Log\Logger;
use Inpost\VonHalsky\Orders\OrderImporter;
use Inpost\VonHalsky\Orders\OrderRepository;
use Inpost\VonHalsky\Tests\Support\FakeWpdb;
use PHPUnit\Framework\TestCase;

/**
 * Covers import()'s orchestration and idempotency guards — the conversion-to-WooCommerce path the offer
 * text names explicitly ("konwersję zamówień do modelu HPOS i klasycznego"). The class docblock states
 * conversion safety is OrderRepository::claim_for_conversion()'s job (a conditional UPDATE, not an
 * if-statement) and that import() assumes it already holds the claim — these tests cover every branch of
 * import() up to and including that claim.
 *
 * The actual WC_Order assembly in build() (HPOS-first: wc_create_order(), $order->update_meta_data(),
 * $order->save(), never $wpdb->posts/postmeta) needs a WooCommerce runtime and is out of scope for this
 * framework-free suite; import()'s guards are what protect against the double-import/double-ship failure
 * mode the class docblock calls "the worst failure this plugin can produce."
 */
final class OrderImporterTest extends TestCase {

	private FakeWpdb $wpdb;
	private OrderRepository $orders;
	private OrderImporter $importer;

	protected function setUp(): void {
		parent::setUp();

		$GLOBALS['inpost_vh_test_options'] = array();

		$this->wpdb      = new FakeWpdb();
		$GLOBALS['wpdb'] = $this->wpdb;
		$this->orders    = new OrderRepository();
		$this->importer  = new OrderImporter( new Settings(), $this->orders, new Logger( new Settings() ) );
	}

	private function seed_order( array $overrides = array() ): void {
		$this->wpdb->next_get_row = array_replace(
			array(
				'entity_id'   => '1',
				'wc_order_id' => null,
				'status'      => 'ACCEPTED',
				'items_count' => '1',
				'order_data'  => '{}',
			),
			$overrides
		);
	}

	public function test_import_refuses_an_order_inpost_never_told_us_about(): void {
		$this->wpdb->next_get_row = null;

		$result = $this->importer->import( 'ord-unknown' );

		self::assertFalse( $result['ok'] );
		self::assertSame( 0, $result['wc_order_id'] );
		self::assertStringContainsString( 'Nie znaleziono', $result['message'] );
	}

	public function test_import_is_idempotent_when_already_converted(): void {
		$this->seed_order( array( 'wc_order_id' => '77' ) );

		$result = $this->importer->import( 'ord-1' );

		self::assertTrue( $result['ok'], 'A retry against an already-converted order must report success, not an error.' );
		self::assertSame( 77, $result['wc_order_id'] );
		self::assertEmpty( $this->wpdb->calls_to( 'query' ), 'Nothing should be claimed or written for an order already converted.' );
	}

	public function test_import_skips_a_cancelled_order_instead_of_converting_it(): void {
		$this->seed_order( array( 'status' => 'CANCELLED' ) );

		$result = $this->importer->import( 'ord-1' );

		self::assertFalse( $result['ok'] );
		self::assertSame( 0, $result['wc_order_id'] );

		$update = $this->wpdb->calls_to( 'update' );
		self::assertSame( OrderRepository::CONVERSION_SKIPPED, $update[0]['args'][1]['conversion_state'] );
	}

	public function test_import_leaves_a_not_yet_accepted_order_pending(): void {
		$this->seed_order( array( 'status' => 'CREATED' ) );

		$result = $this->importer->import( 'ord-1' );

		self::assertFalse( $result['ok'] );
		self::assertStringContainsString( 'CREATED', $result['message'] );
		// Left alone rather than skipped: it should convert automatically the moment acceptance arrives.
		self::assertEmpty( $this->wpdb->calls_to( 'update' ) );
	}

	public function test_import_refuses_when_another_worker_already_holds_the_conversion_claim(): void {
		$this->seed_order( array( 'status' => 'ACCEPTED' ) );
		$this->wpdb->next_query_result = 0; // claim_for_conversion()'s UPDATE affects zero rows.

		$result = $this->importer->import( 'ord-1' );

		self::assertFalse( $result['ok'] );
		self::assertStringContainsString( 'inny proces', $result['message'] );
	}

	public function test_import_pending_tallies_imported_failed_and_skipped_across_a_batch(): void {
		$this->wpdb->get_results_queue = array(
			array(
				array( 'entity_id' => '1', 'inpost_order_id' => 'ord-done', 'wc_order_id' => '5', 'status' => 'ACCEPTED', 'items_count' => '1', 'order_data' => '{}' ),
				array( 'entity_id' => '2', 'inpost_order_id' => 'ord-cancelled', 'wc_order_id' => null, 'status' => 'CANCELLED', 'items_count' => '0', 'order_data' => '{}' ),
				array( 'entity_id' => '3', 'inpost_order_id' => 'ord-pending', 'wc_order_id' => null, 'status' => 'CREATED', 'items_count' => '0', 'order_data' => '{}' ),
			),
		);

		// Each import() call re-reads its own order via find(); queue one row per call in that order.
		$this->wpdb->get_row_queue = array(
			array( 'entity_id' => '1', 'wc_order_id' => '5', 'status' => 'ACCEPTED', 'items_count' => '1', 'order_data' => '{}' ),
			array( 'entity_id' => '2', 'wc_order_id' => null, 'status' => 'CANCELLED', 'items_count' => '0', 'order_data' => '{}' ),
			array( 'entity_id' => '3', 'wc_order_id' => null, 'status' => 'CREATED', 'items_count' => '0', 'order_data' => '{}' ),
		);

		$result = $this->importer->import_pending( 20 );

		// ord-done: already converted -> imported. ord-cancelled (terminal) and ord-pending (not accepted yet)
		// are skipped by status, not by matching a translated message: under en_US the old substring check
		// counted every waiting order as a failed import on each sync.
		self::assertSame( array( 'imported' => 1, 'failed' => 0, 'skipped' => 2 ), $result );
	}
}
