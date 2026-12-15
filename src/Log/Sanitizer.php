<?php
/**
 * Log redaction.
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Log;

defined( 'ABSPATH' ) || exit;

/**
 * Strips secrets and personal data out of anything on its way to a log.
 *
 * WooCommerce logs are readable and downloadable from the admin by anyone with shop-manager rights,
 * so this is a real disclosure boundary, not hygiene theatre. Two specific defects in the source
 * modules motivate the strictness:
 *
 *  - Magento logs the full raw OAuth error response body AND the client_id on both the token-exchange
 *    and refresh failure paths.
 *  - Neither module masks buyer email or phone, which end up in order-sync logs.
 *
 * Pure static, no WordPress dependencies, fully unit-tested.
 */
final class Sanitizer {

	/**
	 * Maximum logged body length. Magento's figure, kept.
	 */
	public const TRUNCATE = 5000;

	/**
	 * Context keys whose values are replaced outright.
	 */
	private const SECRET_KEYS = array(
		'access_token',
		'refresh_token',
		'code',
		'code_verifier',
		'code_challenge',
		'client_secret',
		'client_id',
		'authorization',
		'password',
		'secret',
		'api_key',
		'apikey',
		'token',
		'bearer',
		'set-cookie',
		'cookie',
	);

	/**
	 * Context keys masked as personal data rather than removed, so shape stays debuggable.
	 */
	private const PII_KEYS = array(
		'buyer_email',
		'email',
		'receiver_email',
		'phone',
		'receiver_phone',
		'buyer_name',
		'first_name',
		'last_name',
	);

	/**
	 * Recursively redact a log context array.
	 *
	 * @param array<string, mixed> $context Raw context.
	 *
	 * @return array<string, mixed>
	 */
	public static function mask_context( array $context ): array {
		$masked = array();

		foreach ( $context as $key => $value ) {
			$lower = is_string( $key ) ? strtolower( $key ) : (string) $key;

			if ( in_array( $lower, self::SECRET_KEYS, true ) ) {
				$masked[ $key ] = is_string( $value ) ? self::mask_token( $value ) : '[redacted]';
				continue;
			}

			if ( in_array( $lower, self::PII_KEYS, true ) ) {
				$masked[ $key ] = is_string( $value ) ? self::mask_pii( $value ) : '[redacted]';
				continue;
			}

			if ( is_array( $value ) ) {
				$masked[ $key ] = self::mask_context( $value );
				continue;
			}

			if ( 'url' === $lower || 'uri' === $lower || 'endpoint' === $lower ) {
				$masked[ $key ] = is_string( $value ) ? self::redact_url( $value ) : $value;
				continue;
			}

			if ( is_object( $value ) ) {
				$masked[ $key ] = '[' . get_class( $value ) . ']';
				continue;
			}

			$masked[ $key ] = $value;
		}

		return $masked;
	}

	/**
	 * Minimum length before any prefix is revealed.
	 *
	 * A prefix is only safe when it is a small fraction of the value. Revealing 8 characters of an
	 * 8-character secret discloses all of it — which a unit test caught, and which is why this threshold
	 * exists rather than an unconditional substr().
	 */
	private const PREVIEW_MIN_LENGTH = 20;

	/**
	 * Length of the revealed prefix for values long enough to have one.
	 *
	 * Eight characters, deliberately tighter than Magento's twenty: enough to correlate two log lines as
	 * referring to the same token, not enough to be useful if the log leaks.
	 */
	private const PREVIEW_LENGTH = 8;

	/**
	 * Reduce a secret to a non-reversible preview.
	 *
	 * @param string|null $token Token or secret.
	 */
	public static function mask_token( ?string $token ): string {
		if ( null === $token || '' === $token ) {
			return '(none)';
		}

		$length = strlen( $token );

		// Short values reveal nothing at all: the length alone is enough to tell "set" from "unset" and
		// to spot an obviously truncated credential.
		if ( $length < self::PREVIEW_MIN_LENGTH ) {
			return '***(' . $length . ')';
		}

		return substr( $token, 0, self::PREVIEW_LENGTH ) . '…(' . $length . ')';
	}

	/**
	 * Mask an email address or phone number, keeping enough shape to debug.
	 *
	 * @param string $value Raw value.
	 */
	public static function mask_pii( string $value ): string {
		if ( '' === $value ) {
			return '';
		}

		if ( str_contains( $value, '@' ) ) {
			list( $local, $domain ) = explode( '@', $value, 2 );
			$keep                   = substr( $local, 0, 1 );

			return $keep . str_repeat( '*', max( 1, strlen( $local ) - 1 ) ) . '@' . $domain;
		}

		if ( strlen( $value ) <= 4 ) {
			return str_repeat( '*', strlen( $value ) );
		}

		return str_repeat( '*', strlen( $value ) - 4 ) . substr( $value, -4 );
	}

	/**
	 * Reduce an offer payload to the handful of fields worth logging.
	 *
	 * Ported from Magento's sanitizeOfferDataForLogging(), and for two reasons rather than one. The obvious
	 * one is size: a full payload with a long description and twelve image URLs makes log lines unreadable.
	 * The less obvious one is that a description is merchant-authored text that can contain anything, so
	 * copying it into a log is a data-handling decision nobody made deliberately.
	 *
	 * @param array<string, mixed> $payload Offer payload.
	 *
	 * @return array<string, mixed>
	 */
	public static function summarise_offer( array $payload ): array {
		$product = is_array( $payload['product'] ?? null ) ? $payload['product'] : array();

		$summary = array();

		foreach ( array( 'name', 'brand', 'sku', 'ean', 'categoryId' ) as $key ) {
			if ( isset( $product[ $key ] ) && is_scalar( $product[ $key ] ) ) {
				$summary[ $key ] = (string) $product[ $key ];
			}
		}

		// Shapes and counts, not contents.
		$summary['attributes'] = isset( $product['attributes'] ) && is_array( $product['attributes'] )
			? count( $product['attributes'] )
			: 0;

		$summary['images'] = isset( $payload['images'] ) && is_array( $payload['images'] )
			? count( $payload['images'] )
			: 0;

		if ( isset( $payload['price']['grossPrice']['amount'] ) ) {
			$summary['price'] = (string) $payload['price']['grossPrice']['amount'];
		}

		if ( isset( $payload['stock']['quantity'] ) ) {
			$summary['stock'] = (int) $payload['stock']['quantity'];
		}

		$summary['has_gpsr'] = isset( $payload['gpsr'] );

		return $summary;
	}

	/**
	 * Build safe metadata for an API response without retaining or logging its body.
	 *
	 * Only explicitly named machine error-code fields are copied; response messages and arbitrary
	 * fields may contain buyer data and are deliberately excluded.
	 *
	 * @param string|null $body Response body.
	 *
	 * @return array{response_bytes:int,response_shape:string,error_code?:string}
	 */
	public static function response_metadata( ?string $body ): array {
		$body = $body ?? '';
		$meta = array(
			'response_bytes' => strlen( $body ),
			'response_shape' => 'empty',
		);

		if ( '' === $body ) {
			return $meta;
		}

		$decoded = json_decode( $body, true );
		if ( JSON_ERROR_NONE !== json_last_error() ) {
			$meta['response_shape'] = 'non_json';

			return $meta;
		}

		if ( is_array( $decoded ) ) {
			$meta['response_shape'] = array_is_list( $decoded ) ? 'json_array' : 'json_object';

			foreach ( array( 'error_code', 'errorCode' ) as $key ) {
				if ( isset( $decoded[ $key ] ) && is_scalar( $decoded[ $key ] ) ) {
					$code = (string) $decoded[ $key ];
					if ( '' !== $code && strlen( $code ) <= 100 && 1 === preg_match( '/^[A-Za-z0-9_.:-]+$/', $code ) ) {
						$meta['error_code'] = $code;
					}
					break;
				}
			}

			return $meta;
		}

		$meta['response_shape'] = 'json_scalar';

		return $meta;
	}

	/**
	 * Truncate a body for logging.
	 *
	 * @param string|null $body Body.
	 * @param int         $max  Maximum length.
	 */
	public static function truncate( ?string $body, int $max = self::TRUNCATE ): string {
		if ( null === $body || '' === $body ) {
			return '';
		}

		if ( strlen( $body ) <= $max ) {
			return $body;
		}

		return substr( $body, 0, $max ) . '... [TRUNCATED ' . strlen( $body ) . ' bytes]';
	}

	/**
	 * Remove credential-bearing query args from a URL.
	 *
	 * @param string $url URL.
	 */
	public static function redact_url( string $url ): string {
		if ( '' === $url ) {
			return '';
		}

		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || ! isset( $parts['query'] ) || '' === $parts['query'] ) {
			return $url;
		}

		$args = array();
		wp_parse_str( $parts['query'], $args );

		foreach ( array_keys( $args ) as $key ) {
			if ( in_array( strtolower( (string) $key ), self::SECRET_KEYS, true ) || 'state' === strtolower( (string) $key ) ) {
				$args[ $key ] = '[redacted]';
			}
		}

		$rebuilt = ( $parts['scheme'] ?? 'https' ) . '://' . ( $parts['host'] ?? '' );
		if ( isset( $parts['port'] ) ) {
			$rebuilt .= ':' . $parts['port'];
		}
		$rebuilt .= $parts['path'] ?? '';

		return $rebuilt . '?' . http_build_query( $args );
	}

	/**
	 * Drop credential headers.
	 *
	 * @param array<string, mixed> $headers Headers.
	 *
	 * @return array<string, mixed>
	 */
	public static function headers( array $headers ): array {
		$clean = array();

		foreach ( $headers as $name => $value ) {
			if ( in_array( strtolower( (string) $name ), self::SECRET_KEYS, true ) ) {
				continue;
			}
			$clean[ $name ] = $value;
		}

		return $clean;
	}

	/**
	 * Reduce an offer payload to the fields that identify it.
	 *
	 * Port of Magento's sanitizeOfferDataForLogging(): a full offer payload is several kilobytes of
	 * description and attributes, and logging it verbatim on every send is how log directories fill up.
	 *
	 * @param array<string, mixed> $offer Offer payload.
	 *
	 * @return array<string, mixed>
	 */
	public static function offer_payload( array $offer ): array {
		$product = is_array( $offer['product'] ?? null ) ? $offer['product'] : array();

		return array_filter(
			array(
				'name'        => $product['name'] ?? null,
				'brand'       => $product['brand'] ?? null,
				'sku'         => $product['sku'] ?? null,
				'ean'         => $product['ean'] ?? null,
				'categoryId'  => $product['categoryId'] ?? null,
				'externalId'  => $offer['externalId'] ?? null,
				'attr_count'  => isset( $product['attributes'] ) && is_array( $product['attributes'] )
					? count( $product['attributes'] )
					: null,
				'image_count' => isset( $offer['images'] ) && is_array( $offer['images'] )
					? count( $offer['images'] )
					: null,
			),
			static fn( $v ) => null !== $v
		);
	}
}
