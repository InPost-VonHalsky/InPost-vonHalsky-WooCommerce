<?php
/**
 * EAN lookup on a WooCommerce product.
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Offer;

use Inpost\VonHalsky\Config\Settings;
use Inpost\VonHalsky\Mapping\ShopAttributeProvider;

defined( 'ABSPATH' ) || exit;

/**
 * Finds a product's EAN the one way the whole plugin agrees on.
 *
 * Offer creation, bulk pre-validation and "Suggest a category" all ask the same question; answering it in
 * three places let them drift, so a product whose EAN lives only in the mapped source got an offer with an
 * EAN but a pre-validation warning and a name-based hint claiming it had none.
 */
final class EanResolver {

	/**
	 * Constructor.
	 *
	 * @param Settings              $settings        Settings.
	 * @param ShopAttributeProvider $shop_attributes Shop data sources.
	 */
	public function __construct(
		private Settings $settings,
		private ShopAttributeProvider $shop_attributes
	) {}

	/**
	 * The EAN to use, or '' when the product has none.
	 *
	 * Tries the source configured in the product field mapping first, then WooCommerce 9.2's native field,
	 * then the common plugin meta keys. EAN has no single home in WooCommerce, so guessing in a documented
	 * order beats requiring the merchant to configure it before anything works.
	 *
	 * @param \WC_Product $product Product.
	 */
	public function resolve( \WC_Product $product ): string {
		$mapped = $this->settings->field_source( 'ean' );

		if ( '' !== $mapped ) {
			$value = $this->shop_attributes->read_single( $mapped, $product );

			if ( '' !== $value ) {
				return $value;
			}
		}

		if ( method_exists( $product, 'get_global_unique_id' ) ) {
			$native = trim( (string) $product->get_global_unique_id() );

			if ( '' !== $native ) {
				return $native;
			}
		}

		foreach ( array( '_ean', '_gtin', '_wpm_gtin_code', '_alg_ean' ) as $meta_key ) {
			$value = trim( (string) $product->get_meta( $meta_key, true ) );

			if ( '' !== $value ) {
				return $value;
			}
		}

		return '';
	}
}
