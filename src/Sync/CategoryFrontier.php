<?php
/**
 * The set of categories still needing a deeper fetch.
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Sync;

use Inpost\VonHalsky\Db\Query;
use Inpost\VonHalsky\Db\Schema;

defined( 'ABSPATH' ) || exit;

/**
 * Computes which categories the sync still has to expand.
 *
 * The API caps `depth` at 3 per request, so a deeper tree is walked by repeatedly re-fetching the nodes at
 * the current boundary. The set of such nodes — the frontier — is a *query*, not a data structure:
 *
 *     non-leaf categories at level N, stored by the current run, that have no children stored by it yet
 *
 * "By the current run" matters both ways. On a re-sync the children fetched by the previous run are still in
 * the table, and counting them made every depth-limited branch look expanded, so nothing below level 3 was
 * re-fetched and the final batch then retired all of it (3191 categories on stage, including the mapped ones).
 * And a branch the previous run stored but today's tree no longer contains is not ours to expand: InPost
 * answers it with an error, and the walk re-queued it forever instead of reaching finalise, which retires it.
 *
 * That single observation is what makes the whole sync resumable for free. There is no queue to serialise,
 * no cursor to corrupt: a batch that dies halfway loses nothing, because every node it managed to expand
 * now either has children or is flagged as a leaf and therefore drops out of the next frontier query, and
 * every node it never reached is still in it. Re-running converges to the same state.
 *
 * Performance note, because this is the difference between minutes and hours on a real catalogue:
 * Magento's equivalent (findIncompleteCategoriesByLevel) selects every non-leaf row at the level and then
 * issues a separate COUNT(*) per candidate to ask whether it has children. On a catalogue of thousands of
 * categories that is thousands of queries per level. The correlated NOT EXISTS below is one query, backed
 * by idx_frontier (language, level, is_leaf) and idx_parent_id.
 */
final class CategoryFrontier {

	/**
	 * Nodes expanded per batch.
	 *
	 * Each one costs an API call, so this is really "API calls per Action Scheduler action". 25 keeps a
	 * batch comfortably inside any worker timeout while still making visible progress.
	 */
	public const BATCH = 25;

	/**
	 * Deepest level the walk will descend to.
	 *
	 * Purely a runaway guard: a payload cycle or a self-referential parent would otherwise make the walk
	 * advance levels forever. Real InPost trees are far shallower.
	 */
	public const MAX_LEVEL = 12;

	/**
	 * The next batch of nodes to expand at a given level.
	 *
	 * @param string $language Language.
	 * @param int    $level    Level to inspect.
	 * @param string $since    Start of the current run; children synced before it do not count.
	 * @param int    $limit    Maximum rows.
	 *
	 * @return array<int, array{entity_id:int, inpost_category_id:string, name:string, level:int}>
	 */
	public function next( string $language, int $level, string $since, int $limit = self::BATCH ): array {
		global $wpdb;

		$table = Schema::table( Schema::CATEGORY_MAPPING );
		$limit = max( 1, $limit );

		/*
		 * ORDER BY entity_id keeps successive batches deterministic, which matters for resumability: two
		 * runs over the same unchanged data walk the nodes in the same order.
		 */
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to invalidate.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT c.entity_id, c.inpost_category_id, c.name, c.level
				   FROM %i c
				  WHERE c.language = %s
				    AND c.level = %d
				    AND c.is_leaf = 0
				    AND c.is_active = 1
				    AND c.synced_at >= %s
				    AND NOT EXISTS (
				        SELECT 1 FROM %i k WHERE k.parent_id = c.entity_id AND k.synced_at >= %s
				    )
			   ORDER BY c.entity_id ASC
				  LIMIT %d',
				$table,
				$language,
				$level,
				$since,
				$table,
				$since,
				$limit
			),
			ARRAY_A
		);

		if ( ! is_array( $rows ) ) {
			return array();
		}

		return array_map(
			static fn( array $row ): array => array(
				'entity_id'          => (int) $row['entity_id'],
				'inpost_category_id' => (string) $row['inpost_category_id'],
				'name'               => (string) $row['name'],
				'level'              => (int) $row['level'],
			),
			$rows
		);
	}

	/**
	 * How many nodes remain to be expanded at a level.
	 *
	 * @param string $language Language.
	 * @param int    $level    Level.
	 * @param string $since    Start of the current run.
	 */
	public function count_at( string $language, int $level, string $since ): int {
		global $wpdb;

		$table = Schema::table( Schema::CATEGORY_MAPPING );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to invalidate.
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*)
				   FROM %i c
				  WHERE c.language = %s AND c.level = %d AND c.is_leaf = 0 AND c.is_active = 1 AND c.synced_at >= %s
				    AND NOT EXISTS ( SELECT 1 FROM %i k WHERE k.parent_id = c.entity_id AND k.synced_at >= %s )',
				$table,
				$language,
				$level,
				$since,
				$table,
				$since
			)
		);
	}

	/**
	 * Whether anything remains at a level.
	 *
	 * @param string $language Language.
	 * @param int    $level    Level.
	 * @param string $since    Start of the current run.
	 */
	public function has_any( string $language, int $level, string $since ): bool {
		return $this->count_at( $language, $level, $since ) > 0;
	}

	/**
	 * Whether any level at or beyond the given one still has work.
	 *
	 * Used to decide between advancing a level and finishing the walk. A single query rather than a loop
	 * over levels, because a tree can be ragged — one branch nine deep while the rest stopped at three.
	 *
	 * @param string $language Language.
	 * @param int    $from     Lowest level to consider.
	 * @param string $since    Start of the current run.
	 */
	public function next_pending_level( string $language, int $from, string $since ): ?int {
		global $wpdb;

		$table = Schema::table( Schema::CATEGORY_MAPPING );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to invalidate.
		$level = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT MIN(c.level)
				   FROM %i c
				  WHERE c.language = %s AND c.level >= %d AND c.level <= %d
				    AND c.is_leaf = 0 AND c.is_active = 1 AND c.synced_at >= %s
				    AND NOT EXISTS ( SELECT 1 FROM %i k WHERE k.parent_id = c.entity_id AND k.synced_at >= %s )',
				$table,
				$language,
				max( 0, $from ),
				self::MAX_LEVEL,
				$since,
				$table,
				$since
			)
		);

		return null === $level ? null : (int) $level;
	}

	/**
	 * Flag a category as a leaf.
	 *
	 * Called when the API reports a node has no children after all. This is what removes it from the
	 * frontier and therefore what makes the walk terminate: without it, a childless node the payload
	 * described as a branch would be re-fetched on every pass forever.
	 *
	 * @param string $inpost_category_id Category id.
	 * @param string $language           Language.
	 */
	public function mark_leaf( string $inpost_category_id, string $language ): int {
		global $wpdb;

		if ( '' === $inpost_category_id ) {
			return 0;
		}

		return $this->mark_leaves( array( $inpost_category_id ), $language );
	}

	/**
	 * Flag several categories as leaves in one statement.
	 *
	 * @param string[] $inpost_category_ids Category ids.
	 * @param string   $language            Language.
	 *
	 * @return int Rows updated.
	 */
	public function mark_leaves( array $inpost_category_ids, string $language ): int {
		global $wpdb;

		$ids = array_values( array_unique( array_filter( array_map( 'strval', $inpost_category_ids ) ) ) );

		if ( array() === $ids ) {
			return 0;
		}

		$table        = Schema::table( Schema::CATEGORY_MAPPING );
		$placeholders = Query::placeholders( count( $ids ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to invalidate.
		$updated = $wpdb->query(
			$wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- the sniff only counts the %i/%s it can see textually and cannot evaluate the spread array_merge() call, so it undercounts against the %s markers folded in via {$placeholders}.
				"UPDATE %i
				    SET is_leaf = 1, updated_at = %s
				  WHERE language = %s AND is_leaf = 0 AND inpost_category_id IN ({$placeholders})", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- {$placeholders} is a list of %s built by Query::placeholders(); the ids are bound below.
				...array_merge( array( $table, Query::now(), $language ), $ids )
			)
		);

		return is_numeric( $updated ) ? (int) $updated : 0;
	}

	/**
	 * Local ids for a set of InPost category ids.
	 *
	 * One query, so callers never loop.
	 *
	 * @param string[] $inpost_category_ids Category ids.
	 * @param string   $language            Language.
	 *
	 * @return array<string, int> InPost id => local entity id.
	 */
	public function resolve_ids( array $inpost_category_ids, string $language ): array {
		global $wpdb;

		$ids = array_values( array_unique( array_filter( array_map( 'strval', $inpost_category_ids ) ) ) );

		if ( array() === $ids ) {
			return array();
		}

		$table        = Schema::table( Schema::CATEGORY_MAPPING );
		$placeholders = Query::placeholders( count( $ids ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to invalidate.
		$rows = $wpdb->get_results(
			$wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- the sniff only counts the %i/%s it can see textually and cannot evaluate the spread array_merge() call, so it undercounts against the %s markers folded in via {$placeholders}.
				"SELECT inpost_category_id, entity_id FROM %i
				  WHERE language = %s AND inpost_category_id IN ({$placeholders})", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- {$placeholders} is a list of %s built by Query::placeholders(); the ids are bound below.
				...array_merge( array( $table, $language ), $ids )
			),
			ARRAY_A
		);

		$map = array();

		foreach ( (array) $rows as $row ) {
			$map[ (string) $row['inpost_category_id'] ] = (int) $row['entity_id'];
		}

		return $map;
	}

	/**
	 * Active leaf category ids, for the attribute sync to chunk over.
	 *
	 * @param string $language Language.
	 * @param int    $limit    0 for no limit.
	 * @param int    $offset   Offset.
	 *
	 * @return string[]
	 */
	public function leaf_ids( string $language, int $limit = 0, int $offset = 0 ): array {
		global $wpdb;

		$table = Schema::table( Schema::CATEGORY_MAPPING );

		$sql    = 'SELECT inpost_category_id FROM %i
		            WHERE language = %s AND is_leaf = 1 AND is_active = 1
		         ORDER BY entity_id ASC';
		$params = array( $table, $language );

		if ( $limit > 0 ) {
			$sql     .= ' LIMIT %d OFFSET %d';
			$params[] = $limit;
			$params[] = max( 0, $offset );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- custom table, no object cache to invalidate; $sql is literal SQL with %i/%s/%d placeholders, bound here by prepare().
		$ids = $wpdb->get_col( $wpdb->prepare( $sql, ...$params ) );

		return is_array( $ids ) ? array_map( 'strval', $ids ) : array();
	}
}
