<?php
/**
 * Maps the attributes of an InPost catalogue hint onto an offer's category (GOKINT-1144).
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Offer;

use Inpost\VonHalsky\Config\Settings;
use Inpost\VonHalsky\Db\Schema;
use Inpost\VonHalsky\Log\Logger;
use Inpost\VonHalsky\Mapping\AttributeMappingRepository;
use Inpost\VonHalsky\Mapping\DictionaryValueMatcher;
use Inpost\VonHalsky\Sync\AttributeNormalizer;

defined( 'ABSPATH' ) || exit;

/**
 * Finds, for every attribute value of a hint, the attribute of the offer's category it belongs to.
 *
 * Two stages, as in the PrestaShop module: by attribute id, then - when the "hint attributes by name" setting
 * is on - by normalised name. The second stage is what makes hints useful at all: the InPost catalogue defines
 * the same attribute ("Kolor") separately in every category under its own id, and the hint endpoint often
 * returns an id from another category. The hint carries no attribute names, so the name is read from the
 * locally synced attribute table (inactive rows too: an old snapshot still names the attribute).
 *
 * Dictionary values are matched to the category's dictionary (DictionaryValueMatcher: merchant mapping,
 * label, id); a value with no option is left out. A non-numeric value for a numeric attribute is left out.
 */
final class HintAttributeMapper {

	public const BY_ID   = 'id';
	public const BY_NAME = 'name';

	private const NUMERIC_TYPES = array( 'NUMERIC', 'NUMERIC_FLOAT' );

	/**
	 * Constructor.
	 *
	 * @param Settings                   $settings   Settings.
	 * @param AttributeMappingRepository $attributes Attribute definitions and dictionaries.
	 * @param Logger                     $logger     Logger.
	 */
	public function __construct(
		private Settings $settings,
		private AttributeMappingRepository $attributes,
		private Logger $logger
	) {}

	/**
	 * Map hint attributes onto a category.
	 *
	 * @param string                                                  $inpost_category_id Offer's category.
	 * @param array<int, array{id:string, values:array<int, string>}> $hint_attributes    Hint attributes.
	 *
	 * @return array<int, array{inpost_attribute_id:string, attribute_id:int, name:string, values:array<int, string>, matched_by:string}>
	 */
	public function map( string $inpost_category_id, array $hint_attributes ): array {
		if ( '' === $inpost_category_id || array() === $hint_attributes ) {
			return array();
		}

		$language    = $this->settings->api_language();
		$definitions = $this->attributes->for_category( $inpost_category_id, $language );

		if ( array() === $definitions ) {
			return array();
		}

		$by_id   = array();
		$by_name = array();

		foreach ( $definitions as $definition ) {
			$by_id[ (string) $definition['inpost_attribute_id'] ]                           = $definition;
			$by_name[ DictionaryValueMatcher::normalize( (string) $definition['name'] ) ] ??= $definition;
		}

		$pending   = array();
		$unmatched = array();

		foreach ( $hint_attributes as $hint ) {
			$id     = (string) ( $hint['id'] ?? '' );
			$values = array_values( array_filter( array_map( 'strval', (array) ( $hint['values'] ?? array() ) ), static fn( string $v ): bool => '' !== trim( $v ) ) );

			if ( '' === $id || array() === $values ) {
				continue;
			}

			if ( isset( $by_id[ $id ] ) ) {
				$pending[] = array( $by_id[ $id ], $values, self::BY_ID );
			} else {
				$unmatched[ $id ] = $values;
			}
		}

		if ( array() !== $unmatched && $this->settings->get_bool( Settings::HINT_ATTRIBUTE_BY_NAME, true ) ) {
			foreach ( $this->names_of( array_keys( $unmatched ), $language ) as $id => $name ) {
				$definition = $by_name[ DictionaryValueMatcher::normalize( $name ) ] ?? null;

				if ( null !== $definition ) {
					$pending[] = array( $definition, $unmatched[ $id ], self::BY_NAME );
				}
			}
		}

		$mapped = array();
		$taken  = array();

		foreach ( $pending as [ $definition, $values, $how ] ) {
			$uuid = (string) $definition['inpost_attribute_id'];

			// The first source wins: an id match before a name match, then the hint's own order.
			if ( isset( $taken[ $uuid ] ) ) {
				continue;
			}

			$clean = $this->clean_values( $definition, $values, $language );

			if ( array() === $clean ) {
				continue;
			}

			$taken[ $uuid ] = true;
			$mapped[]       = array(
				'inpost_attribute_id' => $uuid,
				'attribute_id'        => (int) $definition['attribute_id'],
				'name'                => (string) $definition['name'],
				'values'              => $clean,
				'matched_by'          => $how,
			);
		}

		return $mapped;
	}

	/**
	 * Values the attribute accepts: dictionary options by label, numbers for numeric attributes, as many as
	 * the attribute takes.
	 *
	 * @param array<string, mixed> $definition Definition.
	 * @param array<int, string>   $values     Hint values.
	 * @param string               $language   Language.
	 *
	 * @return array<int, string>
	 */
	private function clean_values( array $definition, array $values, string $language ): array {
		$clean = array();

		foreach ( $values as $value ) {
			$value = trim( $value );

			if ( $definition['has_dictionary'] ) {
				$match = $this->attributes->match_value( (int) $definition['attribute_id'], $value, $language );

				if ( null === $match ) {
					$this->logger->info(
						'Hint value has no dictionary option; attribute skipped.',
						array(
							'attribute' => (string) $definition['name'],
							'value'     => $value,
						)
					);
					continue;
				}

				$value = $match['label'];
			} elseif ( in_array( strtoupper( (string) $definition['type'] ), self::NUMERIC_TYPES, true ) ) {
				$number = str_replace( ',', '.', $value );

				if ( ! is_numeric( $number ) ) {
					$this->logger->info(
						'Hint value is not a number for a numeric attribute; attribute skipped.',
						array(
							'attribute' => (string) $definition['name'],
							'value'     => $value,
						)
					);
					continue;
				}

				$value = $number;
			}

			$clean[] = $value;
		}

		$clean = array_values( array_unique( $clean ) );

		return AttributeNormalizer::is_multi( strtoupper( (string) $definition['expected_value'] ) )
			? $clean
			: array_slice( $clean, 0, 1 );
	}

	/**
	 * Local names of attribute ids.
	 *
	 * @param string[] $ids      InPost attribute ids.
	 * @param string   $language Language.
	 *
	 * @return array<string, string> id => name.
	 */
	private function names_of( array $ids, string $language ): array {
		global $wpdb;

		$ids = array_values( array_filter( array_map( 'strval', $ids ) ) );

		if ( array() === $ids ) {
			return array();
		}

		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%s' ) );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- custom table; {$placeholders} is one %s per id, all bound below.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT inpost_attribute_id, name FROM %i WHERE lang = %s AND inpost_attribute_id IN ({$placeholders})",
				array_merge( array( Schema::table( Schema::ATTRIBUTE ), $language ), $ids )
			),
			ARRAY_A
		);
		// phpcs:enable

		$names = array();

		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$names[ (string) $row['inpost_attribute_id'] ] = (string) $row['name'];
		}

		return $names;
	}
}
