<?php
/**
 * Payment method of imported marketplace orders.
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Orders;

defined( 'ABSPATH' ) || exit;

/**
 * The payment method an imported order carries: the buyer paid InPost, not this shop.
 *
 * Registered only so WooCommerce can name it. The order screen reads the title from the registered gateway
 * and shows the bare method id otherwise, so every imported order read "Payment via inpost_vonhalsky". It is
 * never available at checkout.
 */
final class MarketplaceGateway extends \WC_Payment_Gateway {

	/**
	 * Payment method id stored on imported orders.
	 */
	public const ID = 'inpost_vonhalsky';

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->id                 = self::ID;
		$this->method_title       = self::title();
		$this->title              = self::title();
		$this->method_description = __( 'Zamówienia z marketplace InPost są opłacane w InPost. Ta metoda nie pojawia się w kasie sklepu.', 'inpost-vonhalsky' );
		$this->has_fields         = false;
		$this->enabled            = 'no';
		$this->supports           = array();
	}

	/**
	 * The title shown on an imported order.
	 */
	public static function title(): string {
		return __( 'InPost Von Halsky', 'inpost-vonhalsky' );
	}

	/**
	 * Never offered at checkout.
	 */
	public function is_available(): bool {
		return false;
	}
}
