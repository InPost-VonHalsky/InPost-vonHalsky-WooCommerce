<?php
/**
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Tests\Integration\Orders;

use Inpost\VonHalsky\Orders\MarketplaceGateway;

/**
 * Every imported order read "Payment via inpost_vonhalsky": WooCommerce names the payment method on the order
 * screen only from a registered gateway, and none was registered.
 */
final class MarketplaceGatewayTest extends \WP_UnitTestCase {

	public function test_order_screen_can_name_the_marketplace_payment_method(): void {
		$gateways = WC()->payment_gateways()->payment_gateways();

		self::assertArrayHasKey( MarketplaceGateway::ID, $gateways );
		self::assertSame( MarketplaceGateway::title(), $gateways[ MarketplaceGateway::ID ]->get_title() );
	}

	public function test_marketplace_payment_method_is_never_offered_at_checkout(): void {
		self::assertArrayNotHasKey( MarketplaceGateway::ID, WC()->payment_gateways()->get_available_payment_gateways() );
	}

	public function test_order_imported_before_the_rename_shows_the_current_payment_method_title(): void {
		$order = wc_create_order();
		$order->set_payment_method( MarketplaceGateway::ID );
		$order->set_payment_method_title( 'InPost Buy (marketplace)' );
		$order->save();

		$order = wc_get_order( $order->get_id() );

		self::assertSame( MarketplaceGateway::title(), $order->get_payment_method_title() );
		self::assertSame( 'InPost Buy (marketplace)', $order->get_payment_method_title( 'edit' ) );
	}

	public function test_order_paid_with_another_gateway_keeps_its_payment_method_title(): void {
		$order = wc_create_order();
		$order->set_payment_method( 'bacs' );
		$order->set_payment_method_title( 'Direct bank transfer' );
		$order->save();

		self::assertSame( 'Direct bank transfer', wc_get_order( $order->get_id() )->get_payment_method_title() );
	}
}
