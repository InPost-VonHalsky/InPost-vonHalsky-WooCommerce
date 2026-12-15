<?php
/**
 * Token persistence.
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Auth;

use Inpost\VonHalsky\Config\Secrets;

defined( 'ABSPATH' ) || exit;

/**
 * Stores the OAuth2 tokens, encrypted, with cache-bypassing reads where correctness demands it.
 *
 * The hazard this class exists to handle
 * -------------------------------------
 * InPost rotates refresh tokens: using one invalidates it and returns a replacement. That makes the
 * refresh token a single-use credential, and reading a stale copy is not a performance problem, it is
 * a correctness problem — a worker that refreshes with an already-consumed token gets invalid_grant,
 * and the naive reaction (wipe the tokens) disconnects a shop whose credentials were perfectly fine.
 *
 * In WordPress a stale read is the default, not an edge case:
 *
 *  - Non-autoloaded options are cached in the `options` cache group for the request.
 *  - Autoloaded options are loaded once per request as `alloptions` and served from that array.
 *  - With a persistent object cache (Redis/Memcached) both survive ACROSS requests and across PHP-FPM
 *    workers, so worker B can hold a token that worker A rotated seconds ago.
 *
 * So every read on the refresh path goes to the database directly:
 * refresh_token_uncached() / access_token_uncached(). The plain accessors exist for display and for
 * the fast path where a stale-but-valid access token is harmless.
 *
 * Magento does the same thing (getRefreshTokenFromDb() bypasses its config cache) and the PrestaShop
 * port independently arrived at it too; its own notes call the combination of that plus a lock the
 * single best idea in the port.
 */
final class TokenStore {

	public const OPTION_ACCESS_TOKEN  = 'inpost_vh_access_token';
	public const OPTION_EXPIRES_AT    = 'inpost_vh_access_token_expires_at';
	public const OPTION_REFRESH_TOKEN = 'inpost_vh_refresh_token';
	public const OPTION_REAUTH        = 'inpost_vh_reauth_required';
	public const OPTION_CONNECTED_AT  = 'inpost_vh_connected_at';
	public const OPTION_SCOPE         = 'inpost_vh_token_scope';

	/**
	 * Persist a token set.
	 *
	 * @param TokenSet $tokens Tokens to store.
	 */
	public function save( TokenSet $tokens ): void {
		$this->write( self::OPTION_ACCESS_TOKEN, Secrets::encrypt( $tokens->access_token ) );
		$this->write( self::OPTION_EXPIRES_AT, (string) $tokens->expires_at );
		$this->write( self::OPTION_SCOPE, $tokens->scope );

		// An empty refresh_token on a refresh response means "keep the current one". Overwriting it
		// with '' would make the next refresh impossible.
		if ( $tokens->has_refresh_token() ) {
			$this->write( self::OPTION_REFRESH_TOKEN, Secrets::encrypt( $tokens->refresh_token ) );
		}

		// Any successful token write clears a previous re-auth demand.
		delete_option( self::OPTION_REAUTH );

		if ( '' === (string) get_option( self::OPTION_CONNECTED_AT, '' ) ) {
			$this->write( self::OPTION_CONNECTED_AT, gmdate( 'Y-m-d H:i:s' ) );
		}
	}

	/**
	 * The stored access token as a TokenSet, or null when absent/undecryptable.
	 *
	 * Cached read: acceptable because a stale access token is either still valid (fine) or reads as
	 * expired (triggering a refresh that takes the uncached path).
	 */
	public function get(): ?TokenSet {
		return $this->build( (string) get_option( self::OPTION_ACCESS_TOKEN, '' ), (int) get_option( self::OPTION_EXPIRES_AT, 0 ) );
	}

	/**
	 * The stored access token, read straight from the database.
	 *
	 * Used after acquiring the refresh lock: another worker may have refreshed while we waited, in
	 * which case there is nothing to do.
	 */
	public function get_uncached(): ?TokenSet {
		return $this->build(
			(string) ( $this->read_uncached( self::OPTION_ACCESS_TOKEN ) ?? '' ),
			(int) ( $this->read_uncached( self::OPTION_EXPIRES_AT ) ?? 0 )
		);
	}

	/**
	 * The refresh token, from cache. Display use only.
	 */
	public function refresh_token(): string {
		return $this->decrypt( (string) get_option( self::OPTION_REFRESH_TOKEN, '' ) );
	}

	/**
	 * The refresh token, read straight from the database.
	 *
	 * THE critical read in this plugin. Never replace this with get_option().
	 */
	public function refresh_token_uncached(): string {
		return $this->decrypt( (string) ( $this->read_uncached( self::OPTION_REFRESH_TOKEN ) ?? '' ) );
	}

	/**
	 * Whether a refresh token is present at all.
	 */
	public function has_refresh_token(): bool {
		return '' !== $this->refresh_token_uncached();
	}

	/**
	 * Whether the tokens exist but cannot be decrypted with the current key.
	 *
	 * True means the salts were rotated (or the database was moved). The distinction matters because
	 * the fix is "reconnect", not "debug the API".
	 */
	public function is_undecryptable(): bool {
		foreach ( array( self::OPTION_ACCESS_TOKEN, self::OPTION_REFRESH_TOKEN ) as $option ) {
			$stored = (string) get_option( $option, '' );
			if ( '' === $stored ) {
				continue;
			}
			if ( Secrets::is_encrypted( $stored ) && null === Secrets::decrypt( $stored ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Mark the integration as needing a human to reconnect.
	 *
	 * @param string $reason Short machine-readable reason.
	 */
	public function mark_reauth_required( string $reason ): void {
		$this->write(
			self::OPTION_REAUTH,
			(string) wp_json_encode(
				array(
					'reason' => $reason,
					'at'     => gmdate( 'Y-m-d H:i:s' ),
				)
			)
		);
	}

	/**
	 * Whether a re-authorisation is outstanding.
	 */
	public function reauth_required(): bool {
		return '' !== (string) get_option( self::OPTION_REAUTH, '' );
	}

	/**
	 * Details of the outstanding re-auth demand.
	 *
	 * @return array<string, mixed>
	 */
	public function reauth_details(): array {
		$raw = (string) get_option( self::OPTION_REAUTH, '' );
		if ( '' === $raw ) {
			return array();
		}

		$decoded = json_decode( $raw, true );

		return is_array( $decoded ) ? $decoded : array();
	}

	/**
	 * When the integration was first connected.
	 */
	public function connected_at(): string {
		return (string) get_option( self::OPTION_CONNECTED_AT, '' );
	}

	/**
	 * Discard every token.
	 *
	 * @param string $reason Logged reason, and recorded when it demands re-authorisation.
	 */
	public function clear( string $reason = 'manual' ): void {
		delete_option( self::OPTION_ACCESS_TOKEN );
		delete_option( self::OPTION_EXPIRES_AT );
		delete_option( self::OPTION_REFRESH_TOKEN );
		delete_option( self::OPTION_SCOPE );
		delete_option( self::OPTION_CONNECTED_AT );

		if ( 'manual' === $reason ) {
			delete_option( self::OPTION_REAUTH );
		} else {
			$this->mark_reauth_required( $reason );
		}
	}

	/**
	 * Discard only the access token, keeping the refresh token.
	 *
	 * Used when the API returns 401 with a refresh token still believed good: the next call refreshes
	 * rather than failing outright.
	 */
	public function clear_access_token(): void {
		delete_option( self::OPTION_ACCESS_TOKEN );
		delete_option( self::OPTION_EXPIRES_AT );
	}

	/**
	 * Build a TokenSet from stored values.
	 *
	 * @param string $stored     Encrypted access token.
	 * @param int    $expires_at Expiry timestamp.
	 */
	private function build( string $stored, int $expires_at ): ?TokenSet {
		if ( '' === $stored || $expires_at <= 0 ) {
			return null;
		}

		$access = $this->decrypt( $stored );
		if ( '' === $access ) {
			return null;
		}

		return new TokenSet(
			$access,
			$expires_at,
			'',
			(string) get_option( self::OPTION_SCOPE, '' )
		);
	}

	/**
	 * Decrypt a stored value, tolerating values written before encryption existed.
	 *
	 * @param string $stored Stored value.
	 */
	private function decrypt( string $stored ): string {
		if ( '' === $stored ) {
			return '';
		}

		if ( ! Secrets::is_encrypted( $stored ) ) {
			return $stored;
		}

		return (string) ( Secrets::decrypt( $stored ) ?? '' );
	}

	/**
	 * Write a non-autoloaded option and drop its cache entry.
	 *
	 * Non-autoloaded deliberately: an autoloaded token would be served from the per-request
	 * `alloptions` array, which is the staleness this class is built to avoid.
	 *
	 * @param string $option Option name.
	 * @param string $value  Value.
	 */
	private function write( string $option, string $value ): void {
		update_option( $option, $value, false );

		// Force the next cached read to see the new value even within this request.
		wp_cache_delete( $option, 'options' );
	}

	/**
	 * Read an option directly from the database.
	 *
	 * @param string $option Option name.
	 *
	 * @return string|null Null when the row does not exist.
	 */
	private function read_uncached( string $option ): ?string {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- deliberately uncached; see the class docblock. This is the point of the method.
		$raw = $wpdb->get_var(
			$wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1", $option )
		);

		return null === $raw ? null : (string) $raw;
	}
}
