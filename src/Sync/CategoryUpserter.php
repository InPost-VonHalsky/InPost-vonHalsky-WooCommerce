<?php
/**
 * Category persistence.
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Sync;

use Inpost\VonHalsky\Db\Query;
use Inpost\VonHalsky\Db\Schema;
use Inpost\VonHalsky\Log\Logger;

defined( 'ABSPATH' ) || exit;

/**
 * Writes flattened category rows, resolves parents, and retires vanished categories.
 *
 * Three responsibilities, in the order a sync uses them:
 *
 *   1. save()             — bulk upsert on the (inpost_category_id, language) unique key
 *   2. resolve_parents()  — second pass turning inpost_parent_id strings into local parent_id ints
 *   3. deactivate_orphans() — timestamp-based soft retirement, with a safety valve
 *
 * The second pass exists because a child can be written before its parent within the same payload, so a
 * parent's local auto-increment id is not knowable at insert time. Resolving afterwards in one UPDATE ...
 * JOIN is both correct and cheap; the alternative (insert parents first, in dependency order) means
 * topologically sorting every payload.
 */
final class CategoryUpserter {

	/**
	 * Refuse to retire more than this proportion of a language's categories in one run.
	 *
	 * The safety valve that neither source module has. Soft deletion keyed on `synced_at` is only as
	 * trustworthy as the run that set those timestamps: if the API returns a truncated tree — a partial
	 * outage, a changed default depth, an auth scope quietly reduced — then every category the run did not
	 * see looks like an orphan, and the merchant's entire mapping silently stops matching anything.
	 *
	 * Above this threshold the sweep aborts and says so, on the reasoning that a stale category is a
	 * nuisance while a wiped catalogue is an outage.
	 */
	public const ORPHAN_GUARD_RATIO = 0.5;

	/**
	 * Minimum catalogue size before the guard applies.
	 *
	 * On a nearly-empty table a large proportion means nothing — retiring 3 of 4 rows during early setup is
	 * ordinary.
	 */
	public const ORPHAN_GUARD_MIN_ROWS = 50;

	/**
	 * Constructor.
	 *
	 * @param Logger $logger Logger.
	 */
	public function __construct( private Logger $logger ) {}

	/**
	 * Upsert flattened rows.
	 *
	 * @param array<int|string, array<string, mixed>> $rows Rows from CategoryTreeCollector.
	 *
	 * @return int|false Rows affected as reported by MySQL, or false on database error.
	 */
	public function save( array $rows ): int|false {
		if ( array() === $rows ) {
			return 0;
		}

		$now      = Query::now();
		$prepared = array();

		foreach ( $rows as $row ) {
			$id = isset( $row['inpost_category_id'] ) ? trim( (string) $row['inpost_category_id'] ) : '';

			if ( '' === $id ) {
				continue;
			}

			$prepared[] = array(
				'inpost_category_id' => $id,
				'inpost_parent_id'   => isset( $row['inpost_parent_id'] ) && '' !== (string) $row['inpost_parent_id']
					? (string) $row['inpost_parent_id']
					: null,
				'name'               => (string) ( $row['name'] ?? '' ),
				'description'        => (string) ( $row['description'] ?? '' ),
				'level'              => max( 0, (int) ( $row['level'] ?? 0 ) ),
				'is_leaf'            => ! empty( $row['is_leaf'] ) ? 1 : 0,
				'is_active'          => 1,
				'sort_order'         => max( 0, (int) ( $row['sort_order'] ?? 0 ) ),
				'language'           => (string) ( $row['language'] ?? 'pl' ),
				'created_at'         => $now,
				'updated_at'         => $now,
				'synced_at'          => $now,
			);
		}

		if ( array() === $prepared ) {
			return 0;
		}

		/*
		 * parent_id is deliberately absent from the update list: it is owned by resolve_parents(), and
		 * including it here would null out a correctly resolved parent on every subsequent upsert.
		 *
		 * created_at is likewise absent — it records first discovery.
		 *
		 * is_active IS updated, so a category that reappears after being retired comes back automatically.
		 */
		return Query::insert_on_duplicate(
			Schema::table( Schema::CATEGORY_MAPPING ),
			$prepared,
			array(
				'inpost_parent_id',
				'name',
				'description',
				'level',
				'is_leaf',
				'is_active',
				'sort_order',
				'updated_at',
				'synced_at',
			)
		);
	}

	/**
	 * Turn inpost_parent_id strings into local parent_id references.
	 *
	 * One self-join rather than a row-by-row lookup. Restricted to rows whose parent_id is not already
	 * correct, so repeat calls are cheap.
	 *
	 * @param string $language Language.
	 *
	 * @return int Rows updated.
	 */
	public function resolve_parents( string $language ): int {
		global $wpdb;

		$table = Schema::table( Schema::CATEGORY_MAPPING );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to invalidate.
		$updated = $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i c
				   JOIN %i p
				     ON p.inpost_category_id = c.inpost_parent_id
				    AND p.language = c.language
				    SET c.parent_id = p.entity_id
				  WHERE c.language = %s
				    AND c.inpost_parent_id IS NOT NULL
				    AND (c.parent_id IS NULL OR c.parent_id <> p.entity_id)',
				$table,
				$table,
				$language
			)
		);

		$updated = is_numeric( $updated ) ? (int) $updated : 0;

		// Roots must have a NULL parent_id. A category promoted to root (rare, but it happens when InPost
		// restructures) would otherwise keep pointing at its former parent.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to invalidate.
		$wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET parent_id = NULL
				  WHERE language = %s AND inpost_parent_id IS NULL AND parent_id IS NOT NULL',
				$table,
				$language
			)
		);

		return $updated;
	}

	/**
	 * How many rows still lack a resolvable parent.
	 *
	 * A non-zero count after a completed run is diagnostic, not fatal: it means the payload referenced a
	 * parent it never described. Surfaced on the status screen rather than thrown.
	 *
	 * @param string $language Language.
	 */
	public function unresolved_parents( string $language ): int {
		global $wpdb;

		$table = Schema::table( Schema::CATEGORY_MAPPING );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to invalidate.
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM %i
				  WHERE language = %s AND inpost_parent_id IS NOT NULL AND parent_id IS NULL',
				$table,
				$language
			)
		);
	}

	/**
	 * Retire categories the run did not see.
	 *
	 * Soft, never a DELETE: an offer or a merchant mapping may reference the row, and removing it would
	 * strand both.
	 *
	 * @param string $language   Language.
	 * @param string $started_at The run's start time — the cut-off.
	 *
	 * @return array{deactivated:int, skipped:bool, reason:string, candidates:int, total:int}
	 */
	public function deactivate_orphans( string $language, string $started_at ): array {
		global $wpdb;

		$table = Schema::table( Schema::CATEGORY_MAPPING );

		$result = array(
			'deactivated' => 0,
			'skipped'     => false,
			'reason'      => '',
			'candidates'  => 0,
			'total'       => 0,
		);

		if ( '' === $started_at ) {
			$result['skipped'] = true;
			$result['reason']  = 'no_start_time';

			return $result;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to invalidate.
		$total = (int) $wpdb->get_var(
			$wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE language = %s AND is_active = 1', $table, $language )
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to invalidate.
		$candidates = (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM %i
				  WHERE language = %s AND is_active = 1 AND (synced_at IS NULL OR synced_at < %s)',
				$table,
				$language,
				$started_at
			)
		);

		$result['total']      = $total;
		$result['candidates'] = $candidates;

		if ( 0 === $candidates ) {
			return $result;
		}

		if ( $total >= self::ORPHAN_GUARD_MIN_ROWS && $candidates / $total > self::ORPHAN_GUARD_RATIO ) {
			$result['skipped'] = true;
			$result['reason']  = 'guard_tripped';

			$this->logger->error(
				'Refusing to retire categories: the sweep would deactivate most of the catalogue, which points at a truncated API response rather than genuine removals.',
				array(
					'language'   => $language,
					'candidates' => $candidates,
					'total'      => $total,
					'ratio'      => round( $candidates / $total, 3 ),
					'started_at' => $started_at,
				)
			);

			return $result;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to invalidate.
		$deactivated = $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET is_active = 0, updated_at = %s
				  WHERE language = %s AND is_active = 1 AND (synced_at IS NULL OR synced_at < %s)',
				$table,
				Query::now(),
				$language,
				$started_at
			)
		);

		$result['deactivated'] = is_numeric( $deactivated ) ? (int) $deactivated : 0;

		if ( $result['deactivated'] > 0 ) {
			$this->logger->info(
				'Retired categories no longer present in the InPost catalogue.',
				array(
					'language' => $language,
					'count'    => $result['deactivated'],
				)
			);
		}

		return $result;
	}

	/**
	 * Counts for the status screen.
	 *
	 * @param string $language Language.
	 *
	 * @return array{total:int, active:int, leaves:int, inactive:int, mapped_leaves:int}
	 */
	public function stats( string $language ): array {
		global $wpdb;

		$categories = Schema::table( Schema::CATEGORY_MAPPING );
		$links      = Schema::table( Schema::CATEGORY_LINK );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to invalidate.
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT COUNT(*) AS total,
				        SUM(is_active = 1) AS active,
				        SUM(is_active = 1 AND is_leaf = 1) AS leaves,
				        SUM(is_active = 0) AS inactive
				   FROM %i WHERE language = %s',
				$categories,
				$language
			),
			ARRAY_A
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom tables, no object cache to invalidate.
		$mapped = (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(DISTINCT l.mapping_id)
				   FROM %i l
				   JOIN %i c ON c.entity_id = l.mapping_id
				  WHERE c.language = %s AND c.is_active = 1',
				$links,
				$categories,
				$language
			)
		);

		return array(
			'total'         => (int) ( $row['total'] ?? 0 ),
			'active'        => (int) ( $row['active'] ?? 0 ),
			'leaves'        => (int) ( $row['leaves'] ?? 0 ),
			'inactive'      => (int) ( $row['inactive'] ?? 0 ),
			'mapped_leaves' => $mapped,
		);
	}

	/**
	 * Remove every category for a language.
	 *
	 * Only for the CLI's explicit --clean. Cascades to links and category-attribute rows through
	 * Integrity's sweeps rather than through foreign keys, which dbDelta cannot express.
	 *
	 * @param string $language Language.
	 *
	 * @return int Rows deleted.
	 */
	public function delete_language( string $language ): int {
		global $wpdb;

		$table = Schema::table( Schema::CATEGORY_MAPPING );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to invalidate.
		$deleted = $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE language = %s', $table, $language ) );

		return is_numeric( $deleted ) ? (int) $deleted : 0;
	}
}
