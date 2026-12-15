<?php
/**
 * Category tree reads for the mapping UI.
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Mapping;

use Inpost\VonHalsky\Db\Query;
use Inpost\VonHalsky\Db\Schema;

defined( 'ABSPATH' ) || exit;

/**
 * Reads the synced InPost tree one level at a time.
 *
 * Every method here exists to avoid loading the whole tree. The catalogue runs to thousands of categories,
 * so a mapping screen that renders it eagerly produces a multi-megabyte page that takes seconds to build
 * and locks up the browser laying it out. The UI therefore asks for roots, then for one node's children at
 * a time as the merchant expands them.
 *
 * `has_children` is answered by a single grouped query for a whole level rather than a COUNT per node —
 * the same N+1 that makes Magento's frontier scan slow, in a place where it would be visible as UI lag.
 */
final class CategoryTreeReader {

	/**
	 * Root categories.
	 *
	 * @param string $language Language.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function roots( string $language ): array {
		global $wpdb;

		$table = Schema::table( Schema::CATEGORY_MAPPING );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to invalidate.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT entity_id, inpost_category_id, name, level, is_leaf
				   FROM %i
				  WHERE language = %s AND is_active = 1 AND parent_id IS NULL
			   ORDER BY sort_order ASC, name ASC',
				$table,
				$language
			),
			ARRAY_A
		);

		return $this->decorate( is_array( $rows ) ? $rows : array() );
	}

	/**
	 * Children of one node.
	 *
	 * @param int    $parent_id Local parent id.
	 * @param string $language  Language.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function children( int $parent_id, string $language ): array {
		global $wpdb;

		if ( $parent_id <= 0 ) {
			return $this->roots( $language );
		}

		$table = Schema::table( Schema::CATEGORY_MAPPING );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to invalidate.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT entity_id, inpost_category_id, name, level, is_leaf
				   FROM %i
				  WHERE language = %s AND is_active = 1 AND parent_id = %d
			   ORDER BY sort_order ASC, name ASC',
				$table,
				$language,
				$parent_id
			),
			ARRAY_A
		);

		return $this->decorate( is_array( $rows ) ? $rows : array() );
	}

	/**
	 * One category.
	 *
	 * @param int $entity_id Local id.
	 *
	 * @return array<string, mixed>|null
	 */
	public function find( int $entity_id ): ?array {
		global $wpdb;

		if ( $entity_id <= 0 ) {
			return null;
		}

		$table = Schema::table( Schema::CATEGORY_MAPPING );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to invalidate.
		$row = $wpdb->get_row(
			$wpdb->prepare( 'SELECT * FROM %i WHERE entity_id = %d', $table, $entity_id ),
			ARRAY_A
		);

		return is_array( $row ) ? $row : null;
	}

	/**
	 * One category by its InPost id.
	 *
	 * @param string $inpost_category_id InPost id.
	 * @param string $language           Language.
	 *
	 * @return array<string, mixed>|null
	 */
	public function find_by_inpost_id( string $inpost_category_id, string $language ): ?array {
		global $wpdb;

		if ( '' === $inpost_category_id ) {
			return null;
		}

		$table = Schema::table( Schema::CATEGORY_MAPPING );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to invalidate.
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE inpost_category_id = %s AND language = %s LIMIT 1',
				$table,
				$inpost_category_id,
				$language
			),
			ARRAY_A
		);

		return is_array( $row ) ? $row : null;
	}

	/**
	 * The ancestor chain of a category, root first, including the category itself.
	 *
	 * Walks upward with a bounded loop rather than a recursive CTE: MySQL 5.7 is still common on WordPress
	 * hosting and does not support WITH RECURSIVE. Trees are shallow, so a dozen indexed lookups is
	 * cheaper than requiring MySQL 8.
	 *
	 * @param int $entity_id Local id.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function breadcrumb( int $entity_id ): array {
		$chain   = array();
		$current = $this->find( $entity_id );
		$guard   = 0;

		while ( null !== $current && $guard < 32 ) {
			array_unshift( $chain, $current );

			$parent_id = isset( $current['parent_id'] ) ? (int) $current['parent_id'] : 0;

			if ( $parent_id <= 0 ) {
				break;
			}

			$current = $this->find( $parent_id );
			++$guard;
		}

		return $chain;
	}

	/**
	 * A breadcrumb rendered as text.
	 *
	 * @param int    $entity_id Local id.
	 * @param string $separator Separator.
	 */
	public function path( int $entity_id, string $separator = ' › ' ): string {
		$names = array_map(
			static fn( array $row ): string => (string) ( $row['name'] ?? '' ),
			$this->breadcrumb( $entity_id )
		);

		return implode( $separator, array_filter( $names ) );
	}

	/**
	 * Attach has_children and mapping counts to a level of rows.
	 *
	 * Two grouped queries for the whole level, never one per node.
	 *
	 * @param array<int, array<string, mixed>> $rows Rows.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function decorate( array $rows ): array {
		global $wpdb;

		if ( array() === $rows ) {
			return array();
		}

		$ids = array_map( static fn( array $row ): int => (int) $row['entity_id'], $rows );

		$categories = Schema::table( Schema::CATEGORY_MAPPING );
		$links      = Schema::table( Schema::CATEGORY_LINK );

		$id_list = Query::id_list( $ids );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- custom tables, no object cache to invalidate; {$id_list} is built by Query::id_list(), which absint()s every element.
		$child_counts = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT parent_id, COUNT(*) AS n FROM %i
				  WHERE is_active = 1 AND parent_id IN ({$id_list}) GROUP BY parent_id",
				$categories
			),
			ARRAY_A
		);

		$link_counts = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT mapping_id, COUNT(*) AS n FROM %i
				  WHERE mapping_id IN ({$id_list}) GROUP BY mapping_id",
				$links
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$children = array();
		foreach ( (array) $child_counts as $row ) {
			$children[ (int) $row['parent_id'] ] = (int) $row['n'];
		}

		$linked = array();
		foreach ( (array) $link_counts as $row ) {
			$linked[ (int) $row['mapping_id'] ] = (int) $row['n'];
		}

		return array_map(
			static function ( array $row ) use ( $children, $linked ): array {
				$id = (int) $row['entity_id'];

				return array(
					'entity_id'          => $id,
					'inpost_category_id' => (string) $row['inpost_category_id'],
					'name'               => (string) $row['name'],
					'level'              => (int) $row['level'],
					'is_leaf'            => 1 === (int) $row['is_leaf'],
					'child_count'        => $children[ $id ] ?? 0,
					// A branch the sync has not expanded yet reports no children. Treating it as expandable
					// anyway would give the merchant an arrow that opens onto nothing.
					'has_children'       => ( $children[ $id ] ?? 0 ) > 0,
					'link_count'         => $linked[ $id ] ?? 0,
				);
			},
			$rows
		);
	}
}
