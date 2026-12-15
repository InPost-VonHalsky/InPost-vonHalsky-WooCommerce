<?php
/**
 * Attribute persistence.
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
 * Writes attributes, their category relations, and their dictionary options.
 *
 * Three tables, written in dependency order, because the relation table references attributes by their
 * LOCAL id rather than by the InPost UUID (matching the source schema):
 *
 *   1. save_attributes()  — upsert into inpost_attribute, keyed (inpost_attribute_id, lang)
 *   2. resolve_ids()      — UUID -> local entity_id map
 *   3. save_relations()   — upsert into inpost_category_attribute using those local ids
 *   4. save_dictionary()  — upsert options, also keyed by local attribute id
 *
 * The single most consequential line in this class is the update-column list in save_relations(): it
 * omits `shop_attribute_key`. That column holds the merchant's attribute mapping — hand-entered work —
 * and the sync must never touch it. Including it, which is the obvious thing to do when writing an upsert
 * that lists "all the columns", would wipe every mapping on every scheduled sync. The catalogue is
 * API-owned; the mapping is merchant-owned; they share a row and must not share a writer.
 */
final class AttributeUpserter {

	/**
	 * Constructor.
	 *
	 * @param Logger $logger Logger.
	 */
	public function __construct( private Logger $logger ) {}

	/**
	 * Upsert attribute definitions.
	 *
	 * @param array<int, array<string, mixed>> $attributes Normalised attributes.
	 * @param string                           $language   Language.
	 *
	 * @return int|false Rows affected, or false on database error.
	 */
	public function save_attributes( array $attributes, string $language ): int|false {
		if ( array() === $attributes ) {
			return 0;
		}

		$now  = Query::now();
		$rows = array();

		foreach ( $attributes as $attribute ) {
			$id = isset( $attribute['inpost_attribute_id'] ) ? trim( (string) $attribute['inpost_attribute_id'] ) : '';

			if ( '' === $id ) {
				continue;
			}

			$rows[] = array(
				'inpost_attribute_id' => $id,
				'name'                => (string) ( $attribute['name'] ?? '' ),
				'type'                => (string) ( $attribute['type'] ?? '' ),
				'lang'                => $language,
				'expected_value'      => (string) ( $attribute['expected_value'] ?? '' ),
				'description'         => (string) ( $attribute['description'] ?? '' ),
				// This is the attribute's global requiredness. Per-category requiredness lives on the
				// relation row, which is the one the offer form actually consults.
				'required'            => ! empty( $attribute['required'] ) ? 1 : 0,
				'is_active'           => 1,
				'created_at'          => $now,
				'updated_at'          => $now,
				'synced_at'           => $now,
			);
		}

		if ( array() === $rows ) {
			return 0;
		}

		return Query::insert_on_duplicate(
			Schema::table( Schema::ATTRIBUTE ),
			$rows,
			array( 'name', 'type', 'expected_value', 'description', 'required', 'is_active', 'updated_at', 'synced_at' )
		);
	}

	/**
	 * Map attribute UUIDs to local ids.
	 *
	 * @param string[] $uuids    Attribute UUIDs.
	 * @param string   $language Language.
	 *
	 * @return array<string, int> UUID => local entity id.
	 */
	public function resolve_ids( array $uuids, string $language ): array {
		global $wpdb;

		$uuids = array_values( array_unique( array_filter( array_map( 'strval', $uuids ) ) ) );

		if ( array() === $uuids ) {
			return array();
		}

		$table        = Schema::table( Schema::ATTRIBUTE );
		$placeholders = Query::placeholders( count( $uuids ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to invalidate.
		$rows = $wpdb->get_results(
			$wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- the sniff only counts the %i/%s it can see textually and cannot evaluate the spread array_merge() call, so it undercounts against the %s markers folded in via {$placeholders}.
				"SELECT inpost_attribute_id, entity_id FROM %i
				  WHERE lang = %s AND inpost_attribute_id IN ({$placeholders})", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- {$placeholders} is a list of %s built by Query::placeholders(); the UUIDs are bound below.
				...array_merge( array( $table, $language ), $uuids )
			),
			ARRAY_A
		);

		$map = array();

		foreach ( (array) $rows as $row ) {
			$map[ (string) $row['inpost_attribute_id'] ] = (int) $row['entity_id'];
		}

		return $map;
	}

	/**
	 * Upsert category-attribute relations.
	 *
	 * @param string                           $inpost_category_id  Category UUID.
	 * @param int                              $category_mapping_id Local category id.
	 * @param array<int, array<string, mixed>> $attributes          Normalised attributes.
	 * @param array<string, int>               $id_map              UUID => local attribute id.
	 *
	 * @return int|false Rows affected, or false on database error.
	 */
	public function save_relations( string $inpost_category_id, int $category_mapping_id, array $attributes, array $id_map ): int|false {
		if ( '' === $inpost_category_id || array() === $attributes ) {
			return 0;
		}

		$now  = Query::now();
		$rows = array();

		foreach ( $attributes as $attribute ) {
			$uuid = (string) ( $attribute['inpost_attribute_id'] ?? '' );

			if ( '' === $uuid || ! isset( $id_map[ $uuid ] ) ) {
				continue;
			}

			$rows[] = array(
				'inpost_category_id'  => $inpost_category_id,
				'category_mapping_id' => $category_mapping_id,
				'inpost_attribute_id' => $id_map[ $uuid ],
				'required'            => ! empty( $attribute['required'] ) ? 1 : 0,
				'is_active'           => 1,
				'created_at'          => $now,
				'updated_at'          => $now,
				'synced_at'           => $now,
			);
		}

		if ( array() === $rows ) {
			return 0;
		}

		/*
		 * shop_attribute_key is absent from this list ON PURPOSE — see the class docblock. It is the
		 * merchant's mapping, and the sync is not its writer.
		 *
		 * category_mapping_id IS updated, because a category re-imported after a purge gets a new local id
		 * and the relation must follow it.
		 */
		return Query::insert_on_duplicate(
			Schema::table( Schema::CATEGORY_ATTRIBUTE ),
			$rows,
			array( 'category_mapping_id', 'required', 'is_active', 'updated_at', 'synced_at' )
		);
	}

	/**
	 * Upsert dictionary options.
	 *
	 * @param array<int, array<string, mixed>> $attributes Normalised attributes carrying dictionaries.
	 * @param array<string, int>               $id_map     UUID => local attribute id.
	 * @param string                           $language   Language.
	 *
	 * @return int|false Options written, or false on database error.
	 */
	public function save_dictionary( array $attributes, array $id_map, string $language ): int|false {
		$now  = Query::now();
		$rows = array();

		foreach ( $attributes as $attribute ) {
			$uuid = (string) ( $attribute['inpost_attribute_id'] ?? '' );

			if ( '' === $uuid || ! isset( $id_map[ $uuid ] ) ) {
				continue;
			}

			$options = isset( $attribute['dictionary'] ) && is_array( $attribute['dictionary'] )
				? $attribute['dictionary']
				: array();

			foreach ( $options as $option ) {
				$option_id = (string) ( $option['option_id'] ?? '' );

				if ( '' === $option_id ) {
					continue;
				}

				$rows[] = array(
					'attribute_entity_id'         => $id_map[ $uuid ],
					'inpost_dictionary_option_id' => $option_id,
					'lang'                        => $language,
					'value'                       => (string) ( $option['value'] ?? $option_id ),
					'active'                      => 1,
					'created_at'                  => $now,
					'updated_at'                  => $now,
				);
			}
		}

		if ( array() === $rows ) {
			return 0;
		}

		return Query::insert_on_duplicate(
			Schema::table( Schema::ATTRIBUTE_DICTIONARY ),
			$rows,
			array( 'value', 'active', 'updated_at' )
		);
	}

	/**
	 * Leaf categories this run has not processed yet.
	 *
	 * The same trick as CategoryFrontier: expressing "still to do" as a query rather than an offset makes
	 * the batch chain resumable and immune to drift. An offset over an ordered list looks equivalent but
	 * silently skips rows if anything is inserted mid-run, and re-processes rows if anything is removed.
	 *
	 * A leaf is pending when it has no relation rows at all, or when none of them were touched by this run.
	 *
	 * A full run (the first one, see AttributeSyncService::scope_for()) covers every active leaf, mapped ones
	 * first so they are usable within seconds. Later runs only refresh leaves linked to a shop category.
	 *
	 * @param string $language   Language.
	 * @param string $started_at Run start time.
	 * @param int    $limit      Batch size.
	 * @param bool   $all_leaves Every active leaf, not only those linked to a shop category.
	 *
	 * @return array<int, array{entity_id:int, inpost_category_id:string}>
	 */
	public function pending_leaves( string $language, string $started_at, int $limit, bool $all_leaves = false ): array {
		global $wpdb;

		$categories = Schema::table( Schema::CATEGORY_MAPPING );
		$links      = Schema::table( Schema::CATEGORY_LINK );
		$relations  = Schema::table( Schema::CATEGORY_ATTRIBUTE );

		$limit = max( 1, $limit );

		// A refresh only covers categories at least one shop category is linked to; a full run covers every
		// leaf, linked ones first. Expressing the remaining work as a query keeps the batch chain resumable.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom tables, no object cache to invalidate.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT c.entity_id, c.inpost_category_id
				   FROM %i c
				  WHERE c.language = %s AND c.is_leaf = 1 AND c.is_active = 1
				    AND (%d = 1 OR EXISTS (SELECT 1 FROM %i l WHERE l.mapping_id = c.entity_id))
				    AND NOT EXISTS (
				        SELECT 1 FROM %i r
				         WHERE r.category_mapping_id = c.entity_id
				           AND r.synced_at IS NOT NULL
				           AND r.synced_at >= %s
				    )
			   ORDER BY EXISTS (SELECT 1 FROM %i l2 WHERE l2.mapping_id = c.entity_id) DESC, c.entity_id ASC
				  LIMIT %d',
				$categories,
				$language,
				$all_leaves ? 1 : 0,
				$links,
				$relations,
				$started_at,
				$links,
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
			),
			$rows
		);
	}

	/**
	 * Mark a leaf as processed even though it has no attributes.
	 *
	 * Without this, a category the API reports as having no attributes would never satisfy the
	 * pending_leaves() query and the batch chain would revisit it on every pass, forever. This is the
	 * attribute-side equivalent of marking a childless branch as a leaf.
	 *
	 * Implemented as one marker relation row per category, with inpost_attribute_id = 0. That id can never
	 * collide with a real attribute (auto-increment starts at 1), it satisfies both unique keys, and it is
	 * invisible to every read path because those all join to the attribute table and so drop a
	 * non-existent id. It is deliberately written with is_active = 0 as well, so even a future read that
	 * forgot the join would skip it.
	 *
	 * @param array<int, array{entity_id:int, inpost_category_id:string}> $leaves Leaves to mark.
	 *
	 * @return int|false Rows written, or false on database error.
	 */
	public function mark_leaves_without_attributes( array $leaves ): int|false {
		$now  = Query::now();
		$rows = array();

		foreach ( $leaves as $leaf ) {
			$entity_id = (int) ( $leaf['entity_id'] ?? 0 );
			$uuid      = (string) ( $leaf['inpost_category_id'] ?? '' );

			if ( $entity_id <= 0 || '' === $uuid ) {
				continue;
			}

			$rows[] = array(
				'inpost_category_id'  => $uuid,
				'category_mapping_id' => $entity_id,
				'inpost_attribute_id' => 0,
				'required'            => 0,
				'is_active'           => 0,
				'created_at'          => $now,
				'updated_at'          => $now,
				'synced_at'           => $now,
			);
		}

		if ( array() === $rows ) {
			return 0;
		}

		// The caller already holds the UUIDs from pending_leaves(), so no lookup is needed here — which is
		// the point of passing whole leaf rows rather than bare ids.
		return Query::insert_on_duplicate(
			Schema::table( Schema::CATEGORY_ATTRIBUTE ),
			$rows,
			array( 'updated_at', 'synced_at' )
		);
	}

	/**
	 * Retire attributes the run did not see.
	 *
	 * Runs once after every leaf category has been processed, never per category — an attribute is global,
	 * so judging it against a single category's payload would retire most of the catalogue on every batch.
	 *
	 * @param string $language   Language.
	 * @param string $started_at Run start time.
	 *
	 * @return array{attributes:int, relations:int, skipped:bool}
	 */
	public function deactivate_orphans( string $language, string $started_at ): array {
		global $wpdb;

		$result = array(
			'attributes' => 0,
			'relations'  => 0,
			'skipped'    => false,
		);

		if ( '' === $started_at ) {
			$result['skipped'] = true;

			return $result;
		}

		$attributes = Schema::table( Schema::ATTRIBUTE );
		$relations  = Schema::table( Schema::CATEGORY_ATTRIBUTE );
		$categories = Schema::table( Schema::CATEGORY_MAPPING );
		$links      = Schema::table( Schema::CATEGORY_LINK );

		// Only consider attributes associated with mapped categories. An attribute shared by any unmapped
		// category is retained because this partial run has no evidence about that category's current data.
		$attribute_scope = 'EXISTS (
			SELECT 1 FROM %i r
			  JOIN %i c ON c.entity_id = r.category_mapping_id
			 WHERE r.inpost_attribute_id = a.entity_id
			   AND c.language = %s
			   AND EXISTS (SELECT 1 FROM %i l WHERE l.mapping_id = c.entity_id)
		)
		AND NOT EXISTS (
			SELECT 1 FROM %i r2
			  JOIN %i c2 ON c2.entity_id = r2.category_mapping_id
			 WHERE r2.inpost_attribute_id = a.entity_id
			   AND c2.language = %s
			   AND NOT EXISTS (SELECT 1 FROM %i l2 WHERE l2.mapping_id = c2.entity_id)
		)';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom tables, no object cache to invalidate.
		$total = (int) $wpdb->get_var(
			$wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- the shared fragment supplies additional bound placeholders.
				"SELECT COUNT(*) FROM %i a WHERE a.lang = %s AND a.is_active = 1 AND {$attribute_scope}", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- shared SQL fragment is fixed and its values remain prepared below.
				$attributes,
				$language,
				$relations,
				$categories,
				$language,
				$links,
				$relations,
				$categories,
				$language,
				$links
			)
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom tables, no object cache to invalidate.
		$candidates = (int) $wpdb->get_var(
			$wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- the shared fragment supplies additional bound placeholders.
				"SELECT COUNT(*) FROM %i a
				  WHERE a.lang = %s AND a.is_active = 1 AND (a.synced_at IS NULL OR a.synced_at < %s)
				    AND {$attribute_scope}", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- shared SQL fragment is fixed and its values remain prepared below.
				$attributes,
				$language,
				$started_at,
				$relations,
				$categories,
				$language,
				$links,
				$relations,
				$categories,
				$language,
				$links
			)
		);

		if ( 0 === $candidates ) {
			return $result;
		}

		if ( $total >= CategoryUpserter::ORPHAN_GUARD_MIN_ROWS
			&& $candidates / $total > CategoryUpserter::ORPHAN_GUARD_RATIO ) {
			$result['skipped'] = true;

			$this->logger->error(
				'Refusing to retire attributes: the sweep would deactivate most of them, which points at an incomplete run rather than genuine removals.',
				array(
					'language'   => $language,
					'candidates' => $candidates,
					'total'      => $total,
				)
			);

			return $result;
		}

		$now = Query::now();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom tables, no object cache to invalidate.
		$deactivated = $wpdb->query(
			$wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- the shared fragment supplies additional bound placeholders.
				"UPDATE %i a SET a.is_active = 0, a.updated_at = %s
				  WHERE a.lang = %s AND a.is_active = 1 AND (a.synced_at IS NULL OR a.synced_at < %s)
				    AND {$attribute_scope}", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- shared SQL fragment is fixed and its values remain prepared below.
				$attributes,
				$now,
				$language,
				$started_at,
				$relations,
				$categories,
				$language,
				$links,
				$relations,
				$categories,
				$language,
				$links
			)
		);

		$result['attributes'] = is_numeric( $deactivated ) ? (int) $deactivated : 0;

		// Retire relations only for mapped categories; the rest of the catalogue was not queried this run.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom tables, no object cache to invalidate.
		$stale_relations = $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i r
				   JOIN %i a ON a.entity_id = r.inpost_attribute_id
				   JOIN %i c ON c.entity_id = r.category_mapping_id
				    SET r.is_active = 0, r.updated_at = %s
				  WHERE a.lang = %s AND c.language = %s AND r.is_active = 1
				    AND EXISTS (SELECT 1 FROM %i l WHERE l.mapping_id = c.entity_id)
				    AND (r.synced_at IS NULL OR r.synced_at < %s)',
				$relations,
				$attributes,
				$categories,
				$now,
				$language,
				$language,
				$links,
				$started_at
			)
		);

		$result['relations'] = is_numeric( $stale_relations ) ? (int) $stale_relations : 0;

		return $result;
	}

	/**
	 * Counts for the status screen.
	 *
	 * @param string $language Language.
	 *
	 * @return array{attributes:int, active:int, relations:int, required:int, mapped:int, options:int}
	 */
	public function stats( string $language ): array {
		global $wpdb;

		$attributes = Schema::table( Schema::ATTRIBUTE );
		$relations  = Schema::table( Schema::CATEGORY_ATTRIBUTE );
		$dictionary = Schema::table( Schema::ATTRIBUTE_DICTIONARY );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to invalidate.
		$attribute_row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT COUNT(*) AS total, SUM(is_active = 1) AS active FROM %i WHERE lang = %s',
				$attributes,
				$language
			),
			ARRAY_A
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom tables, no object cache to invalidate.
		$relation_row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT COUNT(*) AS total,
				        SUM(r.required = 1) AS required,
				        SUM(r.shop_attribute_key IS NOT NULL AND r.shop_attribute_key <> \'\') AS mapped
				   FROM %i r
				   JOIN %i a ON a.entity_id = r.inpost_attribute_id
				  WHERE a.lang = %s AND r.is_active = 1',
				$relations,
				$attributes,
				$language
			),
			ARRAY_A
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to invalidate.
		$options = (int) $wpdb->get_var(
			$wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE lang = %s AND active = 1', $dictionary, $language )
		);

		return array(
			'attributes' => (int) ( $attribute_row['total'] ?? 0 ),
			'active'     => (int) ( $attribute_row['active'] ?? 0 ),
			'relations'  => (int) ( $relation_row['total'] ?? 0 ),
			'required'   => (int) ( $relation_row['required'] ?? 0 ),
			'mapped'     => (int) ( $relation_row['mapped'] ?? 0 ),
			'options'    => $options,
		);
	}
}
