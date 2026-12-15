<?php
/**
 * Symmetric encryption for stored credentials.
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Config;

defined( 'ABSPATH' ) || exit;

/**
 * Encrypts the OAuth2 client secret and the stored tokens at rest.
 *
 * WordPress has no equivalent of Magento's EncryptorInterface, so this is hand-rolled. Design notes:
 *
 *  - AEAD only. XChaCha20-Poly1305 via libsodium when available, else AES-256-GCM via OpenSSL. Both
 *    authenticate the ciphertext, so tampering is detected rather than producing garbage plaintext.
 *
 *  - The key is derived from WordPress's own salts, so no new secret has to be managed. The
 *    consequence is real and must be designed for rather than discovered: rotating the salts (or
 *    restoring a database into a site with different salts) makes every stored secret undecryptable.
 *    Every ciphertext therefore carries an algorithm tag and a key fingerprint, so
 *    key_fingerprint_matches() can tell "salts changed, reconnect" apart from "corrupted data" and
 *    the status screen can say so in plain language.
 *
 *  - decrypt() returns null on any failure and never throws. Callers treat null as "not configured".
 *
 * The PrestaShop port stores the client secret in plaintext while its documentation claims
 * encryption. That is the specific defect this class exists to avoid.
 */
final class Secrets {

	private const ALGO_SODIUM    = 'sx1';   // XChaCha20-Poly1305-IETF.
	private const ALGO_OPENSSL   = 'ag1';  // AES-256-GCM.
	private const CIPHER_OPENSSL = 'aes-256-gcm';
	private const PREFIX         = 'inpvh1:';

	/**
	 * Whether libsodium is available.
	 */
	public static function has_sodium(): bool {
		return function_exists( 'sodium_crypto_aead_xchacha20poly1305_ietf_encrypt' )
			&& defined( 'SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES' );
	}

	/**
	 * Which key source is in use, for diagnostics.
	 *
	 * @return string 'constant' when a dedicated constant is defined, otherwise 'salt'.
	 */
	public static function key_source(): string {
		return ( defined( 'INPOST_VH_ENCRYPTION_KEY' ) && '' !== (string) constant( 'INPOST_VH_ENCRYPTION_KEY' ) )
			? 'constant'
			: 'salt';
	}

	/**
	 * Short, non-reversible fingerprint of the current key.
	 *
	 * Stored alongside each ciphertext so a salt rotation is diagnosable.
	 */
	public static function key_fingerprint(): string {
		return substr( hash( 'sha256', 'inpost-vh-fp|' . self::key() ), 0, 12 );
	}

	/**
	 * Encrypt a value.
	 *
	 * @param string $plaintext Value to protect. An empty string round-trips to an empty string.
	 *
	 * @return string Opaque, storable token. Empty string on failure.
	 */
	public static function encrypt( string $plaintext ): string {
		if ( '' === $plaintext ) {
			return '';
		}

		$key         = self::key();
		$fingerprint = self::key_fingerprint();

		if ( self::has_sodium() ) {
			try {
				$nonce      = random_bytes( SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES );
				$ciphertext = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt(
					$plaintext,
					$fingerprint,
					$nonce,
					self::derive( $key, SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES )
				);

				return self::pack( self::ALGO_SODIUM, $fingerprint, $nonce, $ciphertext, '' );
			} catch ( \Throwable $e ) {
				// Fall through to OpenSSL.
				unset( $e );
			}
		}

		if ( ! function_exists( 'openssl_encrypt' ) ) {
			return '';
		}

		$iv_length = (int) openssl_cipher_iv_length( self::CIPHER_OPENSSL );
		try {
			$iv = random_bytes( max( 1, $iv_length ) );
		} catch ( \Throwable $e ) {
			return '';
		}

		$tag        = '';
		$ciphertext = openssl_encrypt(
			$plaintext,
			self::CIPHER_OPENSSL,
			self::derive( $key, 32 ),
			OPENSSL_RAW_DATA,
			$iv,
			$tag,
			$fingerprint
		);

		if ( false === $ciphertext ) {
			return '';
		}

		return self::pack( self::ALGO_OPENSSL, $fingerprint, $iv, $ciphertext, $tag );
	}

	/**
	 * Decrypt a value produced by encrypt().
	 *
	 * @param string $token Stored token.
	 *
	 * @return string|null Plaintext, or null when the token is absent, malformed, tampered with, or
	 *                     was encrypted under a different key.
	 */
	public static function decrypt( string $token ): ?string {
		if ( '' === $token ) {
			return '';
		}

		$parts = self::unpack( $token );
		if ( null === $parts ) {
			return null;
		}

		list( $algo, $fingerprint, $nonce, $ciphertext, $tag ) = $parts;

		$key = self::key();

		try {
			if ( self::ALGO_SODIUM === $algo ) {
				if ( ! self::has_sodium() ) {
					// Encrypted on a host with libsodium, now running without it. Recoverable only by
					// restoring the extension, so say nothing misleading: return null.
					return null;
				}
				$plaintext = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(
					$ciphertext,
					$fingerprint,
					$nonce,
					self::derive( $key, SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES )
				);

				return false === $plaintext ? null : $plaintext;
			}

			if ( self::ALGO_OPENSSL === $algo ) {
				if ( ! function_exists( 'openssl_decrypt' ) ) {
					return null;
				}
				$plaintext = openssl_decrypt(
					$ciphertext,
					self::CIPHER_OPENSSL,
					self::derive( $key, 32 ),
					OPENSSL_RAW_DATA,
					$nonce,
					$tag,
					$fingerprint
				);

				return false === $plaintext ? null : $plaintext;
			}
		} catch ( \Throwable $e ) {
			return null;
		}

		return null;
	}

	/**
	 * Whether a stored token was encrypted with the key currently in force.
	 *
	 * A false result means the salts changed; the value is unrecoverable and the merchant must
	 * reconnect. Distinguishing this from corruption is the whole point of storing the fingerprint.
	 *
	 * @param string $token Stored token.
	 */
	public static function key_fingerprint_matches( string $token ): bool {
		$parts = self::unpack( $token );

		return null !== $parts && self::key_fingerprint() === $parts[1];
	}

	/**
	 * Whether a string looks like one of our tokens rather than plaintext.
	 *
	 * @param string $value Candidate.
	 */
	public static function is_encrypted( string $value ): bool {
		return str_starts_with( $value, self::PREFIX );
	}

	/**
	 * Serialise the parts into a storable string.
	 *
	 * @param string $algo        Algorithm tag.
	 * @param string $fingerprint Key fingerprint.
	 * @param string $nonce       Nonce/IV.
	 * @param string $ciphertext  Ciphertext.
	 * @param string $tag         GCM tag (empty for AEAD-combined modes).
	 */
	private static function pack( string $algo, string $fingerprint, string $nonce, string $ciphertext, string $tag ): string {
		return self::PREFIX . implode(
			':',
			array(
				$algo,
				$fingerprint,
				self::b64( $nonce ),
				self::b64( $ciphertext ),
				self::b64( $tag ),
			)
		);
	}

	/**
	 * Parse a stored token.
	 *
	 * @param string $token Token.
	 *
	 * @return array{0:string,1:string,2:string,3:string,4:string}|null
	 */
	private static function unpack( string $token ): ?array {
		if ( ! str_starts_with( $token, self::PREFIX ) ) {
			return null;
		}

		$parts = explode( ':', substr( $token, strlen( self::PREFIX ) ) );
		if ( 5 !== count( $parts ) ) {
			return null;
		}

		$nonce      = self::unb64( $parts[2] );
		$ciphertext = self::unb64( $parts[3] );
		$tag        = self::unb64( $parts[4] );

		if ( null === $nonce || null === $ciphertext || null === $tag ) {
			return null;
		}

		return array( $parts[0], $parts[1], $nonce, $ciphertext, $tag );
	}

	/**
	 * The raw key material.
	 *
	 * Prefers an explicit constant so a site can pin a key that survives salt rotation; otherwise
	 * derives from AUTH_KEY plus a namespaced salt.
	 */
	private static function key(): string {
		if ( 'constant' === self::key_source() ) {
			return (string) constant( 'INPOST_VH_ENCRYPTION_KEY' );
		}

		$material = '';
		foreach ( array( 'AUTH_KEY', 'SECURE_AUTH_KEY', 'AUTH_SALT' ) as $constant ) {
			if ( defined( $constant ) ) {
				$material .= (string) constant( $constant );
			}
		}

		if ( '' === $material && function_exists( 'wp_salt' ) ) {
			$material = wp_salt( 'auth' );
		}

		// Last resort. Weak, but a hard failure here would lock the merchant out of the settings
		// screen entirely; Health reports the degraded key source.
		return '' === $material ? 'inpost-vh-insecure-fallback' : $material;
	}

	/**
	 * Derive a fixed-length key.
	 *
	 * @param string $material Key material.
	 * @param int    $length   Bytes required.
	 */
	private static function derive( string $material, int $length ): string {
		return substr( hash_hkdf( 'sha256', $material, $length, 'inpost-vh-secrets' ), 0, $length );
	}

	/**
	 * URL-safe base64 without padding.
	 *
	 * @param string $raw Raw bytes.
	 */
	private static function b64( string $raw ): string {
		return rtrim( strtr( base64_encode( $raw ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- encoding encrypted ciphertext for storage, not obfuscating code.
	}

	/**
	 * Reverse of b64().
	 *
	 * @param string $encoded Encoded value.
	 */
	private static function unb64( string $encoded ): ?string {
		if ( '' === $encoded ) {
			return '';
		}

		$decoded = base64_decode( strtr( $encoded, '-_', '+/' ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- decoding stored ciphertext, not obfuscating code.

		return false === $decoded ? null : $decoded;
	}
}
