<?php
/**
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Tests\Unit\Orders;

use Inpost\VonHalsky\Db\Query;
use Inpost\VonHalsky\Orders\OrderNormalizer;
use InpostApi\ObjectSerializer;
use PHPUnit\Framework\TestCase;

final class OrderNormalizerTest extends TestCase {
	public function test_scoped_sdk_order_preserves_offer_product_and_final_money(): void {
		$fixture = file_get_contents( dirname( __DIR__, 2 ) . '/fixtures/scoped-sdk/orders.json' );
		self::assertIsString( $fixture );

		$source   = json_decode( $fixture, true, 512, JSON_THROW_ON_ERROR );
		$response = ObjectSerializer::deserialize( $fixture, '\\InpostApi\\Model\\Orders' );
		$orders   = $response->getData();
		self::assertCount( 1, $orders );

		$order = OrderNormalizer::normalize( $orders[0] );
		$raw   = $source['data'][0];
		$item  = $raw['orderLines'][0]['offer'];

		self::assertSame( $raw['id'], $order['inpost_order_id'] );
		self::assertSame( (string) $raw['finalPrice']['amount'], $order['total_amount'] );
		self::assertSame( $raw['finalPrice']['currency'], $order['total_currency'] );
		self::assertSame( $item['offerId'], $order['items'][0]['offer_id'] );
		self::assertSame( $item['product']['name'], $order['items'][0]['name'] );
		self::assertSame( $item['product']['sku'], $order['items'][0]['sku'] );
		self::assertSame( $item['product']['ean'], $order['items'][0]['ean'] );
		self::assertSame( (string) $item['finalPrice']['amount'], $order['items'][0]['unit_price'] );
		self::assertSame( $item['finalPrice']['currency'], $order['items'][0]['currency'] );
		self::assertSame( 'COURIER', $order['delivery']['type'] );
		self::assertSame( (string) $raw['delivery']['price']['amount'], $order['delivery']['amount'] );
		self::assertSame( $raw['delivery']['price']['currency'], $order['delivery']['currency'] );
		// The repository dates the order from this; the SDK must hand it over in a parseable form.
		self::assertSame( '2026-01-01 00:00:00', Query::to_utc( $order['created_at'] ) );
		self::assertSame( '2026-01-01 00:00:00', Query::to_utc( $order['paid_at'] ) );
	}

	/**
	 * @return array<string, mixed> The anonymized stage order as the API sends it.
	 */
	private static function stage_order(): array {
		$fixture = (string) file_get_contents( dirname( __DIR__, 2 ) . '/fixtures/scoped-sdk/orders.json' );

		return json_decode( $fixture, true, 512, JSON_THROW_ON_ERROR )['data'][0];
	}

	public function test_invoice_is_the_billing_address_and_the_buyer_address_the_shipping_one(): void {
		$raw   = self::stage_order();
		$order = OrderNormalizer::normalize( $raw );

		self::assertSame( $raw['invoice']['address']['street'], $order['billing']['street'] );
		self::assertSame( $raw['invoice']['taxId'], $order['billing']['tax_id'] );
		self::assertSame( $raw['customer']['address']['street'], $order['shipping']['street'] );
		self::assertSame( $raw['customer']['address']['building'], $order['shipping']['building'] );
		self::assertSame( $raw['customer']['address']['flat'], $order['shipping']['apartment'] );
		self::assertSame( $raw['customer']['address']['postCode'], $order['shipping']['postal_code'] );
	}

	/**
	 * The stage order asks for an invoice as PERSON with a company name and a NIP (a sole trader).
	 */
	public function test_invoice_block_is_an_invoice_request_with_its_legal_form(): void {
		$order = OrderNormalizer::normalize( self::stage_order() );

		self::assertSame( array( 'requested' => true, 'legal_form' => 'PERSON' ), $order['invoice'] );
	}

	public function test_null_or_missing_invoice_is_no_invoice_request(): void {
		$raw            = self::stage_order();
		$raw['invoice'] = null;

		self::assertSame( array( 'requested' => false, 'legal_form' => '' ), OrderNormalizer::normalize( $raw )['invoice'] );

		unset( $raw['invoice'] );

		self::assertSame( array( 'requested' => false, 'legal_form' => '' ), OrderNormalizer::normalize( $raw )['invoice'] );
	}

	/**
	 * A courier delivery block carries the recipient's name and phone but no address; stage imported every
	 * such order with empty billing and shipping addresses.
	 */
	public function test_courier_order_without_invoice_uses_the_buyer_address_for_both(): void {
		$raw = self::stage_order();
		unset( $raw['invoice'], $raw['delivery']['address'] );
		$raw['delivery']['deliveryType'] = 'COURIER';

		$order = OrderNormalizer::normalize( $raw );

		foreach ( array( 'billing', 'shipping' ) as $type ) {
			self::assertSame( $raw['customer']['address']['city'], $order[ $type ]['city'] );
			self::assertSame( $raw['customer']['address']['building'], $order[ $type ]['building'] );
			self::assertSame( strtoupper( $raw['customer']['address']['countryCode'] ), $order[ $type ]['country'] );
		}
	}

	/**
	 * Stage order E9HAWV2: courier to another city than the buyer's, with a remark. The parcel address was
	 * taken from the buyer and the remark dropped.
	 */
	public function test_courier_order_ships_to_the_delivery_address_and_keeps_the_remarks(): void {
		$raw                             = self::stage_order();
		$raw['delivery']['deliveryType'] = 'COURIER';
		$raw['delivery']['address']      = array( 'street' => 'Kurierska', 'building' => '7', 'flat' => '2', 'city' => 'Poznań', 'postCode' => '60-001', 'countryCode' => 'PL' );
		$raw['delivery']['courierNote']  = 'Dzwonić przed przyjazdem';
		$raw['comment']                  = 'Ala ma kota';

		$order = OrderNormalizer::normalize( $raw );

		self::assertSame( 'Kurierska', $order['shipping']['street'] );
		self::assertSame( 'Poznań', $order['shipping']['city'] );
		self::assertSame( '60-001', $order['shipping']['postal_code'] );
		self::assertSame( $raw['delivery']['name'], $order['shipping']['name'] );
		self::assertSame( $raw['invoice']['address']['street'], $order['billing']['street'] );
		self::assertSame( 'Ala ma kota', $order['comment'] );
		self::assertSame( 'Dzwonić przed przyjazdem', $order['delivery']['courier_note'] );
	}

	/**
	 * The API reports REJECTED/CANCELED (SDK OrderStatus). REJECTED was not terminal, so the 15 rejected stage
	 * orders were re-imported and counted as failures on every sync.
	 */
	public function test_api_rejection_and_cancellation_are_terminal(): void {
		foreach ( array( 'REJECTED', 'CANCELED', 'REFUSED' ) as $status ) {
			self::assertTrue( OrderNormalizer::is_terminal_negative( $status ), $status );
			self::assertFalse( OrderNormalizer::is_importable( $status ), $status );
			self::assertSame( 'cancelled', OrderNormalizer::to_wc_status( $status ), $status );
		}

		self::assertFalse( OrderNormalizer::is_terminal_negative( 'CREATED' ) );
	}

	/**
	 * A parcel locker order was imported with the buyer's home address as the shipping one, so the shop
	 * showed a home delivery while InPost delivers to the locker.
	 */
	public function test_locker_order_ships_to_the_locker_not_the_buyer_address(): void {
		$raw = self::stage_order();
		unset( $raw['invoice'] );
		$raw['delivery']['deliveryType']  = 'APM';
		$raw['delivery']['deliveryPoint'] = 'KIE101';
		$raw['delivery']['address']       = null;

		$order = OrderNormalizer::normalize( $raw );

		self::assertSame( 'KIE101', $order['shipping']['locker'] );
		self::assertSame( $raw['delivery']['name'], $order['shipping']['name'] );
		self::assertSame( strtoupper( $raw['customer']['address']['countryCode'] ), $order['shipping']['country'] );
		self::assertArrayNotHasKey( 'street', $order['shipping'] );
		self::assertArrayNotHasKey( 'city', $order['shipping'] );
		self::assertArrayNotHasKey( 'postal_code', $order['shipping'] );
		self::assertSame( $raw['customer']['address']['street'], $order['billing']['street'] );
	}

	public function test_paid_at_is_the_latest_reported_payment(): void {
		$raw                   = self::stage_order();
		$raw['paymentDetails'] = array(
			'payments' => array(
				array( 'paymentType' => 'CARD', 'paymentDate' => '2026-10-01T10:07:00Z' ),
				array( 'paymentType' => 'BLIK_CODE', 'paymentDate' => '2026-10-01T10:06:10Z' ),
			),
		);

		self::assertSame( '2026-10-01T10:07:00Z', OrderNormalizer::normalize( $raw )['paid_at'] );

		unset( $raw['paymentDetails'] );

		self::assertSame( '', OrderNormalizer::normalize( $raw )['paid_at'] );
	}
}
