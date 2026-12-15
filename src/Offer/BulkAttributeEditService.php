<?php
/**
 * Bulk attribute edit for many offers (GOKINT-1137).
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Offer;

use Inpost\VonHalsky\Config\Settings;
use Inpost\VonHalsky\Log\Logger;
use Inpost\VonHalsky\Mapping\AttributeMappingRepository;
use Inpost\VonHalsky\Mapping\CategoryTreeReader;
use Inpost\VonHalsky\Mapping\DictionaryValueMatcher;
use Inpost\VonHalsky\Mapping\ShopAttributeProvider;
use Inpost\VonHalsky\Sync\AttributeNormalizer;

defined( 'ABSPATH' ) || exit;

/**
 * Changes several InPost attributes on many offers at once.
 *
 * Offers may come from different InPost categories, and InPost defines the same attribute ("Kolor") in every
 * category under its own id. So an attribute is picked by its normalised name and type, and every offer gets
 * the definition of its own category; dictionary values are matched by label in each category.
 *
 * Operations per attribute:
 *   set      store the value as manual, so the product sync no longer overwrites it
 *   clear    store an empty manual value, so the product's value does not fill it again
 *   restore  drop the offer's own value: the attribute follows the product mapping again
 *   map      save a WooCommerce source in the mapping of every category concerned (other and future offers
 *            of those categories use it too) and let the selected offers follow it
 *
 * Offers under InPost review are skipped, as are offers whose product left the shop. Changed offers already
 * at InPost are flagged for the resync job, as after a save in the offer form.
 */
final class BulkAttributeEditService {

	public const OP_SET     = 'set';
	public const OP_CLEAR   = 'clear';
	public const OP_RESTORE = 'restore';
	public const OP_MAP     = 'map';
	public const OPERATIONS = array( self::OP_SET, self::OP_CLEAR, self::OP_RESTORE, self::OP_MAP );

	public const MAX_OFFERS  = 200;
	public const MAX_CHANGES = 20;

	public const RESULT_CHANGE = 'change';
	public const RESULT_SAME   = 'same';
	public const RESULT_SKIP   = 'skip';

	/**
	 * Category definitions keyed by name and type, read once per plan() or apply() call (the service is shared,
	 * so every entry point starts empty).
	 *
	 * @var array<string, array<string, array<string, mixed>>>
	 */
	private array $definitions_cache = array();

	/**
	 * Constructor.
	 *
	 * @param Settings                   $settings        Settings.
	 * @param OfferRepository            $offers          Offers.
	 * @param AttributeMappingRepository $attributes      Attribute definitions and mappings.
	 * @param ShopAttributeProvider      $shop_attributes Shop sources.
	 * @param Logger                     $logger          Logger.
	 */
	public function __construct(
		private Settings $settings,
		private OfferRepository $offers,
		private AttributeMappingRepository $attributes,
		private ShopAttributeProvider $shop_attributes,
		private Logger $logger
	) {}

	/**
	 * The attributes of the offers' categories, one entry per name and type.
	 *
	 * @param int[] $offer_ids Offer ids.
	 *
	 * @return array{offers:int, groups:array<string, array<string, mixed>>}
	 */
	public function collect( array $offer_ids ): array {
		$this->definitions_cache = array();
		$offers                  = $this->load( $offer_ids );
		$groups                  = array();
		$count                   = array();

		foreach ( $offers as $offer ) {
			$category = (string) ( $offer['inpost_category_id'] ?? '' );

			if ( '' === $category ) {
				continue;
			}

			$count[ $category ] = ( $count[ $category ] ?? 0 ) + 1;
		}

		foreach ( array_keys( $count ) as $category ) {
			foreach ( $this->definitions( $category ) as $key => $definition ) {
				$group = $groups[ $key ] ?? array(
					'key'        => $key,
					'name'       => (string) $definition['name'],
					'type'       => (string) $definition['type'],
					'multi'      => false,
					'required'   => false,
					'categories' => array(),
					'offers'     => 0,
					'options'    => array(),
					'sources'    => array(),
				);

				$group['multi']                   = $group['multi'] || AttributeNormalizer::is_multi( strtoupper( (string) $definition['expected_value'] ) );
				$group['required']                = $group['required'] || (bool) $definition['required'];
				$group['categories'][ $category ] = (int) $definition['relation_id'];
				$group['offers']                 += $count[ $category ];
				$group['sources'][]               = (string) $definition['shop_attribute_key'];

				foreach ( (array) $definition['dictionary'] as $option ) {
					$group['options'][ DictionaryValueMatcher::normalize( (string) $option['value'] ) ] = (string) $option['value'];
				}

				$groups[ $key ] = $group;
			}
		}

		foreach ( $groups as $key => $group ) {
			$sources                   = array_values( array_unique( $group['sources'] ) );
			$groups[ $key ]['source']  = 1 === count( $sources ) ? $sources[0] : null;
			$groups[ $key ]['options'] = array_values( $group['options'] );
			natcasesort( $groups[ $key ]['options'] );
			$groups[ $key ]['options'] = array_values( $groups[ $key ]['options'] );
			unset( $groups[ $key ]['sources'] );
		}

		uasort(
			$groups,
			static fn( array $a, array $b ): int => array( ! $a['required'], $a['name'] ) <=> array( ! $b['required'], $b['name'] )
		);

		return array(
			'offers' => count( $offers ),
			'groups' => $groups,
		);
	}

	/**
	 * What the changes would do, per offer and attribute.
	 *
	 * @param int[]                            $offer_ids Offer ids.
	 * @param array<int, array<string, mixed>> $changes   Each {key, op, values[], source}.
	 *
	 * @return array{rows:array<int, array<string, mixed>>, changes:int, mappings:array<int, array<string, string>>}
	 */
	public function plan( array $offer_ids, array $changes ): array {
		$this->definitions_cache = array();
		$changes                 = $this->clean_changes( $changes );
		$rows                    = array();
		$total                   = 0;
		$mappings                = array();
		$collect                 = $this->collect( $offer_ids );

		foreach ( $changes as $change ) {
			$group = $collect['groups'][ $change['key'] ] ?? null;

			if ( null === $group || self::OP_MAP !== $change['op'] ) {
				continue;
			}

			foreach ( $this->definitions_by_relation( $group ) as $category => $definition ) {
				if ( (string) $definition['shop_attribute_key'] !== $change['source'] ) {
					$node       = ( new CategoryTreeReader() )->find_by_inpost_id( (string) $category, $this->settings->api_language() );
					$mappings[] = array(
						'category'  => null !== $node && '' !== (string) $node['name'] ? (string) $node['name'] : (string) $category,
						'attribute' => (string) $definition['name'],
						'from'      => (string) $definition['shop_attribute_label'],
						'to'        => $this->shop_attributes->label_for( $change['source'] ),
					);
				}
			}
		}

		foreach ( $this->load( $offer_ids ) as $offer ) {
			foreach ( $changes as $change ) {
				$row = $this->plan_one( $offer, $change );

				// An offer whose category lacks the attribute has no definition to name it; the group does.
				if ( null === $row['definition'] && isset( $collect['groups'][ $change['key'] ]['name'] ) ) {
					$row['attribute'] = (string) $collect['groups'][ $change['key'] ]['name'];
				}

				$rows[] = $row;

				if ( self::RESULT_CHANGE === $row['result'] ) {
					++$total;
				}
			}
		}

		return array(
			'rows'     => $rows,
			'changes'  => $total,
			'mappings' => $mappings,
		);
	}

	/**
	 * Apply the changes.
	 *
	 * @param int[]                            $offer_ids Offer ids.
	 * @param array<int, array<string, mixed>> $changes   Each {key, op, values[], source}.
	 *
	 * @return array{changed:int, offers:int, skipped:int, mappings:int, flagged:int}
	 */
	public function apply( array $offer_ids, array $changes ): array {
		$this->definitions_cache = array();
		$changes                 = $this->clean_changes( $changes );
		$collect                 = $this->collect( $offer_ids );
		$language                = $this->settings->api_language();
		$mappings                = 0;

		// Mapping first: the offers then follow the new source.
		foreach ( $changes as $change ) {
			$group = $collect['groups'][ $change['key'] ] ?? null;

			if ( null === $group || self::OP_MAP !== $change['op'] ) {
				continue;
			}

			$set = array();

			foreach ( $this->definitions_by_relation( $group ) as $definition ) {
				if ( (string) $definition['shop_attribute_key'] !== $change['source'] ) {
					$set[ (int) $definition['relation_id'] ] = $change['source'];
				}
			}

			if ( array() !== $set ) {
				$mappings += (int) $this->attributes->set_mappings( $set )['saved'];
			}
		}

		$this->attributes->flush_cache();
		$this->definitions_cache = array();

		$changed = 0;
		$skipped = 0;
		$touched = array();
		$flagged = array();

		foreach ( $this->load( $offer_ids ) as $offer ) {
			$offer_id = (int) $offer['entity_id'];

			foreach ( $changes as $change ) {
				$row = $this->plan_one( $offer, $change );

				if ( self::RESULT_SKIP === $row['result'] ) {
					++$skipped;
					continue;
				}

				// "Same" still matters for restore and map: the offer's own value goes, so it follows the product.
				if ( self::RESULT_SAME === $row['result'] && in_array( $change['op'], array( self::OP_SET, self::OP_CLEAR ), true ) ) {
					continue;
				}

				$this->write( $offer, $row['definition'], $change['op'], $row['after'], $language );
				$touched[ $offer_id ] = true;

				if ( self::RESULT_CHANGE === $row['result'] ) {
					++$changed;

					$this->logger->info(
						'Bulk attribute edit changed an offer attribute.',
						array(
							'offer_id'  => $offer_id,
							'attribute' => (string) $row['attribute'],
							'operation' => $change['op'],
							'from'      => $row['before'],
							'to'        => $row['after'],
							'user_id'   => get_current_user_id(),
						)
					);

					if ( '' !== trim( (string) ( $offer['inpost_offer_id'] ?? '' ) ) && empty( $offer['is_draft'] ) ) {
						$flagged[ $offer_id ] = $offer_id;
					}
				}
			}
		}

		if ( array() !== $flagged ) {
			$this->offers->flag_for_sync( array_values( $flagged ) );
		}

		return array(
			'changed'  => $changed,
			'offers'   => count( $touched ),
			'skipped'  => $skipped,
			'mappings' => $mappings,
			'flagged'  => count( $flagged ),
		);
	}

	/**
	 * Changes as submitted, cleaned: known operation, known attribute key, at most MAX_CHANGES.
	 *
	 * @param array<int, array<string, mixed>> $changes Raw changes.
	 *
	 * @return array<int, array{key:string, op:string, values:string[], source:string}>
	 */
	public function clean_changes( array $changes ): array {
		$clean = array();

		foreach ( $changes as $change ) {
			$op  = (string) ( $change['op'] ?? '' );
			$key = (string) ( $change['key'] ?? '' );

			if ( '' === $key || ! in_array( $op, self::OPERATIONS, true ) ) {
				continue;
			}

			$values = array_values(
				array_filter(
					array_map( static fn( $v ): string => trim( (string) $v ), (array) ( $change['values'] ?? array() ) ),
					static fn( string $v ): bool => '' !== $v
				)
			);
			$source = (string) ( $change['source'] ?? '' );

			if ( ( self::OP_SET === $op && array() === $values ) || ( self::OP_MAP === $op && ! $this->shop_attributes->is_valid_key( $source ) ) ) {
				continue;
			}

			$clean[ $key ] = array(
				'key'    => $key,
				'op'     => $op,
				'values' => $values,
				'source' => $source,
			);
		}

		return array_slice( array_values( $clean ), 0, self::MAX_CHANGES );
	}

	/**
	 * Plan one change on one offer.
	 *
	 * @param array<string, mixed>                                         $offer  Aggregate.
	 * @param array{key:string, op:string, values:string[], source:string} $change Change.
	 *
	 * @return array<string, mixed> offer_id, offer, attribute, result, before[], after[], reason, definition.
	 */
	private function plan_one( array $offer, array $change ): array {
		$definition = $this->definitions( (string) ( $offer['inpost_category_id'] ?? '' ) )[ $change['key'] ] ?? null;
		$row        = array(
			'offer_id'   => (int) $offer['entity_id'],
			'offer'      => (string) ( $offer['product']['name'] ?? '' ),
			'attribute'  => null !== $definition ? (string) $definition['name'] : $change['key'],
			'result'     => self::RESULT_SKIP,
			'before'     => array(),
			'after'      => array(),
			'reason'     => '',
			'definition' => $definition,
		);

		if ( null === $definition ) {
			$row['reason'] = __( 'Kategoria oferty nie ma tego atrybutu.', 'inpost-vonhalsky' );

			return $row;
		}

		$review = OfferStatus::PENDING === strtoupper( (string) ( $offer['status'] ?? '' ) )
			&& array() === (array) ( $offer['inpost_rejection_reasons'] ?? array() )
			&& OfferStatus::VALIDATION_ERRORS !== (string) ( $offer['inpost_validation_status'] ?? '' );

		if ( $review ) {
			$row['reason'] = __( 'Oferta jest w trakcie weryfikacji InPost.', 'inpost-vonhalsky' );

			return $row;
		}

		if ( ! empty( $offer['product_removed'] ) ) {
			$row['reason'] = __( 'Produkt oferty został usunięty ze sklepu.', 'inpost-vonhalsky' );

			return $row;
		}

		$product  = wc_get_product( (int) ( $offer['product_id'] ?? 0 ) );
		$product  = $product instanceof \WC_Product ? $product : null;
		$language = $this->settings->api_language();
		$multi    = AttributeNormalizer::is_multi( strtoupper( (string) $definition['expected_value'] ) );

		foreach ( $this->attributes->effective_values( (array) ( $offer['attributes'] ?? array() ), array( $definition ), $product ) as $current ) {
			$row['before'] = array_values( array_map( 'strval', (array) $current['values'] ) );
		}

		switch ( $change['op'] ) {
			case self::OP_SET:
				$after = array();

				foreach ( $change['values'] as $value ) {
					if ( $definition['has_dictionary'] ) {
						$match = $this->attributes->match_value( (int) $definition['attribute_id'], $value, $language );

						if ( null === $match ) {
							$row['reason'] = sprintf(
								/* translators: %s: value */
								__( 'Wartość „%s” nie występuje w słowniku tej kategorii.', 'inpost-vonhalsky' ),
								$value
							);

							return $row;
						}

						$value = $match['label'];
					}

					$after[] = $value;
				}

				$row['after'] = $multi ? array_values( array_unique( $after ) ) : array_slice( $after, 0, 1 );
				break;

			case self::OP_CLEAR:
				$row['after'] = array();
				break;

			case self::OP_RESTORE:
				$row['after'] = null !== $product ? $this->product_values( $definition, $definition['shop_attribute_key'], $product ) : array();
				break;

			case self::OP_MAP:
				$row['after'] = null !== $product ? $this->product_values( $definition, $change['source'], $product ) : array();
				break;
		}

		$row['result'] = self::same( $row['before'], $row['after'] ) ? self::RESULT_SAME : self::RESULT_CHANGE;

		return $row;
	}

	/**
	 * Store the planned value.
	 *
	 * @param array<string, mixed> $offer      Aggregate.
	 * @param array<string, mixed> $definition Attribute definition in the offer's category.
	 * @param string               $op         Operation.
	 * @param string[]             $after      New values.
	 * @param string               $language   Language.
	 */
	private function write( array $offer, array $definition, string $op, array $after, string $language ): void {
		$offer_id = (int) $offer['entity_id'];
		$category = (string) $offer['inpost_category_id'];
		$uuid     = (string) $definition['inpost_attribute_id'];
		$rows     = array();

		foreach ( $this->offers->load_attributes( $offer_id ) as $row ) {
			if ( (string) ( $row['inpost_category_id'] ?? '' ) !== $category || (string) $row['inpost_attribute_id'] === $uuid ) {
				continue;
			}

			$rows[] = array(
				'inpost_attribute_id' => (string) $row['inpost_attribute_id'],
				'attribute_id'        => (int) $row['attribute_id'],
				'values'              => (array) $row['values'],
				'value_source'        => (string) ( $row['value_source'] ?? AttributeMappingRepository::SOURCE_MANUAL ),
			);
		}

		// Restore and map leave no row: the attribute is read from the product.
		if ( self::OP_SET === $op || self::OP_CLEAR === $op ) {
			$rows[] = array(
				'inpost_attribute_id' => $uuid,
				'attribute_id'        => (int) $definition['attribute_id'],
				'values'              => $after,
				'value_source'        => AttributeMappingRepository::SOURCE_MANUAL,
			);
		}

		if ( false === $this->offers->replace_attributes( $offer_id, $category, $rows, $language ) ) {
			$this->logger->error( 'Bulk attribute edit could not store an offer attribute.', array( 'offer_id' => $offer_id ) );
		}
	}

	/**
	 * The product's values from a source, shaped for the attribute.
	 *
	 * @param array<string, mixed> $definition Definition.
	 * @param string               $source     Shop source key.
	 * @param \WC_Product          $product    Product.
	 *
	 * @return string[]
	 */
	private function product_values( array $definition, string $source, \WC_Product $product ): array {
		$values = $this->attributes->mapped_values( array( array_merge( $definition, array( 'shop_attribute_key' => $source ) ) ), $product );

		return array() === $values ? array() : array_values( array_map( 'strval', $values[0]['values'] ) );
	}

	/**
	 * Definitions of one category, keyed by name and type.
	 *
	 * @param string $category Category.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function definitions( string $category ): array {
		if ( '' === $category ) {
			return array();
		}

		if ( ! isset( $this->definitions_cache[ $category ] ) ) {
			$keyed = array();

			foreach ( $this->attributes->for_category( $category, $this->settings->api_language() ) as $definition ) {
				$keyed[ OfferCategoryChangeService::key( $definition ) ] ??= $definition;
			}

			$this->definitions_cache[ $category ] = $keyed;
		}

		return $this->definitions_cache[ $category ];
	}

	/**
	 * The definition of a group's attribute in each of its categories.
	 *
	 * @param array<string, mixed> $group Group from collect().
	 *
	 * @return array<string, array<string, mixed>> category => definition.
	 */
	private function definitions_by_relation( array $group ): array {
		$out = array();

		foreach ( array_keys( (array) $group['categories'] ) as $category ) {
			$definition = $this->definitions( (string) $category )[ $group['key'] ] ?? null;

			if ( null !== $definition ) {
				$out[ (string) $category ] = $definition;
			}
		}

		return $out;
	}

	/**
	 * Offers, at most MAX_OFFERS.
	 *
	 * @param int[] $offer_ids Ids.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function load( array $offer_ids ): array {
		$offers = array();

		foreach ( array_slice( array_values( array_unique( array_map( 'intval', $offer_ids ) ) ), 0, self::MAX_OFFERS ) as $offer_id ) {
			$offer = $this->offers->load_aggregate( $offer_id );

			if ( null !== $offer ) {
				$offers[] = $offer;
			}
		}

		return $offers;
	}

	/**
	 * Whether two value lists are the same, ignoring order, case and spaces.
	 *
	 * @param string[] $a Values.
	 * @param string[] $b Values.
	 */
	public static function same( array $a, array $b ): bool {
		$a = array_map( array( DictionaryValueMatcher::class, 'normalize' ), $a );
		$b = array_map( array( DictionaryValueMatcher::class, 'normalize' ), $b );
		sort( $a );
		sort( $b );

		return $a === $b;
	}
}
