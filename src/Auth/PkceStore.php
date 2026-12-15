<?php
/**
 * PKCE state persistence.
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Auth;

use Inpost\VonHalsky\Config\Secrets;
use Inpost\VonHalsky\Db\Query;
use Inpost\VonHalsky\Db\Schema;

defined( 'ABSPATH' ) || exit;

/**
 * Stores the PKCE code verifier and the CSRF state for an in-flight authorisation.
 *
 * A table, not a transient and not the session:
 *
 *  - The OAuth callback is an unauthenticated REST route (it must be — the redirect arrives from
 *    InPost's IdP, possibly in a popup with no admin session), so there is no session to use.
 *  - A transient can be evicted by an object cache under memory pressure, which would turn a
 *    successful authorisation into an unexplainable "invalid state" error.
 *  - The row is also the CSRF control: `state` is UNIQUE and take() deletes on read, so a replayed
 *    callback cannot be redeemed twice.
 *
 * The verifier is encrypted at rest: it is a bearer credential for ten minutes, and wp_options is
 * readable by anything with database access.
 */
final class PkceStore {

	/**
	 * How long an authorisation may stay in flight.
	 *
	 * Ten minutes matches both source modules. Long enough for a human to log in and consent, short
	 * enough that abandoned attempts do not accumulate.
	 */
	public const TTL = 600;

	/**
	 * Record a pending authorisation.
	 *
	 * @param string $state         Opaque CSRF/correlation value.
	 * @param string $code_verifier PKCE verifier.
	 * @param string $return_url    Admin URL to return to when the popup is unavailable.
	 * @param int    $user_id       User who initiated the flow.
	 *
	 * @return bool True when stored.
	 */
	public function put( string $state, string $code_verifier, string $return_url, int $user_id ): bool {
		global $wpdb;

		if ( '' === $state || '' === $code_verifier ) {
			return false;
		}

		// Opportunistic sweep, as in the PrestaShop port: cheap, and it means abandoned attempts never
		// need a dedicated cron.
		$this->sweep();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table.
		$inserted = $wpdb->insert(
			Schema::table( Schema::OAUTH_STATE ),
			array(
				'state'         => $state,
				'code_verifier' => Secrets::encrypt( $code_verifier ),
				'return_url'    => $return_url,
				'user_id'       => $user_id,
				'expires_at'    => Query::now_offset( self::TTL ),
				'created_at'    => Query::now(),
			),
			array( '%s', '%s', '%s', '%d', '%s', '%s' )
		);

		return false !== $inserted && $inserted > 0;
	}

	/**
	 * Consume a pending authorisation.
	 *
	 * Single-use: the row is deleted whether or not it had expired, so a replay cannot succeed even if
	 * it arrives within the TTL.
	 *
	 * @param string $state State from the callback.
	 *
	 * @return array{code_verifier:string, return_url:string, user_id:int}|null
	 *         Null when unknown, expired, replayed, or undecryptable.
	 */
	public function take( string $state ): ?array {
		global $wpdb;

		if ( '' === $state ) {
			return null;
		}

		$table = Schema::table( Schema::OAUTH_STATE );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to invalidate.
		$row = $wpdb->get_row(
			$wpdb->prepare( 'SELECT * FROM %i WHERE state = %s LIMIT 1', $table, $state ),
			ARRAY_A
		);

		if ( ! is_array( $row ) ) {
			return null;
		}

		// Delete first: whatever happens next, this state is spent.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table.
		$wpdb->delete( $table, array( 'entity_id' => (int) $row['entity_id'] ), array( '%d' ) );

		$expires_at = isset( $row['expires_at'] ) ? (string) $row['expires_at'] : '';
		if ( '' === $expires_at || $expires_at < Query::now() ) {
			return null;
		}

		$verifier = Secrets::decrypt( (string) ( $row['code_verifier'] ?? '' ) );
		if ( null === $verifier || '' === $verifier ) {
			return null;
		}

		return array(
			'code_verifier' => $verifier,
			'return_url'    => (string) ( $row['return_url'] ?? '' ),
			'user_id'       => (int) ( $row['user_id'] ?? 0 ),
		);
	}

	/**
	 * Delete expired rows.
	 *
	 * @return int Rows removed.
	 */
	public function sweep(): int {
		global $wpdb;

		$table = Schema::table( Schema::OAUTH_STATE );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to invalidate.
		$removed = $wpdb->query(
			$wpdb->prepare( 'DELETE FROM %i WHERE expires_at IS NULL OR expires_at < %s', $table, Query::now() )
		);

		return is_numeric( $removed ) ? (int) $removed : 0;
	}

	/**
	 * How many authorisations are currently in flight. Diagnostics only.
	 */
	public function pending_count(): int {
		global $wpdb;

		$table = Schema::table( Schema::OAUTH_STATE );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to invalidate.
		return (int) $wpdb->get_var(
			$wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE expires_at >= %s', $table, Query::now() )
		);
	}
}
