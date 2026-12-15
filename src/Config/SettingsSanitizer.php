<?php
/**
 * Settings input sanitization.
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Config;

use Inpost\VonHalsky\Emails\EmailControl;
use Inpost\VonHalsky\Offer\OfferPriceResolver;
use Inpost\VonHalsky\Offer\TaxRateInfo;
use Inpost\VonHalsky\Offer\Validation\Rules;

defined( 'ABSPATH' ) || exit;

/**
 * The sanitize_callback for the settings option.
 *
 * Every value that reaches the database passes through here. Rules:
 *
 *  - Unknown keys are dropped. Only keys in Settings::defaults() survive.
 *  - Numeric values are clamped to Settings::bounds() at save time as well as at read time. Belt and
 *    braces, because a value can also arrive via update_option() from WP-CLI.
 *  - An empty client secret means "leave the stored one alone", not "erase it". Password fields render
 *    empty for safety, so treating empty as a deletion would wipe the credential on every unrelated
 *    save — a bug both source modules explicitly work around.
 *  - The client secret is encrypted here, so plaintext never reaches wp_options.
 */
final class SettingsSanitizer {

	/**
	 * Constructor.
	 *
	 * @param Settings $settings Current settings, used to preserve unchanged secrets.
	 */
	public function __construct( private Settings $settings ) {}

	/**
	 * Sanitize the submitted settings array.
	 *
	 * @param mixed $input Raw $_POST value.
	 *
	 * @return array<string, mixed>
	 */
	public function sanitize( mixed $input ): array {
		$input    = is_array( $input ) ? $input : array();
		$defaults = Settings::defaults();
		$current  = $this->settings->all();
		$clean    = array();

		foreach ( $defaults as $key => $default ) {
			$has   = array_key_exists( $key, $input );
			$value = $has ? $input[ $key ] : null;

			switch ( $key ) {
				case Settings::CLIENT_SECRET:
					$clean[ $key ] = $this->sanitize_secret( is_scalar( $value ) ? (string) $value : '', (string) ( $current[ $key ] ?? '' ) );
					break;

				case Settings::API_URL:
				case Settings::AUTH_URL:
				case Settings::SANDBOX_API_URL:
				case Settings::SANDBOX_AUTH_URL:
				case Settings::ORGS_ENDPOINT:
				case Settings::IMAGE_BASE_URL:
					$clean[ $key ] = $this->sanitize_url( $value, (string) $default );
					break;

				case Settings::IMAGE_OVERRIDE_URL:
					// Test-only fixed image URL sent for every offer image. Kept as typed (no trailing-slash trim): it
					// points at one file. Same https / public-host / length rules the collector enforces on every URL.
					$raw           = is_scalar( $value ) ? trim( (string) $value ) : '';
					$url           = esc_url_raw( $raw, array( 'https' ) );
					$clean[ $key ] = ( '' !== $url && '' === Rules::image_url_problem( $url ) ) ? $url : '';

					if ( '' !== $raw && '' === $clean[ $key ] ) {
						add_settings_error(
							Settings::OPTION,
							'inpost_vh_image_override_url',
							__( 'Adres zdjęcia zastępczego musi być bezwzględnym, publicznym adresem https://.', 'inpost-vonhalsky' ),
							'error'
						);
					}
					break;

				case Settings::MANUFACTURER_WEBSITE:
					// Data sent to InPost, never fetched by the shop: wp_http_validate_url() resolves the host, so a
					// valid website whose DNS the server cannot resolve was silently dropped on save.
					$url           = esc_url_raw( is_scalar( $value ) ? trim( (string) $value ) : '', array( 'http', 'https' ) );
					$clean[ $key ] = is_string( wp_parse_url( $url, PHP_URL_HOST ) ) ? rtrim( $url, '/' ) : '';
					break;

				case Settings::MANUFACTURER_EMAIL:
					$email         = sanitize_email( is_scalar( $value ) ? (string) $value : '' );
					$clean[ $key ] = is_email( $email ) ? $email : '';
					break;

				case Settings::ORGANIZATION_ID:
					$raw           = is_scalar( $value ) ? trim( (string) $value ) : '';
					$clean[ $key ] = ( Settings::DISABLED_SENTINEL === $raw )
						? Settings::DISABLED_SENTINEL
						: sanitize_text_field( $raw );
					break;

				case Settings::LANGUAGE:
					$raw           = is_scalar( $value ) ? sanitize_key( (string) $value ) : '';
					$supported     = $this->settings->supported_api_languages();
					$clean[ $key ] = in_array( $raw, $supported, true ) ? $raw : ( $supported[0] ?? 'pl' );
					break;

				case Settings::CUSTOMER_MODE:
					$clean[ $key ] = $this->sanitize_enum( $value, array( 'link_existing', 'create', 'guest' ), 'link_existing' );
					break;

				case Settings::TAX_MODE:
					$clean[ $key ] = $this->sanitize_enum( $value, array( 'none', 'shop_rates' ), 'none' );
					break;

				case Settings::PRICE_SOURCE:
					$clean[ $key ] = $this->sanitize_enum( $value, array( 'active', 'regular' ), 'active' );
					break;

				case Settings::PRICE_ROUNDING:
					$clean[ $key ] = $this->sanitize_enum( $value, OfferPriceResolver::ROUNDINGS, OfferPriceResolver::ROUNDING_NONE );
					break;

				case Settings::PRICE_PERCENT:
					$clean[ $key ] = $this->sanitize_percent( $value, (string) ( $current[ $key ] ?? $default ) );
					break;

				case Settings::DEFAULT_STOCK_UNIT:
					$clean[ $key ] = $this->sanitize_enum( $value, array( 'UNIT', 'PAIR', 'SET', 'OTHER' ), 'UNIT' );
					break;

				case Settings::DEFAULT_TAX_RATE_INFO:
					$label         = TaxRateInfo::normalize( sanitize_text_field( is_scalar( $value ) ? (string) $value : '' ) );
					$clean[ $key ] = '' !== $label ? $label : TaxRateInfo::DEFAULT_LABEL;
					break;

				case Settings::MANUFACTURER_COUNTRY_CODE:
					$raw           = is_scalar( $value ) ? strtoupper( sanitize_text_field( (string) $value ) ) : '';
					$clean[ $key ] = 1 === preg_match( '/^[A-Z]{2}$/', $raw ) ? $raw : '';
					break;

				case Settings::DISABLED_EMAIL_IDS:
					$ids = is_array( $value ) ? $value : array();
					$ids = array_values( array_unique( array_map( 'sanitize_key', array_map( 'strval', $ids ) ) ) );
					// EmailControl never suppresses these, so storing them would only mislead.
					$clean[ $key ] = array_values( array_diff( $ids, EmailControl::NEVER_SUPPRESS ) );
					break;

				case Settings::RETURN_POLICY:
				case Settings::COMPLAINT_POLICY:
				case Settings::GPSR_SAFETY_INFORMATION:
					$clean[ $key ] = sanitize_textarea_field( is_scalar( $value ) ? (string) $value : '' );
					break;

				case Settings::CRON_DAILY_HOUR:
					// A whole hour from the select. Anything else keeps the default instead of being clamped to
					// some other hour, which would silently move every daily job.
					$raw           = is_scalar( $value ) ? trim( (string) $value ) : '';
					$clean[ $key ] = ( 1 === preg_match( '/^\d{1,2}$/', $raw ) && (int) $raw <= 23 ) ? (int) $raw : (int) $default;
					break;

				default:
					if ( is_bool( $default ) ) {
						// An unchecked checkbox is absent from $_POST entirely.
						$clean[ $key ] = $has && in_array( strtolower( (string) $value ), array( '1', 'yes', 'true', 'on' ), true );
						break;
					}

					if ( is_int( $default ) ) {
						$clean[ $key ] = $this->sanitize_int( $key, $value, $default );
						break;
					}

					if ( is_array( $default ) ) {
						$clean[ $key ] = is_array( $value ) ? array_map( 'sanitize_text_field', array_map( 'strval', $value ) ) : $default;
						break;
					}

					$clean[ $key ] = sanitize_text_field( is_scalar( $value ) ? (string) $value : '' );
					break;
			}
		}

		return $clean;
	}

	/**
	 * A price change in percent, with a comma or a dot, within the allowed range.
	 *
	 * Out of range or not a number keeps the stored value and says so: a typo must not reprice every offer.
	 *
	 * @param mixed  $value  Submitted value.
	 * @param string $stored Stored value.
	 */
	private function sanitize_percent( mixed $value, string $stored ): string {
		$raw = is_scalar( $value ) ? str_replace( array( ',', ' ' ), array( '.', '' ), trim( (string) $value ) ) : '';

		if ( '' === $raw ) {
			return '0';
		}

		if ( 1 === preg_match( '/^[+-]?\d+(\.\d{1,2})?$/', $raw )
			&& (float) $raw >= OfferPriceResolver::MIN_PERCENT
			&& (float) $raw <= OfferPriceResolver::MAX_PERCENT ) {
			return OfferPriceResolver::format_percent( (float) $raw );
		}

		add_settings_error(
			Settings::OPTION,
			'inpost_vh_price_percent',
			sprintf(
				/* translators: 1: minimum percent, 2: maximum percent */
				__( 'Korekta ceny musi być liczbą od %1$s do %2$s (np. 5 albo -2,5). Zachowano poprzednią wartość.', 'inpost-vonhalsky' ),
				'-90',
				'500'
			),
			'error'
		);

		return '' !== $stored ? $stored : '0';
	}

	/**
	 * Encrypt a submitted secret, or keep the stored one when the field was left blank.
	 *
	 * @param string $submitted Submitted value.
	 * @param string $stored    Currently stored (already encrypted) value.
	 */
	private function sanitize_secret( string $submitted, string $stored ): string {
		$submitted = trim( $submitted );

		if ( '' === $submitted ) {
			return $stored;
		}

		// The rendered field never contains the real secret, but guard against a round-trip anyway.
		if ( Secrets::is_encrypted( $submitted ) ) {
			return $submitted;
		}

		$encrypted = Secrets::encrypt( $submitted );

		// If encryption is unavailable, refuse to store plaintext. Losing the value is recoverable;
		// silently persisting a credential in the clear is not. Health surfaces the cause.
		return '' === $encrypted ? $stored : $encrypted;
	}

	/**
	 * Sanitize a URL, falling back to the default on anything unusable.
	 *
	 * @param mixed  $value   Raw value.
	 * @param string $default_value Default.
	 */
	private function sanitize_url( mixed $value, string $default_value ): string {
		$raw = is_scalar( $value ) ? trim( (string) $value ) : '';

		if ( '' === $raw ) {
			return '';
		}

		$url = esc_url_raw( $raw );

		if ( '' === $url || ! wp_http_validate_url( $url ) ) {
			return $default_value;
		}

		return rtrim( $url, '/' );
	}

	/**
	 * Sanitize against a fixed set.
	 *
	 * @param mixed    $value   Raw value.
	 * @param string[] $allowed Allowed values.
	 * @param string   $default_value Default.
	 */
	private function sanitize_enum( mixed $value, array $allowed, string $default_value ): string {
		$raw = is_scalar( $value ) ? (string) $value : '';

		return in_array( $raw, $allowed, true ) ? $raw : $default_value;
	}

	/**
	 * Sanitize and clamp an integer.
	 *
	 * @param string $key     Setting key.
	 * @param mixed  $value   Raw value.
	 * @param int    $default_value Default.
	 */
	private function sanitize_int( string $key, mixed $value, int $default_value ): int {
		$int = is_numeric( $value ) ? (int) $value : $default_value;

		$bounds = Settings::bounds();
		if ( isset( $bounds[ $key ] ) ) {
			list( $min, $max ) = $bounds[ $key ];
			$int               = max( $min, min( $max, $int ) );
		}

		return $int;
	}
}
