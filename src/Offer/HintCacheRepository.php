<?php
/**
 * Cache of InPost hint answers (GOKINT-1144).
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Offer;

use Inpost\VonHalsky\Db\Query;
use Inpost\VonHalsky\Db\Schema;

defined( 'ABSPATH' ) || exit;

/**
 * Remembers what the hint endpoint answered for an EAN or a name, misses included.
 *
 * A miss is worth caching as much as a hit: bulk listing asks for every product of a batch, and most products
 * of a shop are not in InPost's catalogue, so without a negative cache every listing of the same products
 * would ask again.
 */
final class HintCacheRepository {

	public const TYPE_EAN  = 'ean';
	public const TYPE_NAME = 'name';

	/**
	 * A cached answer that has not expired.
	 *
	 * @param string $type     ean|name.
	 * @param string $query    Query value.
	 * @param string $language Language.
	 *
	 * @return array{hit:bool, hints:array<int, array<string, mixed>>}|null Null when nothing valid is cached.
	 */
	public function get( string $type, string $query, string $language ): ?array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- this table is the cache.
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT payload, is_hit FROM %i WHERE cache_key = %s AND expires_at > %s',
				Schema::table( Schema::PRODUCT_HINT_CACHE ),
				self::key( $type, $query, $language ),
				Query::now()
			),
			ARRAY_A
		);

		if ( ! is_array( $row ) ) {
			return null;
		}

		$hints = json_decode( (string) ( $row['payload'] ?? '' ), true );

		return array(
			'hit'   => 1 === (int) $row['is_hit'],
			'hints' => is_array( $hints ) ? $hints : array(),
		);
	}

	/**
	 * Store an answer.
	 *
	 * @param string                           $type     ean|name.
	 * @param string                           $query    Query value.
	 * @param string                           $language Language.
	 * @param array<int, array<string, mixed>> $hints    Normalised hints; empty for a miss.
	 * @param int                              $ttl      Seconds; nothing is stored when 0.
	 */
	public function put( string $type, string $query, string $language, array $hints, int $ttl ): void {
		if ( $ttl <= 0 ) {
			return;
		}

		$now = Query::now();

		Query::insert_on_duplicate(
			Schema::table( Schema::PRODUCT_HINT_CACHE ),
			array(
				array(
					'cache_key'   => self::key( $type, $query, $language ),
					'query_type'  => $type,
					'query_value' => mb_substr( self::normalize_query( $query ), 0, 255 ),
					'language'    => $language,
					'payload'     => array() === $hints ? null : (string) wp_json_encode( $hints ),
					'is_hit'      => array() === $hints ? 0 : 1,
					'expires_at'  => gmdate( 'Y-m-d H:i:s', time() + $ttl ),
					'created_at'  => $now,
				),
			),
			array( 'payload', 'is_hit', 'expires_at', 'created_at' )
		);
	}

	/**
	 * Delete expired answers. Called by the housekeeping job.
	 *
	 * @return int Rows removed.
	 */
	public function purge_expired(): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- this table is the cache.
		$removed = $wpdb->query(
			$wpdb->prepare( 'DELETE FROM %i WHERE expires_at <= %s', Schema::table( Schema::PRODUCT_HINT_CACHE ), Query::now() )
		);

		return is_numeric( $removed ) ? (int) $removed : 0;
	}

	/**
	 * The cache key of a query.
	 *
	 * @param string $type     ean|name.
	 * @param string $query    Query value.
	 * @param string $language Language.
	 */
	public static function key( string $type, string $query, string $language ): string {
		return hash( 'sha256', $type . '|' . self::normalize_query( $query ) . '|' . $language );
	}

	/**
	 * A query as compared: trimmed, single spaces, lower case.
	 *
	 * @param string $query Query.
	 */
	private static function normalize_query( string $query ): string {
		$collapsed = preg_replace( '/\s+/u', ' ', trim( $query ) );

		return mb_strtolower( is_string( $collapsed ) ? $collapsed : trim( $query ) );
	}
}
