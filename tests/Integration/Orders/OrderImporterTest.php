<?php
/**
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Tests\Integration\Orders;

use Automattic\WooCommerce\Utilities\OrderUtil;
use Inpost\VonHalsky\Config\Settings;
use Inpost\VonHalsky\Log\Logger;
use Inpost\VonHalsky\Orders\OrderImporter;
use Inpost\VonHalsky\Orders\OrderRepository;
use Inpost\VonHalsky\Plugin;

/**
 * Covers OrderImporter::build() — the part the unit suite explicitly could not reach, since it needs a
 * real WC_Order and wc_create_order(). The class docblock's central claim is HPOS-first throughout
 * ("nothing here touches $wpdb->posts or postmeta, so the same code works on either storage backend"); the
 * data provider runs every assertion under both storage backends to hold it to that.
 */
final class OrderImporterTest extends \WP_UnitTestCase {

	private OrderRepository $orders;

	public function setUp(): void {
		parent::setUp();
		$this->orders = new OrderRepository();
	}

	public function tearDown(): void {
		remove_all_filters( 'inpost_vh_product_id_for_offer' );
		$this->set_reduce_stock( true );
		parent::tearDown();
	}

	private function importer(): OrderImporter {
		return new OrderImporter( new Settings(), $this->orders, new Logger( new Settings() ) );
	}

	/**
	 * @param array<string, mixed> $overrides
	 *
	 * @return array<string, mixed>
	 */
	private function order_payload( array $overrides = array() ): array {
		return array_replace_recursive(
			array(
				'id'     => 'ord-hpos-1',
				'status' => 'accepted',
				'buyer'  => array( 'firstName' => 'Anna', 'lastName' => 'Kowalska', 'email' => 'anna@example.com', 'phone' => '+48111222333' ),
				'total'  => array( 'grossPrice' => array( 'amount' => '49.95', 'currency' => 'PLN' ) ),
				'items'  => array(
					array( 'offerId' => 'off-does-not-exist', 'sku' => 'SKU-DOES-NOT-EXIST', 'name' => 'Kubek', 'quantity' => 2, 'price' => array( 'amount' => '19.95', 'currency' => 'PLN' ) ),
				),
				'delivery'        => array( 'deliveryPoint' => 'KRA010', 'method' => 'parcel_locker' ),
				'shippingAddress' => array( 'street' => 'Glowna', 'buildingNumber' => '5', 'city' => 'Krakow', 'postalCode' => '30-001', 'countryCode' => 'pl' ),
			),
			$overrides
		);
	}

	private function seed_order( array $payload_overrides = array() ): string {
		$inpost_order_id = (string) $this->order_payload( $payload_overrides )['id'];

		global $wpdb;
		$table = \Inpost\VonHalsky\Db\Schema::table( \Inpost\VonHalsky\Db\Schema::ORDER );
		$wpdb->insert(
			$table,
			array(
				'inpost_order_id' => $inpost_order_id,
				'organization_id' => 'org-1',
				'status'          => 'ACCEPTED',
				'language'        => 'pl',
				'order_data'      => (string) wp_json_encode( $this->order_payload( $payload_overrides ) ),
				'items_count'     => 1,
				'total_amount'    => '49.95',
				'total_currency'  => 'PLN',
				'created_at'      => current_time( 'mysql', true ),
				'updated_at'      => current_time( 'mysql', true ),
				'synced_at'       => current_time( 'mysql', true ),
			)
		);

		return $inpost_order_id;
	}

	/**
	 * @dataProvider storage_backend_provider
	 */
	public function test_import_creates_a_real_wc_order_with_the_marketplace_meta( bool $hpos ): void {
		$this->toggle_hpos( $hpos );

		$inpost_order_id = $this->seed_order();

		$result = $this->importer()->import( $inpost_order_id );

		self::assertTrue( $result['ok'], $result['message'] );
		self::assertGreaterThan( 0, $result['wc_order_id'] );

		$order = wc_get_order( $result['wc_order_id'] );
		self::assertInstanceOf( \WC_Order::class, $order );

		self::assertSame( 'yes', $order->get_meta( OrderImporter::META_MARKETPLACE ) );
		self::assertSame( $inpost_order_id, $order->get_meta( OrderImporter::META_ORDER_ID ) );
		self::assertSame( 'ACCEPTED', $order->get_meta( OrderImporter::META_STATUS ) );
		self::assertSame( 'KRA010', $order->get_meta( OrderImporter::META_LOCKER ) );
		self::assertSame( 'APM', $order->get_meta( OrderImporter::META_DELIVERY_TYPE ) );

		self::assertSame( 'anna@example.com', $order->get_billing_email() );
		self::assertSame( 'Anna', $order->get_shipping_first_name() );
		self::assertSame( 'Kowalska', $order->get_shipping_last_name() );
		// A locker order ships to the locker: its code leads the shipping address, the buyer's home never does.
		self::assertStringContainsString( 'KRA010', $order->get_shipping_address_1() );
		self::assertSame( 'Glowna 5', $order->get_shipping_address_2() );
		self::assertSame( 'Krakow', $order->get_shipping_city() );
		self::assertSame( 'PL', $order->get_shipping_country() );
		self::assertStringNotContainsString( 'KRA010', $order->get_billing_address_1() );

		self::assertSame( '49.95', $order->get_total() );
		self::assertSame( 'processing', $order->get_status(), 'ACCEPTED must map to WooCommerce "processing".' );
		self::assertNotEmpty( $order->get_date_paid() );

		// The offer/SKU do not match any real product, so the line must fall back to a free-text item
		// rather than being dropped or blocking the import.
		$items = $order->get_items();
		self::assertCount( 1, $items );
		$item = reset( $items );
		self::assertSame( 2, $item->get_quantity() );
		self::assertStringContainsString( 'Kubek', $item->get_name() );
	}

	/**
	 * @dataProvider storage_backend_provider
	 */
	public function test_import_resolves_a_real_product_by_offer_id_filter( bool $hpos ): void {
		$this->toggle_hpos( $hpos );

		$product = new \WC_Product_Simple();
		$product->set_name( 'Realny produkt' );
		$product->set_regular_price( '19.95' );
		$product->save();
		$product_id = $product->get_id();

		add_filter(
			'inpost_vh_product_id_for_offer',
			static function ( int $default, string $offer_id ) use ( $product_id ): int {
				return 'off-real-1' === $offer_id ? $product_id : $default;
			},
			10,
			2
		);

		$inpost_order_id = $this->seed_order(
			array( 'id' => 'ord-hpos-2', 'items' => array( array( 'offerId' => 'off-real-1', 'quantity' => 3, 'price' => array( 'amount' => '19.95', 'currency' => 'PLN' ) ) ) )
		);

		$result = $this->importer()->import( $inpost_order_id );

		self::assertTrue( $result['ok'], $result['message'] );

		$order = wc_get_order( $result['wc_order_id'] );
		$items = $order->get_items();
		self::assertCount( 1, $items );

		$item = reset( $items );
		self::assertSame( $product_id, $item->get_product_id() );
		// ECOMPLUGIN-212: a matched product is named like a free-text line, with the offer id appended.
		self::assertSame( OrderImporter::compose_item_name( 'Realny produkt', 'off-real-1' ), $item->get_name() );
		self::assertStringContainsString( 'off-real-1', $item->get_name() );

		remove_all_filters( 'inpost_vh_product_id_for_offer' );
	}

	public function test_import_is_idempotent_when_retried_after_a_successful_conversion(): void {
		$this->toggle_hpos( true );

		$inpost_order_id = $this->seed_order( array( 'id' => 'ord-hpos-3' ) );

		$first  = $this->importer()->import( $inpost_order_id );
		$second = $this->importer()->import( $inpost_order_id );

		self::assertTrue( $first['ok'] );
		self::assertTrue( $second['ok'] );
		self::assertSame( $first['wc_order_id'], $second['wc_order_id'], 'A retry must not create a second WooCommerce order.' );
	}

	/**
	 * With "Reduce stock on order import" off the stock still dropped: WooCommerce reduces it itself when the
	 * imported order reaches processing, and only the importer's own call honoured the setting. Saving the
	 * order screen then took the stock anyway, because WooCommerce reconciles line quantities with the stock
	 * already taken (wc_maybe_adjust_line_item_product_stock) regardless of the status filters.
	 *
	 * @dataProvider storage_backend_provider
	 */
	public function test_order_imported_with_the_setting_off_never_changes_stock( bool $hpos ): void {
		$this->toggle_hpos( $hpos );
		$this->set_reduce_stock( false );
		$product_id = $this->stocked_product();

		$order = $this->import_stocked_order( 'ord-stock-off-' . ( $hpos ? 'hpos' : 'legacy' ) );
		self::assertSame( 'processing', $order->get_status() );
		self::assertSame( 5, $this->stock( $product_id ), 'Import must not reduce stock.' );

		$this->save_order_screen_items( $order );
		self::assertSame( 5, $this->stock( $product_id ), 'Saving the order screen must not reduce stock.' );

		wc_get_order( $order->get_id() )->update_status( 'completed' );
		self::assertSame( 5, $this->stock( $product_id ), 'Completing the order must not reduce stock.' );

		wc_get_order( $order->get_id() )->update_status( 'cancelled' );
		self::assertSame( 5, $this->stock( $product_id ), 'Cancelling must not restore stock that was never taken.' );
		self::assertSame( 'yes', wc_get_order( $order->get_id() )->get_meta( OrderImporter::META_STOCK_UNTRACKED ) );
	}

	/**
	 * The setting is read at import: turning it on later must not count a sale that was left out on purpose.
	 */
	public function test_enabling_the_setting_after_import_does_not_reduce_stock_for_that_order(): void {
		$this->toggle_hpos( true );
		$this->set_reduce_stock( false );
		$product_id = $this->stocked_product();

		$order = $this->import_stocked_order( 'ord-stock-later-on' );
		self::assertSame( 5, $this->stock( $product_id ) );

		$this->set_reduce_stock( true );

		wc_get_order( $order->get_id() )->update_status( 'completed' );
		self::assertSame( 5, $this->stock( $product_id ), 'Completing must follow the decision taken at import.' );

		wc_get_order( $order->get_id() )->update_status( 'cancelled' );
		self::assertSame( 5, $this->stock( $product_id ) );
	}

	public function test_order_imported_with_the_setting_on_reduces_stock_and_cancelling_restores_it(): void {
		$this->toggle_hpos( true );
		$this->set_reduce_stock( true );
		$product_id = $this->stocked_product();

		$order = $this->import_stocked_order( 'ord-stock-on' );
		self::assertSame( 'no', $order->get_meta( OrderImporter::META_STOCK_UNTRACKED ) );
		self::assertSame( 3, $this->stock( $product_id ) );

		$this->save_order_screen_items( $order );
		self::assertSame( 3, $this->stock( $product_id ), 'Saving the order screen must not reduce stock twice.' );

		wc_get_order( $order->get_id() )->update_status( 'cancelled' );
		self::assertSame( 5, $this->stock( $product_id ) );
	}

	/**
	 * Orders imported before the decision was stored on the order follow the live setting, on every path:
	 * one imported with the setting off must not lose stock on "Update" either.
	 */
	public function test_order_imported_before_the_decision_was_stored_follows_the_live_setting(): void {
		$this->toggle_hpos( true );
		$this->set_reduce_stock( false );
		$product_id = $this->stocked_product();

		$order = $this->import_stocked_order( 'ord-stock-old' );
		$order->delete_meta_data( OrderImporter::META_STOCK_UNTRACKED );
		$order->save();

		$this->save_order_screen_items( $order );
		self::assertSame( 5, $this->stock( $product_id ), 'Saving the order screen must follow the live setting.' );

		wc_get_order( $order->get_id() )->update_status( 'completed' );
		self::assertSame( 5, $this->stock( $product_id ) );

		$this->set_reduce_stock( true );
		wc_get_order( $order->get_id() )->update_status( 'processing' );
		self::assertSame( 3, $this->stock( $product_id ) );
	}

	public function test_a_regular_shop_order_still_reduces_stock_with_the_setting_off(): void {
		$this->toggle_hpos( true );
		$this->set_reduce_stock( false );
		$product_id = $this->stocked_product();

		$order = wc_create_order();
		$order->add_product( wc_get_product( $product_id ), 2 );
		$order->calculate_totals();
		$order->set_status( 'processing' );
		$order->save();
		self::assertSame( 3, $this->stock( $product_id ) );

		$this->save_order_screen_items( $order );
		self::assertSame( 3, $this->stock( $product_id ) );

		wc_get_order( $order->get_id() )->update_status( 'cancelled' );
		self::assertSame( 5, $this->stock( $product_id ) );
	}

	private function set_reduce_stock( bool $reduce ): void {
		$settings = Plugin::instance()->container()->get( Settings::class );
		$settings->update( array( Settings::REDUCE_STOCK => $reduce ) );
	}

	/**
	 * A product with managed stock of 5, matched to offer off-stock-1 for the rest of the test.
	 */
	private function stocked_product(): int {
		$product = new \WC_Product_Simple();
		$product->set_name( 'Produkt ze stanem' );
		$product->set_regular_price( '19.95' );
		$product->set_manage_stock( true );
		$product->set_stock_quantity( 5 );
		$product->save();
		$product_id = $product->get_id();

		add_filter(
			'inpost_vh_product_id_for_offer',
			static fn( int $default, string $offer_id ): int => 'off-stock-1' === $offer_id ? $product_id : $default,
			10,
			2
		);

		return $product_id;
	}

	private function import_stocked_order( string $inpost_order_id ): \WC_Order {
		$inpost_order_id = $this->seed_order(
			array(
				'id'    => $inpost_order_id,
				'items' => array( array( 'offerId' => 'off-stock-1', 'quantity' => 2, 'price' => array( 'amount' => '19.95', 'currency' => 'PLN' ) ) ),
			)
		);

		$result = $this->importer()->import( $inpost_order_id );
		self::assertTrue( $result['ok'], $result['message'] );

		return wc_get_order( $result['wc_order_id'] );
	}

	/**
	 * What the order screen's "Update" sends to wc_save_order_items(): every line item, unchanged.
	 */
	private function save_order_screen_items( \WC_Order $order ): void {
		if ( ! function_exists( 'wc_save_order_items' ) ) {
			require_once WC_ABSPATH . 'includes/admin/wc-admin-functions.php';
		}

		$items = array(
			'order_item_id'        => array(),
			'order_item_name'      => array(),
			'order_item_qty'       => array(),
			'order_item_tax_class' => array(),
			'line_total'           => array(),
			'line_subtotal'        => array(),
		);

		foreach ( wc_get_order( $order->get_id() )->get_items() as $item_id => $item ) {
			$items['order_item_id'][]                  = $item_id;
			$items['order_item_name'][ $item_id ]      = $item->get_name();
			$items['order_item_qty'][ $item_id ]       = (string) $item->get_quantity();
			$items['order_item_tax_class'][ $item_id ] = $item->get_tax_class();
			$items['line_total'][ $item_id ]           = $item->get_total();
			$items['line_subtotal'][ $item_id ]        = $item->get_subtotal();
		}

		wc_save_order_items( $order->get_id(), $items );
	}

	private function stock( int $product_id ): ?int {
		return wc_get_product( $product_id )->get_stock_quantity();
	}

	/**
	 * Stage orders placed at 10:05 and paid at 10:07 read "created/paid 10:11" (the sync), showed the cron
	 * runner's 127.0.0.1 as the customer IP and labelled a courier delivery "InPost — dostawa".
	 *
	 * @dataProvider storage_backend_provider
	 */
	public function test_import_dates_the_order_by_the_marketplace_and_keeps_the_courier_details( bool $hpos ): void {
		$this->toggle_hpos( $hpos );

		$inpost_order_id = $this->seed_order(
			array(
				'id'             => 'ord-dates-' . ( $hpos ? 'hpos' : 'legacy' ),
				'createdAt'      => '2026-10-01T12:05:59+02:00',
				'delivery'       => array( 'deliveryType' => 'COURIER', 'deliveryPoint' => '', 'courierNote' => 'Dzwonić przed przyjazdem' ),
				'comment'        => 'Ala ma kota',
				'paymentDetails' => array(
					'payments' => array(
						array( 'paymentType' => 'BLIK_CODE', 'paymentDate' => '2026-10-01T10:06:10Z' ),
						array( 'paymentType' => 'CARD', 'paymentDate' => '2026-10-01T10:07:00Z' ),
					),
				),
			)
		);

		$result = $this->importer()->import( $inpost_order_id );
		self::assertTrue( $result['ok'], $result['message'] );

		$order = wc_get_order( $result['wc_order_id'] );
		self::assertInstanceOf( \WC_Order::class, $order );

		self::assertSame( strtotime( '2026-10-01 10:05:59 UTC' ), $order->get_date_created()?->getTimestamp() );
		self::assertSame( strtotime( '2026-10-01 10:07:00 UTC' ), $order->get_date_paid()?->getTimestamp() );
		self::assertSame( '', $order->get_customer_ip_address() );
		self::assertSame( 'Ala ma kota', $order->get_customer_note() );
		self::assertNotEmpty(
			array_filter(
				wc_get_order_notes( array( 'order_id' => $order->get_id() ) ),
				static fn( $note ): bool => str_contains( $note->content, 'Dzwonić przed przyjazdem' )
			),
			'The courier note must reach the merchant on the order.'
		);

		$shipping = $order->get_items( 'shipping' );
		self::assertCount( 1, $shipping );
		self::assertSame( 'InPost Kurier', reset( $shipping )->get_method_title() );
	}

	/**
	 * @return array<string, array{0:bool}>
	 */
	public static function storage_backend_provider(): array {
		return array(
			'HPOS (custom order tables)' => array( true ),
			'legacy (posts/postmeta)'    => array( false ),
		);
	}

	private function toggle_hpos( bool $enabled ): void {
		update_option( 'woocommerce_custom_orders_table_enabled', $enabled ? 'yes' : 'no' );
		self::assertSame( $enabled, OrderUtil::custom_orders_table_usage_is_enabled() );
	}
}
