<?php
/**
 * The merchant's shop value -> InPost dictionary option mapping (GOKINT-1138).
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Mapping;

use Inpost\VonHalsky\Db\Query;
use Inpost\VonHalsky\Db\Schema;

defined( 'ABSPATH' ) || exit;

/**
 * Stores which dictionary option a shop value stands for, per InPost attribute.
 *
 * Keyed by the attribute's local id and the normalised shop value, so "Granatowy", "granatowy " and
 * "GRANATOWY" are one mapping, and one mapping serves every category the attribute is in.
 */
final class ValueMapRepository {

	/**
	 * Seconds a read stays cached; see AttributeMappingRepository::OPTIONS_TTL.
	 */
	private const TTL = 30;

	/**
	 * Mappings read recently, by attribute id.
	 *
	 * @var array<int, array{at:int, map:array<string, string>}>
	 */
	private array $cache = array();

	/**
	 * Forget cached mappings.
	 */
	public function flush_cache(): void {
		$this->cache = array();
	}

	/**
	 * Mappings of one attribute.
	 *
	 * @param int $attribute_id Local attribute id.
	 *
	 * @return array<string, string> normalised shop value => option id.
	 */
	public function for_attribute( int $attribute_id ): array {
		if ( $attribute_id <= 0 ) {
			return array();
		}

		if ( ! isset( $this->cache[ $attribute_id ] ) || time() - $this->cache[ $attribute_id ]['at'] > self::TTL ) {
			$map = array();

			foreach ( $this->rows( $attribute_id ) as $row ) {
				$map[ (string) $row['shop_value_key'] ] = (string) $row['inpost_dictionary_option_id'];
			}

			$this->cache[ $attribute_id ] = array(
				'at'  => time(),
				'map' => $map,
			);
		}

		return $this->cache[ $attribute_id ]['map'];
	}

	/**
	 * Stored rows of one attribute.
	 *
	 * @param int $attribute_id Local attribute id.
	 *
	 * @return array<int, array{shop_value_key:string, shop_value:string, inpost_dictionary_option_id:string}>
	 */
	public function rows( int $attribute_id ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table; cached briefly in for_attribute().
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT shop_value_key, shop_value, inpost_dictionary_option_id FROM %i WHERE attribute_entity_id = %d ORDER BY shop_value ASC',
				Schema::table( Schema::ATTRIBUTE_VALUE_MAP ),
				$attribute_id
			),
			ARRAY_A
		);

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Save the mapping of several shop values of one attribute.
	 *
	 * An empty option id removes the value's mapping (back to automatic matching).
	 *
	 * @param int                   $attribute_id Local attribute id.
	 * @param array<string, string> $mapping      shop value => option id ('' to remove).
	 *
	 * @return array{saved:int, removed:int}|false False on a database error.
	 */
	public function save( int $attribute_id, array $mapping ): array|false {
		global $wpdb;

		$table   = Schema::table( Schema::ATTRIBUTE_VALUE_MAP );
		$now     = Query::now();
		$rows    = array();
		$removed = 0;

		foreach ( $mapping as $shop_value => $option_id ) {
			$key = DictionaryValueMatcher::normalize( (string) $shop_value );

			if ( '' === $key ) {
				continue;
			}

			if ( '' === trim( (string) $option_id ) ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table; the request cache is dropped below.
				$deleted = $wpdb->query(
					$wpdb->prepare( 'DELETE FROM %i WHERE attribute_entity_id = %d AND shop_value_key = %s', $table, $attribute_id, $key )
				);

				if ( false === $deleted ) {
					return false;
				}

				$removed += (int) $deleted;
				continue;
			}

			$rows[ $key ] = array(
				'attribute_entity_id'         => $attribute_id,
				'shop_value_key'              => mb_substr( $key, 0, 191 ),
				'shop_value'                  => mb_substr( trim( (string) $shop_value ), 0, 255 ),
				'inpost_dictionary_option_id' => (string) $option_id,
				'created_at'                  => $now,
				'updated_at'                  => $now,
			);
		}

		unset( $this->cache[ $attribute_id ] );

		if ( array() !== $rows && false === Query::insert_on_duplicate( $table, array_values( $rows ), array( 'shop_value', 'inpost_dictionary_option_id', 'updated_at' ) ) ) {
			return false;
		}

		return array(
			'saved'   => count( $rows ),
			'removed' => $removed,
		);
	}
}
