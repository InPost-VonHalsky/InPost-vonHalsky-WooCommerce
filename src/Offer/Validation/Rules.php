<?php
/**
 * Field-level validation rules (F08).
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Offer\Validation;

defined( 'ABSPATH' ) || exit;

/**
 * The individual checks an offer must pass, as pure functions.
 *
 * Separated from the validator that orchestrates them so each rule can be tested against its edge cases
 * without constructing an offer, a product or a database. In the source modules these live inline inside a
 * 351-line service and a 676-line service respectively, which is why their boundary conditions are
 * unverifiable.
 *
 * Every method answers one question and returns a bool or a reason string. No side effects, no logging.
 */
final class Rules {

	/**
	 * Minimum and maximum GTIN lengths InPost accepts.
	 */
	private const GTIN_LENGTHS = array( 8, 12, 13, 14 );

	/**
	 * Whether a GTIN/EAN is structurally valid, checksum included.
	 *
	 * A real checksum rather than a length check. Publication without a valid EAN is impossible per the
	 * requirement, so a typo that passes a length check would be rejected by InPost with a message the
	 * merchant has to decode — far better to say "the check digit is wrong" while they are looking at the
	 * field.
	 *
	 * Accepts GTIN-8, GTIN-12 (UPC-A), GTIN-13 (EAN-13) and GTIN-14.
	 *
	 * @param string $value Candidate EAN.
	 */
	public static function is_valid_gtin( string $value ): bool {
		$digits = preg_replace( '/\D/', '', $value );

		if ( null === $digits || '' === $digits ) {
			return false;
		}

		if ( ! in_array( strlen( $digits ), self::GTIN_LENGTHS, true ) ) {
			return false;
		}

		// An all-zero code is structurally valid but never a real product.
		if ( 0 === (int) $digits ) {
			return false;
		}

		return self::gtin_check_digit( substr( $digits, 0, -1 ) ) === (int) substr( $digits, -1 );
	}

	/**
	 * The check digit for a GTIN body.
	 *
	 * Weights alternate 3 and 1 from the rightmost body digit leftwards, for every GTIN length.
	 *
	 * @param string $body The code without its check digit.
	 */
	public static function gtin_check_digit( string $body ): int {
		$sum      = 0;
		$position = 0;

		for ( $i = strlen( $body ) - 1; $i >= 0; $i-- ) {
			$weight = 0 === $position % 2 ? 3 : 1;
			$sum   += ( (int) $body[ $i ] ) * $weight;
			++$position;
		}

		return ( 10 - ( $sum % 10 ) ) % 10;
	}

	/**
	 * Whether an image URL will be accepted by InPost.
	 *
	 * **This is the single most valuable check in the plugin.** The requirement names non-HTTPS image links
	 * as the most common cause of publication failure, and neither source module checks for it — the offer is
	 * built, sent, and rejected by the API with an error that does not obviously point at the scheme.
	 *
	 * Every WordPress attachment URL derives from the site URL, so a shop served over plain HTTP produces
	 * exclusively unusable image links, and every single offer fails. Catching it locally turns a confusing
	 * API rejection into a sentence the merchant can act on.
	 *
	 * @param string $url Image URL.
	 *
	 * @return string '' when acceptable, otherwise a machine-readable reason.
	 */
	public static function image_url_problem( string $url ): string {
		$url = trim( $url );

		if ( '' === $url ) {
			return 'empty';
		}

		$parts = wp_parse_url( $url );

		if ( ! is_array( $parts ) || ! isset( $parts['scheme'], $parts['host'] ) ) {
			return 'malformed';
		}

		if ( 'https' !== strtolower( (string) $parts['scheme'] ) ) {
			return 'not_https';
		}

		$host = strtolower( (string) $parts['host'] );

		// InPost has to fetch the image, so it must be reachable from the internet. A localhost or private
		// address means a dev environment, and the offer would fail for a reason invisible in the payload.
		if ( self::is_unreachable_host( $host ) ) {
			return 'unreachable_host';
		}

		// The API caps the URL field at 2048 characters.
		if ( strlen( $url ) > 2048 ) {
			return 'too_long';
		}

		return '';
	}

	/**
	 * Whether a host is one InPost's servers could never fetch from.
	 *
	 * @param string $host Hostname, lowercased.
	 */
	public static function is_unreachable_host( string $host ): bool {
		if ( in_array( $host, array( 'localhost', '127.0.0.1', '::1', '0.0.0.0' ), true ) ) {
			return true;
		}

		// Reserved development TLDs.
		foreach ( array( '.local', '.localhost', '.test', '.invalid', '.example' ) as $suffix ) {
			if ( str_ends_with( $host, $suffix ) ) {
				return true;
			}
		}

		// RFC 1918 and link-local ranges.
		if ( 1 === preg_match( '/^(10\.|192\.168\.|169\.254\.|172\.(1[6-9]|2\d|3[01])\.)/', $host ) ) {
			return true;
		}

		return false;
	}

	/**
	 * Whether a phone number is in an acceptable international form.
	 *
	 * InPost wants E.164-ish input. Separators are tolerated because merchants type them, but the digit count
	 * has to be plausible.
	 *
	 * @param string $value Phone number.
	 */
	public static function is_valid_international_phone( string $value ): bool {
		$value = trim( $value );

		if ( '' === $value ) {
			return false;
		}

		// A leading + is expected; without it we cannot know the country.
		if ( ! str_starts_with( $value, '+' ) ) {
			return false;
		}

		$digits = preg_replace( '/\D/', '', $value );

		if ( null === $digits ) {
			return false;
		}

		$length = strlen( $digits );

		// E.164 allows at most 15 digits; fewer than 8 cannot be a full international number.
		return $length >= 8 && $length <= 15;
	}

	/**
	 * Whether a country code is a plausible ISO 3166-1 alpha-2 value.
	 *
	 * @param string $value Country code.
	 */
	public static function is_valid_country_code( string $value ): bool {
		return 1 === preg_match( '/^[A-Za-z]{2}$/', trim( $value ) );
	}

	/**
	 * Whether an email address is usable.
	 *
	 * @param string $value Email.
	 */
	public static function is_valid_email( string $value ): bool {
		$value = trim( $value );

		return '' !== $value && is_email( $value ) !== false;
	}

	/**
	 * Which of the four dimensions a set lacks.
	 *
	 * Zero counts as missing: the API's minimum for every dimension is 1, so a zero is never worth sending,
	 * and a merchant looking at three filled fields does not immediately see the empty fourth.
	 *
	 * @param array{width?:mixed, height?:mixed, length?:mixed, weight?:mixed} $dimensions Dimensions.
	 *
	 * @return string[] Names of the missing dimensions.
	 */
	public static function missing_dimensions( array $dimensions ): array {
		$missing = array();

		foreach ( array( 'width', 'height', 'length', 'weight' ) as $key ) {
			$value = $dimensions[ $key ] ?? null;

			if ( null === $value || '' === $value || ! is_numeric( $value ) || (float) $value <= 0 ) {
				$missing[] = $key;
			}
		}

		return $missing;
	}

	/**
	 * Whether a product can be identified without an EAN.
	 *
	 * Ported from Magento's hasAlternativeIdentification(): brand plus manufacturer part number is the
	 * recognised substitute. Only consulted when the merchant has explicitly opted into allowing it, since
	 * the default is that publication without an EAN is impossible.
	 *
	 * @param string $brand Brand.
	 * @param string $mpn   Manufacturer product number.
	 */
	public static function has_alternative_identification( string $brand, string $mpn ): bool {
		return '' !== trim( $brand ) && '' !== trim( $mpn );
	}

	/**
	 * Whether a price is publishable.
	 *
	 * @param mixed $amount Price.
	 */
	public static function is_valid_price( mixed $amount ): bool {
		if ( ! is_numeric( $amount ) ) {
			return false;
		}

		// Zero is refused: a free marketplace listing is almost always an unset price rather than an intent.
		return (float) $amount > 0;
	}

	/**
	 * Whether a stock quantity is publishable.
	 *
	 * @param mixed $quantity Quantity.
	 */
	public static function is_valid_stock( mixed $quantity ): bool {
		if ( ! is_numeric( $quantity ) ) {
			return false;
		}

		return (int) $quantity >= 0;
	}

	/**
	 * Trim a string to a maximum length without splitting a multibyte character.
	 *
	 * The API enforces maxLength on several fields and rejects the whole payload when one overflows, so
	 * truncating locally converts a hard failure into a cosmetic one.
	 *
	 * @param string $value  Value.
	 * @param int    $length Maximum length.
	 */
	public static function clamp( string $value, int $length ): string {
		if ( $length <= 0 ) {
			return '';
		}

		return mb_substr( $value, 0, $length );
	}
}
