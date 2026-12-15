<?php
/**
 * Category search for the mapping UI.
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Mapping;

use Inpost\VonHalsky\Db\Query;
use Inpost\VonHalsky\Db\Schema;

defined( 'ABSPATH' ) || exit;

/**
 * Finds leaf categories by name, with the full path to each match.
 *
 * The path matters more than the name: a catalogue this size has a dozen categories called "Akcesoria",
 * and a result list of identical names is useless. So every hit carries its ancestor chain.
 *
 * Magento gets those paths by caching a lookup table of the ENTIRE catalogue on first use, then searching
 * it in PHP — "zero DB queries after first load". That trade is wrong here. The blob is megabytes for a
 * real catalogue, it must be serialised into and out of the options table on every request that touches it,
 * and on a site without a persistent object cache that is a multi-megabyte read to answer a keystroke.
 *
 * This does the opposite: let MySQL narrow to at most MAX_RESULTS rows with an indexed LIKE, then resolve
 * ancestors for just those rows, one batched query per level. Bounded work, no cache to invalidate, and
 * correct the moment a sync finishes.
 */
final class CategorySearchIndex {

	/**
	 * Shorter queries match too much to be useful and make the endpoint a cheap way to dump the catalogue.
	 */
	public const MIN_QUERY_LENGTH = 2;

	/**
	 * Result cap.
	 */
	public const MAX_RESULTS = 50;

	/**
	 * Ancestor resolution depth guard.
	 */
	private const MAX_DEPTH = 24;

	/**
	 * Search leaf categories.
	 *
	 * @param string $query    Search term.
	 * @param string $language Language.
	 * @param int    $limit    Result cap.
	 *
	 * @return array<int, array{entity_id:int, inpost_category_id:string, name:string, path:string, link_count:int}>
	 */
	public function search( string $query, string $language, int $limit = self::MAX_RESULTS ): array {
		global $wpdb;

		$query = trim( $query );

		if ( mb_strlen( $query ) < self::MIN_QUERY_LENGTH ) {
			return array();
		}

		$limit = max( 1, min( $limit, self::MAX_RESULTS ) );

		$categories = Schema::table( Schema::CATEGORY_MAPPING );

		$like = '%' . $wpdb->esc_like( $query ) . '%';

		/*
		 * Only leaves: those are the only mappable categories, so offering a branch would produce a mapping
		 * the offer validator then rejects.
		 *
		 * Ordering puts prefix matches first — searching "tele" should surface "Telefony" above
		 * "Akcesoria do telefonów".
		 */
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to invalidate.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT entity_id, inpost_category_id, name, parent_id
				   FROM %i
				  WHERE language = %s AND is_active = 1 AND is_leaf = 1 AND name LIKE %s
			   ORDER BY (name LIKE %s) DESC, CHAR_LENGTH(name) ASC, name ASC
				  LIMIT %d',
				$categories,
				$language,
				$like,
				$wpdb->esc_like( $query ) . '%',
				$limit
			),
			ARRAY_A
		);

		if ( ! is_array( $rows ) || array() === $rows ) {
			return array();
		}

		$paths = $this->resolve_paths( $rows );
		$links = $this->link_counts( array_map( static fn( array $r ): int => (int) $r['entity_id'], $rows ) );

		$results = array();

		foreach ( $rows as $row ) {
			$id = (int) $row['entity_id'];

			$results[] = array(
				'entity_id'          => $id,
				'inpost_category_id' => (string) $row['inpost_category_id'],
				'name'               => (string) $row['name'],
				'path'               => $paths[ $id ] ?? (string) $row['name'],
				'link_count'         => $links[ $id ] ?? 0,
			);
		}

		return $results;
	}

	/**
	 * Resolve ancestor paths for a set of rows.
	 *
	 * One query per tree level, regardless of how many rows are being resolved.
	 *
	 * @param array<int, array<string, mixed>> $rows Rows with entity_id, name and parent_id.
	 *
	 * @return array<int, string> entity_id => path.
	 */
	private function resolve_paths( array $rows ): array {
		global $wpdb;

		$categories = Schema::table( Schema::CATEGORY_MAPPING );

		// chains[leaf_id] = [name, ...] built from the leaf upward, reversed at the end.
		$chains  = array();
		$pending = array();

		foreach ( $rows as $row ) {
			$id            = (int) $row['entity_id'];
			$chains[ $id ] = array( (string) $row['name'] );
			$parent        = (int) ( $row['parent_id'] ?? 0 );

			if ( $parent > 0 ) {
				$pending[ $id ] = $parent;
			}
		}

		$depth = 0;

		while ( array() !== $pending && $depth < self::MAX_DEPTH ) {
			$parent_ids = array_values( array_unique( array_values( $pending ) ) );
			$id_list    = Query::id_list( $parent_ids );

			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- custom table, no object cache to invalidate; {$id_list} is built by Query::id_list(), which absint()s every element.
			$ancestors = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT entity_id, name, parent_id FROM %i WHERE entity_id IN ({$id_list})",
					$categories
				),
				ARRAY_A
			);
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

			if ( ! is_array( $ancestors ) || array() === $ancestors ) {
				break;
			}

			$by_id = array();
			foreach ( $ancestors as $ancestor ) {
				$by_id[ (int) $ancestor['entity_id'] ] = $ancestor;
			}

			$next = array();

			foreach ( $pending as $leaf_id => $parent_id ) {
				if ( ! isset( $by_id[ $parent_id ] ) ) {
					// A dangling parent reference: the chain simply stops here rather than throwing.
					continue;
				}

				$ancestor             = $by_id[ $parent_id ];
				$chains[ $leaf_id ][] = (string) $ancestor['name'];

				$grandparent = (int) ( $ancestor['parent_id'] ?? 0 );

				if ( $grandparent > 0 ) {
					$next[ $leaf_id ] = $grandparent;
				}
			}

			$pending = $next;
			++$depth;
		}

		$paths = array();

		foreach ( $chains as $id => $names ) {
			$paths[ $id ] = implode( ' › ', array_reverse( array_filter( $names ) ) );
		}

		return $paths;
	}

	/**
	 * How many shop categories each of these InPost categories is linked to.
	 *
	 * @param int[] $ids Local category ids.
	 *
	 * @return array<int, int>
	 */
	private function link_counts( array $ids ): array {
		global $wpdb;

		$ids = array_values( array_filter( array_map( 'intval', $ids ) ) );

		if ( array() === $ids ) {
			return array();
		}

		$links   = Schema::table( Schema::CATEGORY_LINK );
		$id_list = Query::id_list( $ids );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- custom table, no object cache to invalidate; {$id_list} is built by Query::id_list(), which absint()s every element.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT mapping_id, COUNT(*) AS n FROM %i WHERE mapping_id IN ({$id_list}) GROUP BY mapping_id",
				$links
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$counts = array();

		foreach ( (array) $rows as $row ) {
			$counts[ (int) $row['mapping_id'] ] = (int) $row['n'];
		}

		return $counts;
	}
}
