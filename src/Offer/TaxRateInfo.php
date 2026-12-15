<?php
/**
 * VAT label sent as price.taxRateInfo (B5).
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Offer;

use Inpost\VonHalsky\Config\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Resolves the tax rate label InPost requires on every offer price.
 *
 * The API rejects an offer without price.taxRateInfo (non-nullable string, max 100). Its format is not
 * enumerated in the OpenAPI contract; InPost's own Magento module and the third-party InPost Buy SDK both
 * send a percentage label such as "23%" or "8%", so that is the format produced here. The rate comes from
 * the product's WooCommerce tax class at the shop's base location; shops that do not use WooCommerce taxes
 * fall back to a configurable default.
 */
final class TaxRateInfo {

	/**
	 * Width of offer_price.tax_rate_info; the API itself allows 100 characters.
	 */
	public const MAX_LENGTH = 20;

	/**
	 * Standard Polish VAT rate, used when nothing better is configured.
	 */
	public const DEFAULT_LABEL = '23%';

	/**
	 * The label for a product, derived from its tax class when WooCommerce taxes are in use.
	 *
	 * @param \WC_Product $product  Product or variation.
	 * @param Settings    $settings Settings.
	 */
	public static function for_product( \WC_Product $product, Settings $settings ): string {
		if ( function_exists( 'wc_tax_enabled' ) && wc_tax_enabled() ) {
			// With taxes on, "not taxable" is an explicit merchant decision that WooCommerce applies as 0%.
			if ( ! $product->is_taxable() ) {
				return self::format_rate( 0.0 );
			}

			$rates = \WC_Tax::get_base_tax_rates( $product->get_tax_class() );

			if ( is_array( $rates ) && array() !== $rates ) {
				$total = 0.0;

				foreach ( $rates as $rate ) {
					$total += is_array( $rate ) ? (float) ( $rate['rate'] ?? 0 ) : 0.0;
				}

				return self::format_rate( $total );
			}
		}

		return self::fallback( $settings );
	}

	/**
	 * The configured default label, or the standard rate when none is set.
	 *
	 * @param Settings $settings Settings.
	 */
	public static function fallback( Settings $settings ): string {
		$configured = self::normalize( $settings->get_string( Settings::DEFAULT_TAX_RATE_INFO, self::DEFAULT_LABEL ) );

		return '' !== $configured ? $configured : self::DEFAULT_LABEL;
	}

	/**
	 * Format a percentage without trailing zeros: 23.0000 → "23%", 5.5 → "5.5%".
	 *
	 * @param float $rate Rate in percent.
	 */
	public static function format_rate( float $rate ): string {
		$number = rtrim( rtrim( number_format( max( 0.0, $rate ), 4, '.', '' ), '0' ), '.' );

		return ( '' === $number ? '0' : $number ) . '%';
	}

	/**
	 * Trim a stored or submitted label to what the column holds.
	 *
	 * @param string $label Raw label.
	 */
	public static function normalize( string $label ): string {
		return mb_substr( trim( $label ), 0, self::MAX_LENGTH );
	}
}
