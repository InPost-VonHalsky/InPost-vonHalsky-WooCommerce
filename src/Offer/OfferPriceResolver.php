<?php
/**
 * The price an offer is sold for at InPost (GOKINT-1139).
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Offer;

use Inpost\VonHalsky\Config\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Turns a shop price into the InPost price.
 *
 * Automatic offers take the shop price (active, i.e. with a running sale, or regular), change it by the
 * configured percent and round it; the `inpost_vh_offer_price` filter has the last word, e.g. for a wholesale
 * prices plugin. A manual price is sent as it is: shop price changes and these settings do not touch it.
 *
 * With the default settings (active price, 0%, no rounding) the InPost price is the shop price, as before.
 */
final class OfferPriceResolver {

	public const MODE_AUTO   = 'auto';
	public const MODE_MANUAL = 'manual';

	public const ROUNDING_NONE    = 'none';
	public const ROUNDING_X99     = 'x99';
	public const ROUNDING_INTEGER = 'integer';
	public const ROUNDINGS        = array( self::ROUNDING_NONE, self::ROUNDING_X99, self::ROUNDING_INTEGER );

	public const MIN_PERCENT = -90.0;
	public const MAX_PERCENT = 500.0;

	/**
	 * Constructor.
	 *
	 * @param Settings $settings Settings.
	 */
	public function __construct( private Settings $settings ) {}

	/**
	 * The InPost price of an offer.
	 *
	 * @param \WC_Product          $product Product.
	 * @param array<string, mixed> $price   Stored price satellite (price_mode, manual_price), empty for a new offer.
	 *
	 * @return array{amount:string, shop:string, mode:string} Money as fixed-point strings with 2 decimals.
	 */
	public function resolve( \WC_Product $product, array $price = array() ): array {
		$shop = $this->shop_price( $product );

		if ( self::is_manual( $price ) ) {
			return array(
				'amount' => self::money( (float) $price['manual_price'] ),
				'shop'   => self::money( $shop ),
				'mode'   => self::MODE_MANUAL,
			);
		}

		$amount = self::calculate( $shop, $this->percent(), $this->rounding() );

		/**
		 * Filters the InPost price of an automatic offer.
		 *
		 * @param float                $amount  Price after the % change and rounding.
		 * @param \WC_Product          $product Product.
		 * @param array<string, mixed> $price   Stored price satellite.
		 */
		$filtered = apply_filters( 'inpost_vh_offer_price', $amount, $product, $price );

		return array(
			'amount' => self::money( is_numeric( $filtered ) ? (float) $filtered : $amount ),
			'shop'   => self::money( $shop ),
			'mode'   => self::MODE_AUTO,
		);
	}

	/**
	 * The shop price the InPost price is based on.
	 *
	 * @param \WC_Product $product Product.
	 */
	public function shop_price( \WC_Product $product ): float {
		$price = 'regular' === $this->settings->get_string( Settings::PRICE_SOURCE, 'active' )
			? $product->get_regular_price()
			: $product->get_price();

		// A product with only a sale price, or none at all, falls back to the active price.
		if ( '' === $price || null === $price ) {
			$price = $product->get_price();
		}

		return '' === $price || null === $price ? 0.0 : (float) $price;
	}

	/**
	 * Apply the % change and the rounding to a gross price.
	 *
	 * Rounding to ,99 takes the ,99 of the zloty the price falls in: 109,40 -> 109,99, while a whole amount goes
	 * down a grosz, 110,00 -> 109,99 (the GOKINT-1139 acceptance case; PrestaShop's floor + 0,99 would give
	 * 110,99). A rounding never turns a positive price into zero.
	 *
	 * @param float  $price    Gross shop price.
	 * @param float  $percent  Change in percent, e.g. 10 or -5.
	 * @param string $rounding One of ROUNDINGS.
	 */
	public static function calculate( float $price, float $percent, string $rounding ): float {
		if ( $price <= 0 ) {
			return 0.0;
		}

		$adjusted = round( $price * ( 1 + $percent / 100 ), 2 );

		$rounded = match ( $rounding ) {
			self::ROUNDING_X99     => ceil( $adjusted ) - 0.01,
			self::ROUNDING_INTEGER => round( $adjusted ),
			default                => $adjusted,
		};

		return $rounded > 0 ? round( $rounded, 2 ) : $adjusted;
	}

	/**
	 * Configured % change, clamped to the allowed range.
	 */
	public function percent(): float {
		$raw = str_replace( ',', '.', $this->settings->get_string( Settings::PRICE_PERCENT, '0' ) );

		return is_numeric( $raw ) ? max( self::MIN_PERCENT, min( self::MAX_PERCENT, (float) $raw ) ) : 0.0;
	}

	/**
	 * Configured rounding.
	 */
	public function rounding(): string {
		$rounding = $this->settings->get_string( Settings::PRICE_ROUNDING, self::ROUNDING_NONE );

		return in_array( $rounding, self::ROUNDINGS, true ) ? $rounding : self::ROUNDING_NONE;
	}

	/**
	 * Whether the settings change prices at all (anything but active price, 0% and no rounding).
	 */
	public function is_default(): bool {
		return 0.0 === $this->percent()
			&& self::ROUNDING_NONE === $this->rounding()
			&& 'active' === $this->settings->get_string( Settings::PRICE_SOURCE, 'active' );
	}

	/**
	 * Whether a stored price is a usable manual price.
	 *
	 * @param array<string, mixed> $price Stored price satellite.
	 */
	public static function is_manual( array $price ): bool {
		return self::MODE_MANUAL === ( $price['price_mode'] ?? self::MODE_AUTO )
			&& is_numeric( $price['manual_price'] ?? null )
			&& (float) $price['manual_price'] > 0;
	}

	/**
	 * A price typed by the merchant ("49,99", "49.9", "1 299,00") as a fixed-point string; null when it is not a
	 * positive amount.
	 *
	 * @param string $raw Typed value.
	 */
	public static function parse_money( string $raw ): ?string {
		$value = str_replace( array( ' ', "\u{00a0}", ',' ), array( '', '', '.' ), trim( $raw ) );

		if ( 1 !== preg_match( '/^\d+(\.\d{1,2})?$/', $value ) || (float) $value <= 0 ) {
			return null;
		}

		return self::money( (float) $value );
	}

	/**
	 * A percent for storage: no trailing zeros, a dot as separator.
	 *
	 * @param float $percent Percent.
	 */
	public static function format_percent( float $percent ): string {
		$text = rtrim( rtrim( number_format( $percent, 2, '.', '' ), '0' ), '.' );

		return '-0' === $text ? '0' : $text;
	}

	/**
	 * Money as a fixed-point string.
	 *
	 * @param float $amount Amount.
	 */
	public static function money( float $amount ): string {
		return number_format( max( 0.0, $amount ), 2, '.', '' );
	}
}
