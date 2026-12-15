<?php
/**
 * Non-cryptographic hashing for keys and identifiers.
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Short, stable hashes for cache keys, DOM ids and change-detection fingerprints.
 *
 * These uses are not security decisions: nothing here authenticates, signs or stores a credential. They need a
 * function that is fast, stable across requests, and short enough for a transient key or an HTML id.
 *
 * md5() satisfied that and was what this code used, but it is the wrong tool to reach for by habit — a reader
 * (and any static analyser, which flagged all four call sites as CRITICAL) cannot tell a cache key from a
 * password hash without reading the surrounding code. xxh3 is purpose-built for keying, roughly an order of
 * magnitude faster, and carries no implication that a security property was intended.
 *
 * Not to be used for anything an attacker could benefit from forging. Secrets and tokens go through
 * Config\Secrets, which uses libsodium AEAD.
 */
final class Hash {

	/**
	 * A short stable key for a value.
	 *
	 * @param string $value  Value to hash.
	 * @param int    $length Hex characters to keep; 0 for the full digest.
	 */
	public static function key( string $value, int $length = 0 ): string {
		// xxh3 needs PHP 8.1, which this plugin already requires. The fallback exists only for a PHP build
		// compiled without the hash extension's xxHash support.
		$algo = in_array( 'xxh3', hash_algos(), true ) ? 'xxh3' : 'sha256';

		$digest = hash( $algo, $value );

		return $length > 0 ? substr( $digest, 0, $length ) : $digest;
	}

	/**
	 * A key safe to use as an HTML id or attribute name.
	 *
	 * @param string $prefix Readable prefix, kept so the id is still recognisable while debugging.
	 * @param string $value  Value to hash.
	 */
	public static function dom_id( string $prefix, string $value ): string {
		return $prefix . self::key( $value, 16 );
	}
}
