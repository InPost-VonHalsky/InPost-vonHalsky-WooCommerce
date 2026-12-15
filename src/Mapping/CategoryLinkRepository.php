<?php
/**
 * Shop-to-InPost category links (F05).
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Mapping;

use Inpost\VonHalsky\Db\Query;
use Inpost\VonHalsky\Db\Schema;

defined( 'ABSPATH' ) || exit;

/**
 * The merchant's manual links between WooCommerce product categories and InPost leaf categories.
 *
 * Deliberately many-to-many. It is tempting to model this as one InPost category per shop category and
 * store it in term meta, which would be less code — but merchants routinely have a broad shop category
 * ("Elektronika") that legitimately maps to several InPost leaves, and an InPost leaf that several shop
 * categories feed into. A one-to-one model forces them to restructure their catalogue to satisfy the
 * plugin, and the offer form still has to cope with ambiguity.
 *
 * `store_id` is carried because the source schema has it and dropping the column would make a future
 * multi-site story impossible. It is always 0 today; multi-store is explicitly out of scope.
 */
final class CategoryLinkRepository {

	/**
	 * The only store id in use. Named rather than inlined so the multi-store seam is findable.
	 */
	public const DEFAULT_STORE_ID = 0;

	/**
	 * Shop term ids linked to an InPost category.
	 *
	 * @param int $mapping_id Local InPost category id.
	 *
	 * @return int[]
	 */
	public function term_ids_for( int $mapping_id ): array {
		global $wpdb;

		if ( $mapping_id <= 0 ) {
			return array();
		}

		$table = Schema::table( Schema::CATEGORY_LINK );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to invalidate.
		$ids = $wpdb->get_col(
			$wpdb->prepare( 'SELECT term_id FROM %i WHERE mapping_id = %d ORDER BY term_id ASC', $table, $mapping_id )
		);

		return array_map( 'intval', (array) $ids );
	}

	/**
	 * InPost categories linked to a shop term.
	 *
	 * @param int $term_id Shop term id.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function mappings_for_term( int $term_id ): array {
		global $wpdb;

		if ( $term_id <= 0 ) {
			return array();
		}

		$links      = Schema::table( Schema::CATEGORY_LINK );
		$categories = Schema::table( Schema::CATEGORY_MAPPING );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom tables, no object cache to invalidate.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT c.entity_id, c.inpost_category_id, c.name, c.is_leaf, c.is_active, c.language
				   FROM %i l
				   JOIN %i c ON c.entity_id = l.mapping_id
				  WHERE l.term_id = %d
			   ORDER BY c.name ASC',
				$links,
				$categories,
				$term_id
			),
			ARRAY_A
		);

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Replace the links for one InPost category.
	 *
	 * Upsert the new set first, then delete what is no longer in it. The other way round, a failed insert after
	 * a successful delete left the category with no links at all while the screen reported success.
	 *
	 * @param int   $mapping_id Local InPost category id.
	 * @param int[] $term_ids   Shop term ids.
	 * @param int   $store_id   Store id.
	 *
	 * @return int|false Links stored, or false on database error.
	 */
	public function replace_links( int $mapping_id, array $term_ids, int $store_id = self::DEFAULT_STORE_ID ): int|false {
		global $wpdb;

		if ( $mapping_id <= 0 ) {
			return 0;
		}

		$table = Schema::table( Schema::CATEGORY_LINK );

		$term_ids = array_values( array_unique( array_filter( array_map( 'intval', $term_ids ), static fn( int $id ): bool => $id > 0 ) ) );

		if ( array() !== $term_ids ) {
			$now  = Query::now();
			$rows = array();

			foreach ( $term_ids as $term_id ) {
				$rows[] = array(
					'mapping_id' => $mapping_id,
					'term_id'    => $term_id,
					'store_id'   => $store_id,
					'created_at' => $now,
				);
			}

			if ( false === Query::insert_on_duplicate( $table, $rows, array( 'created_at' ) ) ) {
				return false;
			}
		}

		$keep = array() === $term_ids ? '' : ' AND term_id NOT IN (' . implode( ',', array_fill( 0, count( $term_ids ), '%d' ) ) . ')';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- custom table; $keep holds only %d placeholders, one per bound term id.
		$deleted = $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE mapping_id = %d AND store_id = %d' . $keep, $table, $mapping_id, $store_id, ...$term_ids ) );

		return false === $deleted ? false : count( $term_ids );
	}

	/**
	 * Remove every link for an InPost category.
	 *
	 * @param int $mapping_id Local InPost category id.
	 *
	 * @return int Rows deleted.
	 */
	public function delete_for_mapping( int $mapping_id ): int {
		global $wpdb;

		if ( $mapping_id <= 0 ) {
			return 0;
		}

		$table = Schema::table( Schema::CATEGORY_LINK );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to invalidate.
		$deleted = $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE mapping_id = %d', $table, $mapping_id ) );

		return is_numeric( $deleted ) ? (int) $deleted : 0;
	}

	/**
	 * Remove every link to a shop term.
	 *
	 * Called when a product category is deleted. WordPress has no foreign keys, so without this hook the
	 * row would linger and the mapping screen would show a link to a category that no longer exists.
	 *
	 * @param int $term_id Shop term id.
	 *
	 * @return int Rows deleted.
	 */
	public function delete_for_term( int $term_id ): int {
		global $wpdb;

		if ( $term_id <= 0 ) {
			return 0;
		}

		$table = Schema::table( Schema::CATEGORY_LINK );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to invalidate.
		$deleted = $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE term_id = %d', $table, $term_id ) );

		return is_numeric( $deleted ) ? (int) $deleted : 0;
	}

	/**
	 * InPost leaf categories reachable from a product's categories.
	 *
	 * The lookup the offer pipeline depends on, and the reason links are many-to-many: a product can sit in
	 * several shop categories, each of which may be linked to several InPost leaves.
	 *
	 * Results are ordered by shop-term depth, deepest first, so the most specific mapping is the natural
	 * default. A product in both "Elektronika" and "Elektronika > Telefony" should offer the phone category
	 * first — that is almost always the merchant's intent.
	 *
	 * @param int    $product_id WooCommerce product or variation id; a variation resolves through its parent.
	 * @param string $language   Language.
	 *
	 * @return array<int, array{entity_id:int, inpost_category_id:string, name:string, term_id:int, term_name:string, depth:int}>
	 */
	public function resolve_for_product( int $product_id, string $language ): array {
		if ( $product_id <= 0 ) {
			return array();
		}

		// A variation has no categories of its own; it is listed in its parent's.
		$owner = 'product_variation' === get_post_type( $product_id ) ? (int) wp_get_post_parent_id( $product_id ) : $product_id;
		$terms = $owner > 0 ? wp_get_post_terms( $owner, 'product_cat', array( 'fields' => 'all' ) ) : array();

		if ( is_wp_error( $terms ) || array() === $terms ) {
			return array();
		}

		$depths = array();
		$names  = array();

		foreach ( $terms as $term ) {
			$term_id            = (int) $term->term_id;
			$depths[ $term_id ] = count( get_ancestors( $term_id, 'product_cat', 'taxonomy' ) );
			$names[ $term_id ]  = (string) $term->name;
		}

		return $this->resolve_for_terms( array_keys( $depths ), $language, $depths, $names );
	}

	/**
	 * InPost leaf categories linked to a set of shop terms.
	 *
	 * @param int[]              $term_ids Shop term ids.
	 * @param string             $language Language.
	 * @param array<int, int>    $depths   term_id => depth, for ordering.
	 * @param array<int, string> $names    term_id => name.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function resolve_for_terms( array $term_ids, string $language, array $depths = array(), array $names = array() ): array {
		global $wpdb;

		$term_ids = array_values( array_unique( array_filter( array_map( 'intval', $term_ids ) ) ) );

		if ( array() === $term_ids ) {
			return array();
		}

		$links      = Schema::table( Schema::CATEGORY_LINK );
		$categories = Schema::table( Schema::CATEGORY_MAPPING );

		$id_list = Query::id_list( $term_ids );

		// Only active leaves: a link to a retired or non-leaf category must not be offered as a valid
		// target, or the offer would be rejected by InPost with a message the merchant cannot act on.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- custom tables, no object cache to invalidate; {$id_list} is built by Query::id_list(), which absint()s every element.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT c.entity_id, c.inpost_category_id, c.name, l.term_id
				   FROM %i l
				   JOIN %i c ON c.entity_id = l.mapping_id
				  WHERE l.term_id IN ({$id_list})
				    AND c.language = %s AND c.is_active = 1 AND c.is_leaf = 1",
				$links,
				$categories,
				$language
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		if ( ! is_array( $rows ) || array() === $rows ) {
			return array();
		}

		$results = array();

		foreach ( $rows as $row ) {
			$term_id = (int) $row['term_id'];

			$results[] = array(
				'entity_id'          => (int) $row['entity_id'],
				'inpost_category_id' => (string) $row['inpost_category_id'],
				'name'               => (string) $row['name'],
				'term_id'            => $term_id,
				'term_name'          => $names[ $term_id ] ?? '',
				'depth'              => $depths[ $term_id ] ?? 0,
			);
		}

		usort(
			$results,
			static function ( array $a, array $b ): int {
				$by_depth = $b['depth'] <=> $a['depth'];

				return 0 !== $by_depth ? $by_depth : strcmp( $a['name'], $b['name'] );
			}
		);

		return $results;
	}

	/**
	 * Whether a product has any usable InPost category.
	 *
	 * The gate for publication (F05) and for bulk draft creation (F11).
	 *
	 * @param int    $product_id Product id.
	 * @param string $language   Language.
	 */
	public function product_is_mapped( int $product_id, string $language ): bool {
		return array() !== $this->resolve_for_product( $product_id, $language );
	}

	/**
	 * Mapped InPost categories, for the list table.
	 *
	 * @param string               $language Language.
	 * @param array<string, mixed> $args     search, orderby, order, per_page, page.
	 *
	 * @return array{rows:array<int, array<string, mixed>>, total:int}
	 */
	public function paginate( string $language, array $args = array() ): array {
		global $wpdb;

		$links      = Schema::table( Schema::CATEGORY_LINK );
		$categories = Schema::table( Schema::CATEGORY_MAPPING );

		$per_page = max( 1, min( (int) ( $args['per_page'] ?? 20 ), 200 ) );
		$page     = max( 1, (int) ( $args['page'] ?? 1 ) );
		$offset   = ( $page - 1 ) * $per_page;
		$search   = trim( (string) ( $args['search'] ?? '' ) );

		$where  = array( 'c.language = %s' );
		$params = array( $language );

		if ( '' !== $search ) {
			$where[]  = 'c.name LIKE %s';
			$params[] = '%' . $wpdb->esc_like( $search ) . '%';
		}

		$where_sql = implode( ' AND ', $where );

		// Returns the full "ORDER BY <expr> <dir>" clause, so it is interpolated without a second ORDER BY.
		// The default is a whitelist KEY, not an expression.
		$order_sql = Query::order_by(
			(string) ( $args['orderby'] ?? 'name' ),
			(string) ( $args['order'] ?? 'asc' ),
			array(
				'name'  => 'c.name',
				'links' => 'link_count',
				'level' => 'c.level',
			),
			'name'
		);

		// Categories with at least one link. HAVING rather than a WHERE EXISTS so link_count is available
		// for ordering without a second query.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- custom tables, no object cache to invalidate; {$where_sql} joins literal fragments that carry a %s placeholder for every request-derived value, all bound through $params, and {$order_sql} is built by Query::order_by() from the column whitelist above with the direction normalised to ASC/DESC; the placeholder-count sniff only counts the %i/%d it can see textually and cannot evaluate the spread $params.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT c.entity_id, c.inpost_category_id, c.name, c.level, c.is_leaf, c.is_active,
				        COUNT(l.link_id) AS link_count
				   FROM %i c
				   JOIN %i l ON l.mapping_id = c.entity_id
				  WHERE {$where_sql}
			   GROUP BY c.entity_id
				  {$order_sql}
				  LIMIT %d OFFSET %d",
				$categories,
				$links,
				...array_merge( $params, array( $per_page, $offset ) )
			),
			ARRAY_A
		);

		$total = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(DISTINCT c.entity_id)
				   FROM %i c
				   JOIN %i l ON l.mapping_id = c.entity_id
				  WHERE {$where_sql}",
				$categories,
				$links,
				...$params
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

		return array(
			'rows'  => is_array( $rows ) ? $rows : array(),
			'total' => $total,
		);
	}

	/**
	 * Total number of links.
	 */
	public function count(): int {
		global $wpdb;

		$table = Schema::table( Schema::CATEGORY_LINK );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to invalidate.
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $table ) );
	}
}
