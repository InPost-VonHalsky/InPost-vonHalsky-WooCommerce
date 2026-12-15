<?php
/**
 * Cross-process mutex.
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Support;

defined( 'ABSPATH' ) || exit;

/**
 * A mutex built on the atomicity of a unique-key INSERT.
 *
 * Why not the obvious alternatives:
 *
 *  - flock() is per-container/per-server. The PrestaShop port uses it, which is correct for a single
 *    PHP-FPM host and useless the moment the site runs on two web nodes or in Docker with more than
 *    one container — exactly the deployments this plugin targets.
 *  - MySQL GET_LOCK() is scoped to a connection whose lifetime a plugin cannot reason about under
 *    persistent connections or a proxy such as ProxySQL.
 *  - Transients can be served from a non-atomic object cache, so two callers can both see "free".
 *
 * add_option() is the primitive that works: wp_options.option_name is UNIQUE, and add_option() maps to
 * an INSERT that fails on a duplicate. Exactly one concurrent caller can win.
 *
 * Release is compare-and-delete against a per-acquisition token, so a caller that has already lost its
 * lock to expiry cannot delete the lock now held by someone else.
 */
final class Lock {

	private const PREFIX = 'inpost_vh_lock_';

	/**
	 * Tokens for locks held by this process, keyed by lock name.
	 *
	 * @var array<string, string>
	 */
	private array $held = array();

	/**
	 * Try to acquire a lock.
	 *
	 * @param string $name Lock name.
	 * @param int    $ttl  Seconds after which the lock is considered abandoned.
	 *
	 * @return bool True when acquired.
	 */
	public function acquire( string $name, int $ttl = 300 ): bool {
		$key   = self::PREFIX . $name;
		$token = wp_generate_uuid4();
		$value = array(
			'token'      => $token,
			'expires_at' => time() + max( 1, $ttl ),
			'pid'        => function_exists( 'getmypid' ) ? (int) getmypid() : 0,
		);

		// add_option() is an INSERT; it returns false when the row already exists. Not autoloaded,
		// because an autoloaded lock row would be served from the alloptions cache and could report a
		// stale value to a concurrent request.
		if ( add_option( $key, $value, '', false ) ) {
			$this->held[ $name ] = $token;

			return true;
		}

		// A row exists. Steal it only if it has genuinely expired, which is what makes a killed worker
		// self-healing rather than a permanent deadlock.
		$existing = $this->read_uncached( $key );

		if ( ! is_array( $existing ) || ! isset( $existing['expires_at'] ) ) {
			// Malformed row; treat as abandoned.
			$existing = array( 'expires_at' => 0 );
		}

		if ( (int) $existing['expires_at'] > time() ) {
			return false;
		}

		// Conditional takeover: only replace the row if it still holds the expired token we just read.
		// Two workers racing to steal the same expired lock cannot both succeed.
		if ( ! $this->replace_if_token( $key, (string) ( $existing['token'] ?? '' ), $value ) ) {
			return false;
		}

		$this->held[ $name ] = $token;

		return true;
	}

	/**
	 * Release a lock held by this process.
	 *
	 * @param string $name Lock name.
	 */
	public function release( string $name ): void {
		if ( ! isset( $this->held[ $name ] ) ) {
			return;
		}

		$key   = self::PREFIX . $name;
		$token = $this->held[ $name ];
		unset( $this->held[ $name ] );

		global $wpdb;

		// Compare-and-delete. A plain delete_option() would let a caller whose lock had already
		// expired remove the lock now legitimately held by another worker.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- conditional delete has no core API.
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value LIKE %s",
				$key,
				'%' . $wpdb->esc_like( $token ) . '%'
			)
		);

		wp_cache_delete( $key, 'options' );
	}

	/**
	 * Whether this process currently holds a lock.
	 *
	 * @param string $name Lock name.
	 */
	public function holds( string $name ): bool {
		return isset( $this->held[ $name ] );
	}

	/**
	 * Run a callback under a lock, or skip it when the lock is unavailable.
	 *
	 * @template T
	 * @param string        $name     Lock name.
	 * @param int           $ttl      Lock TTL in seconds.
	 * @param callable(): T $callback Work to perform.
	 *
	 * @return mixed The callback's value, or null when the lock could not be acquired.
	 */
	public function with( string $name, int $ttl, callable $callback ): mixed {
		if ( ! $this->acquire( $name, $ttl ) ) {
			return null;
		}

		try {
			return $callback();
		} finally {
			$this->release( $name );
		}
	}

	/**
	 * Remove expired lock rows. Called by housekeeping.
	 *
	 * @return int Rows removed.
	 */
	public function sweep_expired(): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- bulk cleanup.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE %s",
				$wpdb->esc_like( self::PREFIX ) . '%'
			),
			ARRAY_A
		);

		if ( ! is_array( $rows ) ) {
			return 0;
		}

		$removed = 0;
		foreach ( $rows as $row ) {
			$value   = maybe_unserialize( $row['option_value'] ?? '' );
			$expires = is_array( $value ) ? (int) ( $value['expires_at'] ?? 0 ) : 0;

			if ( $expires < time() ) {
				delete_option( (string) $row['option_name'] );
				++$removed;
			}
		}

		return $removed;
	}

	/**
	 * Read an option straight from the database, bypassing every cache layer.
	 *
	 * Necessary here for the same reason it is necessary in TokenStore: get_option() can be served
	 * from the autoload cache or a persistent object cache, and a stale "free" reading defeats the
	 * whole mutex.
	 *
	 * @param string $key Option name.
	 *
	 * @return mixed
	 */
	private function read_uncached( string $key ): mixed {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- deliberately uncached; see the docblock.
		$raw = $wpdb->get_var(
			$wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1", $key )
		);

		return null === $raw ? null : maybe_unserialize( $raw );
	}

	/**
	 * Replace a lock row only if it still carries the expected token.
	 *
	 * @param string               $key            Option name.
	 * @param string               $expected_token Token we expect to still be there.
	 * @param array<string, mixed> $value          New value.
	 */
	private function replace_if_token( string $key, string $expected_token, array $value ): bool {
		global $wpdb;

		$serialized = maybe_serialize( $value );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- conditional update has no core API.
		$updated = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value LIKE %s",
				$serialized,
				$key,
				'%' . $wpdb->esc_like( $expected_token ) . '%'
			)
		);

		wp_cache_delete( $key, 'options' );

		return is_numeric( $updated ) && (int) $updated > 0;
	}
}
