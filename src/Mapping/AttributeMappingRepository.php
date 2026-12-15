<?php
/**
 * Attribute mapping reads and writes (F06).
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Mapping;

use Inpost\VonHalsky\Db\Query;
use Inpost\VonHalsky\Db\Schema;
use Inpost\VonHalsky\Sync\AttributeNormalizer;

defined( 'ABSPATH' ) || exit;

/**
 * Reads the attributes a category requires, and stores which shop field feeds each one.
 *
 * The write path touches exactly one column — `shop_attribute_key` — because everything else on the row
 * belongs to the sync. See AttributeUpserter for the other half of that contract.
 *
 * Reads join the dictionary in a single grouped query rather than per attribute: a clothing category can
 * carry twenty attributes with fifty options each, and the offer form needs all of them to render its
 * selects.
 */
final class AttributeMappingRepository {

	/**
	 * Where a stored offer attribute value came from (offer_attributes.value_source, GOKINT-1138).
	 *
	 * Product: copied from the product mapping, recomputed from the product on every send. Manual: set by the
	 * merchant, wins over the product; an empty manual value clears the attribute. Hint: filled from the
	 * InPost catalogue, wins over the product like a manual value.
	 */
	public const SOURCE_PRODUCT = 'product';
	public const SOURCE_MANUAL  = 'manual';
	public const SOURCE_HINT    = 'hint';

	/**
	 * The merchant's value -> option mappings.
	 *
	 * @var ValueMapRepository
	 */
	private ValueMapRepository $value_map;

	/**
	 * Seconds a dictionary read stays cached. A queue runner can sync attributes and send offers in one
	 * process, so the cache must not last the whole process.
	 */
	private const OPTIONS_TTL = 30;

	/**
	 * Active dictionary options read recently, by "attribute id|language".
	 *
	 * @var array<string, array{at:int, options:array<int, array{option_id:string, value:string}>}>
	 */
	private array $options_cache = array();

	/**
	 * Constructor.
	 *
	 * @param ShopAttributeProvider   $shop_attributes Shop attribute sources.
	 * @param ValueMapRepository|null $value_map       Value -> option mappings; a fresh one when omitted.
	 */
	public function __construct( private ShopAttributeProvider $shop_attributes, ?ValueMapRepository $value_map = null ) {
		$this->value_map = $value_map ?? new ValueMapRepository();
	}

	/**
	 * Attributes for one InPost category, with dictionary options and current mapping.
	 *
	 * @param string $inpost_category_id InPost category id.
	 * @param string $language           Language.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function for_category( string $inpost_category_id, string $language ): array {
		global $wpdb;

		if ( '' === $inpost_category_id ) {
			return array();
		}

		$relations  = Schema::table( Schema::CATEGORY_ATTRIBUTE );
		$attributes = Schema::table( Schema::ATTRIBUTE );

		/*
		 * The join to the attribute table is what excludes the "no attributes" marker rows the attribute
		 * sync writes (inpost_attribute_id = 0): there is no attribute row with entity_id 0, so they drop
		 * out naturally.
		 */
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom tables, no object cache to invalidate.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT r.entity_id AS relation_id,
				        r.required,
				        r.shop_attribute_key,
				        r.category_mapping_id,
				        a.entity_id AS attribute_id,
				        a.inpost_attribute_id,
				        a.name,
				        a.type,
				        a.expected_value,
				        a.description
				   FROM %i r
				   JOIN %i a ON a.entity_id = r.inpost_attribute_id
				  WHERE r.inpost_category_id = %s
				    AND r.is_active = 1
				    AND a.lang = %s
				    AND a.is_active = 1
			   ORDER BY r.required DESC, a.name ASC',
				$relations,
				$attributes,
				$inpost_category_id,
				$language
			),
			ARRAY_A
		);

		if ( ! is_array( $rows ) || array() === $rows ) {
			return array();
		}

		$dictionaries = $this->dictionaries_for(
			array_map( static fn( array $r ): int => (int) $r['attribute_id'], $rows ),
			$language
		);

		return array_map(
			function ( array $row ) use ( $dictionaries ): array {
				$attribute_id = (int) $row['attribute_id'];
				$key          = (string) ( $row['shop_attribute_key'] ?? '' );

				return array(
					'relation_id'          => (int) $row['relation_id'],
					'attribute_id'         => $attribute_id,
					'inpost_attribute_id'  => (string) $row['inpost_attribute_id'],
					'name'                 => (string) $row['name'],
					'type'                 => (string) $row['type'],
					'expected_value'       => (string) $row['expected_value'],
					'description'          => (string) $row['description'],
					'required'             => 1 === (int) $row['required'],
					'shop_attribute_key'   => $key,
					'shop_attribute_label' => $this->shop_attributes->label_for( $key ),
					'is_mapped'            => '' !== $key,
					'dictionary'           => $dictionaries[ $attribute_id ] ?? array(),
					'has_dictionary'       => array() !== ( $dictionaries[ $attribute_id ] ?? array() ),
				);
			},
			$rows
		);
	}

	/**
	 * The product's value for every mapped attribute in a set of definitions.
	 *
	 * @param array<int, array<string, mixed>> $definitions Rows from for_category().
	 * @param \WC_Product                      $product     Product or variation.
	 *
	 * @return array<int, array{inpost_attribute_id:string, attribute_id:int, values:array<int, string>}>
	 */
	public function mapped_values( array $definitions, \WC_Product $product ): array {
		$rows = array();

		foreach ( $definitions as $definition ) {
			$key = (string) ( $definition['shop_attribute_key'] ?? '' );

			if ( '' === $key ) {
				continue;
			}

			$values = $this->shop_attributes->read( $key, $product );

			if ( array() === $values ) {
				continue;
			}

			// A single-valued attribute given several values would be rejected; take the first rather than
			// sending something the API refuses.
			if ( ! AttributeNormalizer::is_multi( strtoupper( (string) ( $definition['expected_value'] ?? '' ) ) ) ) {
				$values = array( $values[0] );
			}

			$rows[] = array(
				'inpost_attribute_id' => (string) $definition['inpost_attribute_id'],
				'attribute_id'        => (int) $definition['attribute_id'],
				'values'              => $values,
			);
		}

		return $rows;
	}

	/**
	 * The attribute rows an offer goes out with: its manual values, plus the product's mapped value for every
	 * other attribute.
	 *
	 * A draft stores its values once, when it is created. A mapping saved, or a product value changed, after
	 * that never reached the draft: on stage the validator then reported "mapped, but the product has no value"
	 * for a product that had one, and the payload went out without it. So a stored value only wins when the
	 * merchant set it (manual, hint); one copied from the product (value_source "product") is read from the
	 * product again. An empty manual value clears the attribute. A row without value_source counts as manual.
	 *
	 * @param array<int, array<string, mixed>> $stored      Stored rows (inpost_attribute_id, attribute_id, values).
	 * @param array<int, array<string, mixed>> $definitions Rows from for_category() for the offer's category.
	 * @param \WC_Product|null                 $product     Product; without one only the stored rows count.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function effective_values( array $stored, array $definitions, ?\WC_Product $product ): array {
		$rows = array();
		$have = array();

		// Values left from an earlier category of the offer must never go out (GOKINT-1136).
		$allowed = array();

		foreach ( $definitions as $definition ) {
			$allowed[ (string) $definition['inpost_attribute_id'] ] = true;
		}

		foreach ( $stored as $row ) {
			$id = (string) ( $row['inpost_attribute_id'] ?? '' );

			if ( array() !== $allowed && ! isset( $allowed[ $id ] ) ) {
				continue;
			}

			$source = (string) ( $row['value_source'] ?? self::SOURCE_MANUAL );
			$filled = array_filter( (array) ( $row['values'] ?? array() ), static fn( $v ): bool => '' !== trim( (string) $v ) );

			if ( '' === $id ) {
				continue;
			}

			if ( self::SOURCE_PRODUCT === $source && null !== $product ) {
				continue;
			}

			if ( array() === $filled ) {
				// Cleared on purpose: the product's value must not fill it again.
				if ( self::SOURCE_MANUAL === $source && array_key_exists( 'value_source', $row ) ) {
					$have[ $id ] = true;
				}

				continue;
			}

			$rows[]      = $row;
			$have[ $id ] = true;
		}

		if ( null === $product ) {
			return $rows;
		}

		foreach ( $this->mapped_values( $definitions, $product ) as $row ) {
			if ( ! isset( $have[ $row['inpost_attribute_id'] ] ) ) {
				$rows[] = $row;
			}
		}

		return $rows;
	}

	/**
	 * Required attributes for a category that have no mapping.
	 *
	 * Drives the "blocked" verdict in batch pre-validation (F11) and the offer form's warnings (F08).
	 *
	 * @param string $inpost_category_id InPost category id.
	 * @param string $language           Language.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function unmapped_required( string $inpost_category_id, string $language ): array {
		return array_values(
			array_filter(
				$this->for_category( $inpost_category_id, $language ),
				static fn( array $attribute ): bool => $attribute['required'] && ! $attribute['is_mapped']
			)
		);
	}

	/**
	 * Store the shop field for one relation.
	 *
	 * @param int    $relation_id        Relation row id.
	 * @param string $shop_attribute_key Shop attribute key, or '' to clear.
	 *
	 * @return bool Whether the row was written.
	 */
	public function set_mapping( int $relation_id, string $shop_attribute_key ): bool {
		global $wpdb;

		if ( $relation_id <= 0 ) {
			return false;
		}

		if ( ! $this->shop_attributes->is_valid_key( $shop_attribute_key ) ) {
			return false;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table.
		$updated = $wpdb->update(
			Schema::table( Schema::CATEGORY_ATTRIBUTE ),
			array(
				'shop_attribute_key' => '' === $shop_attribute_key ? null : $shop_attribute_key,
				'updated_at'         => Query::now(),
			),
			array( 'entity_id' => $relation_id ),
			array( '%s', '%s' ),
			array( '%d' )
		);

		return false !== $updated;
	}

	/**
	 * Store several mappings.
	 *
	 * @param array<int, string> $mappings relation_id => shop attribute key.
	 *
	 * @return array{saved:int, rejected:int}
	 */
	public function set_mappings( array $mappings ): array {
		$saved    = 0;
		$rejected = 0;

		foreach ( $mappings as $relation_id => $key ) {
			if ( $this->set_mapping( (int) $relation_id, (string) $key ) ) {
				++$saved;
			} else {
				++$rejected;
			}
		}

		return array(
			'saved'    => $saved,
			'rejected' => $rejected,
		);
	}

	/**
	 * Copy one category's mappings onto another.
	 *
	 * Categories share attributes heavily — every clothing leaf wants the same colour and size mapping — so
	 * without this the merchant re-enters the same choices dozens of times. Only fills gaps unless asked to
	 * overwrite, so a deliberate exception is not clobbered by a bulk copy.
	 *
	 * The same InPost attribute id matches first. InPost can also define a separate attribute per category under
	 * the same name (one category lists "Cechy dodatkowe" as ANY, another as NULL_OR_ONE, so they cannot share
	 * an id), so an attribute without an id match falls back to the same name and type, when exactly one mapped
	 * source attribute has it.
	 *
	 * @param string $from_category_id Source InPost category id.
	 * @param string $to_category_id   Target InPost category id.
	 * @param string $language         Language.
	 * @param bool   $overwrite        Replace existing mappings.
	 *
	 * @return array{copied:int, skipped:int}
	 */
	public function copy_mappings( string $from_category_id, string $to_category_id, string $language, bool $overwrite = false ): array {
		$source = $this->for_category( $from_category_id, $language );
		$target = $this->for_category( $to_category_id, $language );

		if ( array() === $source || array() === $target ) {
			return array(
				'copied'  => 0,
				'skipped' => 0,
			);
		}

		$by_attribute = array();
		$by_name      = array();
		$name_count   = array();
		foreach ( $source as $attribute ) {
			if ( ! $attribute['is_mapped'] ) {
				continue;
			}

			$by_attribute[ (string) $attribute['inpost_attribute_id'] ] = (string) $attribute['shop_attribute_key'];

			$name_key                = self::name_key( $attribute );
			$by_name[ $name_key ]    = (string) $attribute['shop_attribute_key'];
			$name_count[ $name_key ] = ( $name_count[ $name_key ] ?? 0 ) + 1;
		}

		$copied  = 0;
		$skipped = 0;

		foreach ( $target as $attribute ) {
			$id       = (string) $attribute['inpost_attribute_id'];
			$name_key = self::name_key( $attribute );

			if ( isset( $by_attribute[ $id ] ) ) {
				$key = $by_attribute[ $id ];
			} elseif ( 1 === ( $name_count[ $name_key ] ?? 0 ) ) {
				$key = $by_name[ $name_key ];
			} else {
				continue;
			}

			if ( $attribute['is_mapped'] && ! $overwrite ) {
				++$skipped;
				continue;
			}

			if ( $this->set_mapping( (int) $attribute['relation_id'], $key ) ) {
				++$copied;
			}
		}

		return array(
			'copied'  => $copied,
			'skipped' => $skipped,
		);
	}

	/**
	 * Name and type of an attribute, for matching the same attribute across categories.
	 *
	 * @param array<string, mixed> $attribute Attribute from for_category().
	 */
	private static function name_key( array $attribute ): string {
		return mb_strtolower( trim( (string) $attribute['name'] ) ) . '|' . strtoupper( (string) $attribute['type'] );
	}

	/**
	 * Resolve a dictionary value to its option id.
	 *
	 * The API expects option identifiers, while a WooCommerce term gives a human label, so this is the
	 * translation the send path depends on. The merchant's value mapping comes first, then the label, ignoring
	 * case and spaces ("Czerwony" and "czerwony " are the same colour), then the option id itself
	 * (DictionaryValueMatcher).
	 *
	 * @param int    $attribute_id Local attribute id.
	 * @param string $value        Human value.
	 * @param string $language     Language.
	 *
	 * @return string|null Option id, or null when no option matches.
	 */
	public function resolve_option_id( int $attribute_id, string $value, string $language ): ?string {
		$match = $this->match_value( $attribute_id, $value, $language );

		return null !== $match ? $match['option_id'] : null;
	}

	/**
	 * The dictionary option a value stands for, and how it was found (GOKINT-1138).
	 *
	 * @param int    $attribute_id Local attribute id.
	 * @param string $value        Shop or offer value.
	 * @param string $language     Language.
	 *
	 * @return array{option_id:string, label:string, how:string}|null Null when the attribute has no dictionary
	 *                                                                or no option matches.
	 */
	public function match_value( int $attribute_id, string $value, string $language ): ?array {
		if ( $attribute_id <= 0 || '' === trim( $value ) ) {
			return null;
		}

		$options = $this->options( $attribute_id, $language );

		if ( array() === $options ) {
			return null;
		}

		return DictionaryValueMatcher::match( $options, $value, $this->value_map->for_attribute( $attribute_id ) );
	}

	/**
	 * Active dictionary options of one attribute, cached for OPTIONS_TTL seconds.
	 *
	 * @param int    $attribute_id Local attribute id.
	 * @param string $language     Language.
	 *
	 * @return array<int, array{option_id:string, value:string}> Empty when the attribute has no dictionary.
	 */
	public function options( int $attribute_id, string $language ): array {
		$key = $attribute_id . '|' . $language;

		if ( ! isset( $this->options_cache[ $key ] ) || time() - $this->options_cache[ $key ]['at'] > self::OPTIONS_TTL ) {
			$this->options_cache[ $key ] = array(
				'at'      => time(),
				'options' => $this->dictionaries_for( array( $attribute_id ), $language )[ $attribute_id ] ?? array(),
			);
		}

		return $this->options_cache[ $key ]['options'];
	}

	/**
	 * Forget cached dictionary options and value mappings, e.g. after writing them.
	 */
	public function flush_cache(): void {
		$this->options_cache = array();
		$this->value_map->flush_cache();
	}

	/**
	 * Dictionary options for several attributes.
	 *
	 * @param int[]  $attribute_ids Local attribute ids.
	 * @param string $language      Language.
	 *
	 * @return array<int, array<int, array{option_id:string, value:string}>>
	 */
	public function dictionaries_for( array $attribute_ids, string $language ): array {
		global $wpdb;

		$ids = array_values( array_unique( array_filter( array_map( 'intval', $attribute_ids ) ) ) );

		if ( array() === $ids ) {
			return array();
		}

		$table   = Schema::table( Schema::ATTRIBUTE_DICTIONARY );
		$id_list = Query::id_list( $ids );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- custom table, no object cache to invalidate; {$id_list} is built by Query::id_list(), which absint()s every element.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT attribute_entity_id, inpost_dictionary_option_id, value
				   FROM %i
				  WHERE attribute_entity_id IN ({$id_list}) AND lang = %s AND active = 1
			   ORDER BY value ASC",
				$table,
				$language
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$grouped = array();

		foreach ( (array) $rows as $row ) {
			$grouped[ (int) $row['attribute_entity_id'] ][] = array(
				'option_id' => (string) $row['inpost_dictionary_option_id'],
				'value'     => (string) $row['value'],
			);
		}

		return $grouped;
	}

	/**
	 * Categories that have attributes, for the mapping screen's list.
	 *
	 * @param string               $language Language.
	 * @param array<string, mixed> $args     search, only_incomplete, per_page, page.
	 *
	 * @return array{rows:array<int, array<string, mixed>>, total:int}
	 */
	public function paginate_categories( string $language, array $args = array() ): array {
		global $wpdb;

		$relations  = Schema::table( Schema::CATEGORY_ATTRIBUTE );
		$attributes = Schema::table( Schema::ATTRIBUTE );
		$categories = Schema::table( Schema::CATEGORY_MAPPING );

		$per_page = max( 1, min( (int) ( $args['per_page'] ?? 20 ), 200 ) );
		$page     = max( 1, (int) ( $args['page'] ?? 1 ) );
		$offset   = ( $page - 1 ) * $per_page;
		$search   = trim( (string) ( $args['search'] ?? '' ) );
		$only_bad = ! empty( $args['only_incomplete'] );

		$where  = array( 'c.language = %s', 'c.is_active = 1', 'a.lang = %s', 'a.is_active = 1', 'r.is_active = 1' );
		$params = array( $language, $language );

		if ( '' !== $search ) {
			$where[]  = 'c.name LIKE %s';
			$params[] = '%' . $wpdb->esc_like( $search ) . '%';
		}

		$where_sql = implode( ' AND ', $where );

		// A category is incomplete when it has a required attribute with no mapping. Expressed as HAVING so
		// the same aggregate powers both the filter and the displayed counts.
		$having = $only_bad ? 'HAVING missing_required > 0' : '';

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- custom tables, no object cache to invalidate; {$where_sql} joins literal fragments that carry a %s placeholder for every request-derived value, all bound through $params, and {$having} is either empty or the literal clause built above; the placeholder-count sniff only counts the %i/%d it can see textually and cannot evaluate the spread $params.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT c.entity_id, c.inpost_category_id, c.name,
				        COUNT(r.entity_id) AS attribute_count,
				        SUM(r.required = 1) AS required_count,
				        SUM(r.required = 1 AND (r.shop_attribute_key IS NULL OR r.shop_attribute_key = '')) AS missing_required,
				        SUM(r.shop_attribute_key IS NOT NULL AND r.shop_attribute_key <> '') AS mapped_count
				   FROM %i r
				   JOIN %i a ON a.entity_id = r.inpost_attribute_id
				   JOIN %i c ON c.entity_id = r.category_mapping_id
				  WHERE {$where_sql}
			   GROUP BY c.entity_id
				  {$having}
			   ORDER BY missing_required DESC, c.name ASC
				  LIMIT %d OFFSET %d",
				$relations,
				$attributes,
				$categories,
				...array_merge( $params, array( $per_page, $offset ) )
			),
			ARRAY_A
		);

		// COUNT over a grouped-and-filtered set needs the subquery; counting the inner rows would report
		// relations rather than categories.
		$total = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM (
				    SELECT c.entity_id,
				           SUM(r.required = 1 AND (r.shop_attribute_key IS NULL OR r.shop_attribute_key = '')) AS missing_required
				      FROM %i r
				      JOIN %i a ON a.entity_id = r.inpost_attribute_id
				      JOIN %i c ON c.entity_id = r.category_mapping_id
				     WHERE {$where_sql}
				  GROUP BY c.entity_id
				    {$having}
				 ) AS grouped",
				$relations,
				$attributes,
				$categories,
				...$params
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

		return array(
			'rows'  => is_array( $rows ) ? $rows : array(),
			'total' => $total,
		);
	}
}
