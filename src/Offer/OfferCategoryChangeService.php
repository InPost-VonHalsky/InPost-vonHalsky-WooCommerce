<?php
/**
 * Moves an existing offer to another InPost category (GOKINT-1136).
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Offer;

use Inpost\VonHalsky\Config\Settings;
use Inpost\VonHalsky\Db\Transaction;
use Inpost\VonHalsky\Log\Logger;
use Inpost\VonHalsky\Mapping\AttributeMappingRepository;
use Inpost\VonHalsky\Mapping\CategoryLinkRepository;
use Inpost\VonHalsky\Mapping\CategoryTreeReader;
use Inpost\VonHalsky\Mapping\DictionaryValueMatcher;
use Inpost\VonHalsky\Sync\AttributeSyncService;

defined( 'ABSPATH' ) || exit;

/**
 * Changes the InPost category of an offer, with a preview of what happens to its attributes.
 *
 * InPost defines an attribute separately in every category, under its own id, so "Kolor" in one category is
 * a different attribute from "Kolor" in another. An attribute is carried over when the new category has the
 * same id, or else one with the same name and type; values set by the merchant move with it, and values
 * that come from the product are read from the product under the new category's mapping. Everything else is
 * dropped, so only the new category's attributes reach InPost.
 */
final class OfferCategoryChangeService {

	/**
	 * Constructor.
	 *
	 * @param Settings                   $settings   Settings.
	 * @param OfferRepository            $offers     Offers.
	 * @param AttributeMappingRepository $attributes Attribute definitions and mappings.
	 * @param CategoryTreeReader         $reader     Category tree.
	 * @param CategoryLinkRepository     $links      Shop category links.
	 * @param AttributeSyncService       $sync       Attribute sync, for a category not synced yet.
	 * @param Transaction                $transaction Transaction.
	 * @param Logger                     $logger     Logger.
	 */
	public function __construct(
		private Settings $settings,
		private OfferRepository $offers,
		private AttributeMappingRepository $attributes,
		private CategoryTreeReader $reader,
		private CategoryLinkRepository $links,
		private AttributeSyncService $sync,
		private Transaction $transaction,
		private Logger $logger
	) {}

	/**
	 * Why the offer's category cannot change now, or null when it can.
	 *
	 * An offer InPost is still reviewing keeps its category; one the review already rejected may move, which
	 * is often the fix (e.g. CATEGORY_INCORRECT).
	 *
	 * @param array<string, mixed> $offer Offer row.
	 */
	public function block_reason( array $offer ): ?string {
		if ( CommandDecision::STATUS_PENDING === (string) ( $offer['command_status'] ?? '' ) ) {
			return __( 'Oferta jest właśnie tworzona w InPost. Zmień kategorię, gdy InPost zakończy przetwarzanie.', 'inpost-vonhalsky' );
		}

		$rejected = array() !== (array) ( $offer['inpost_rejection_reasons'] ?? array() )
			|| OfferStatus::VALIDATION_ERRORS === (string) ( $offer['inpost_validation_status'] ?? '' );

		if ( OfferStatus::PENDING === strtoupper( (string) ( $offer['status'] ?? '' ) ) && ! $rejected ) {
			return __( 'Oferta jest w trakcie weryfikacji przez InPost. Kategorię można zmienić po zakończeniu weryfikacji albo gdy InPost ją odrzuci.', 'inpost-vonhalsky' );
		}

		return null;
	}

	/**
	 * What moving the offer would do to its attributes.
	 *
	 * @param int    $offer_id           Offer id.
	 * @param string $new_category_id    Target InPost category id.
	 *
	 * @return array<string, mixed> ok, message, and on success: category {id, name, path}, kept[], removed[],
	 *                              added[] (each {name, required, filled}), missing_required (names),
	 *                              siblings (other offers of the product's variations).
	 */
	public function preview( int $offer_id, string $new_category_id ): array {
		$offer = $this->offers->load_aggregate( $offer_id );

		if ( null === $offer ) {
			return $this->fail( __( 'Nie znaleziono oferty.', 'inpost-vonhalsky' ) );
		}

		$target = $this->target( $new_category_id );

		if ( is_string( $target ) ) {
			return $this->fail( $target );
		}

		$reason = $this->block_reason( $offer );

		if ( null !== $reason ) {
			return $this->fail( $reason );
		}

		$language = $this->settings->api_language();
		$old      = (string) ( $offer['inpost_category_id'] ?? '' );
		$product  = wc_get_product( (int) ( $offer['product_id'] ?? 0 ) );
		$product  = $product instanceof \WC_Product ? $product : null;
		$old_defs = '' !== $old ? $this->attributes->for_category( $old, $language ) : array();
		$new_defs = $this->new_definitions( $new_category_id, $language );
		$values   = $this->values_by_attribute( $offer, $old_defs, $product );
		$pairs    = self::pair( $old_defs, $new_defs );
		$filled   = array();

		if ( null !== $product ) {
			foreach ( $this->attributes->mapped_values( $new_defs, $product ) as $row ) {
				$filled[ $row['inpost_attribute_id'] ] = true;
			}
		}

		$kept    = array();
		$removed = array();

		foreach ( $old_defs as $definition ) {
			$id = (string) $definition['inpost_attribute_id'];

			if ( ! isset( $values[ $id ] ) ) {
				continue;
			}

			if ( isset( $pairs[ $id ] ) ) {
				$kept[]                        = array(
					'name'   => (string) $definition['name'],
					'values' => $values[ $id ],
				);
				$filled[ $pairs[ $id ]['id'] ] = true;
			} else {
				$removed[] = array(
					'name'   => (string) $definition['name'],
					'values' => $values[ $id ],
				);
			}
		}

		$added   = array();
		$missing = array();
		$paired  = array_column( $pairs, 'id' );

		foreach ( $new_defs as $definition ) {
			$id = (string) $definition['inpost_attribute_id'];

			if ( in_array( $id, $paired, true ) && isset( $filled[ $id ] ) ) {
				continue;
			}

			$added[] = array(
				'name'     => (string) $definition['name'],
				'required' => (bool) $definition['required'],
				'filled'   => isset( $filled[ $id ] ),
			);

			if ( $definition['required'] && ! isset( $filled[ $id ] ) ) {
				$missing[] = (string) $definition['name'];
			}
		}

		return array(
			'ok'               => true,
			'message'          => '',
			'category'         => array(
				'id'   => $new_category_id,
				'name' => (string) $target['name'],
				'path' => $this->reader->path( (int) $target['entity_id'] ),
			),
			'synced'           => array() !== $new_defs,
			'kept'             => $kept,
			'removed'          => $removed,
			'added'            => $added,
			'missing_required' => $missing,
			'siblings'         => count( $this->siblings( $offer ) ),
		);
	}

	/**
	 * Move the offer (and optionally the offers of the product's other variations) to the category.
	 *
	 * @param int    $offer_id        Offer id.
	 * @param string $new_category_id Target InPost category id.
	 * @param bool   $siblings        Also move the offers of the product's other variations.
	 * @param bool   $relink          Link the product's shop category to the new InPost category.
	 *
	 * @return array{ok:bool, message:string, moved:int[], skipped:array<int, string>}
	 */
	public function apply( int $offer_id, string $new_category_id, bool $siblings = false, bool $relink = false ): array {
		$offer  = $this->offers->load_aggregate( $offer_id );
		$target = $this->target( $new_category_id );

		if ( null === $offer || is_string( $target ) ) {
			return array(
				'ok'      => false,
				'message' => is_string( $target ) ? $target : __( 'Nie znaleziono oferty.', 'inpost-vonhalsky' ),
				'moved'   => array(),
				'skipped' => array(),
			);
		}

		$reason = $this->block_reason( $offer );

		if ( null !== $reason ) {
			return array(
				'ok'      => false,
				'message' => $reason,
				'moved'   => array(),
				'skipped' => array(),
			);
		}

		$language = $this->settings->api_language();
		$new_defs = $this->new_definitions( $new_category_id, $language );
		$targets  = array( $offer );
		$skipped  = array();

		if ( $siblings ) {
			foreach ( $this->siblings( $offer ) as $sibling ) {
				$why = $this->block_reason( $sibling );

				if ( null === $why ) {
					$targets[] = $sibling;
				} else {
					$skipped[ (int) $sibling['entity_id'] ] = $why;
				}
			}
		}

		try {
			$moved = $this->transaction->run(
				function () use ( $targets, $new_category_id, $new_defs, $language ): array {
					$moved = array();

					foreach ( $targets as $target_offer ) {
						$this->move( $target_offer, $new_category_id, $new_defs, $language );
						$moved[] = (int) $target_offer['entity_id'];
					}

					return $moved;
				}
			);
		} catch ( \RuntimeException $e ) {
			// All or nothing: a half-moved set of variation offers would split the product across categories.
			$this->logger->error(
				'Offer category change rolled back.',
				array(
					'offer_id' => $offer_id,
					'to'       => $new_category_id,
					'error'    => $e->getMessage(),
				)
			);
			$moved = array();
		}

		$moved = is_array( $moved ) ? $moved : array();

		if ( $relink ) {
			$this->relink( $offer, (int) $target['entity_id'] );
		}

		return array(
			'ok'      => array() !== $moved,
			'message' => array() !== $moved
				? sprintf(
					/* translators: 1: category name, 2: number of offers */
					_n( 'Przeniesiono %2$d ofertę do kategorii „%1$s”.', 'Przeniesiono %2$d oferty do kategorii „%1$s”.', count( $moved ), 'inpost-vonhalsky' ),
					(string) $target['name'],
					count( $moved )
				)
				: __( 'Nie udało się zmienić kategorii oferty.', 'inpost-vonhalsky' ),
			'moved'   => $moved,
			'skipped' => $skipped,
		);
	}

	/**
	 * Pair each old attribute with its counterpart in the new category: the same id, else the same normalised
	 * name and type.
	 *
	 * @param array<int, array<string, mixed>> $old_defs Old category's definitions.
	 * @param array<int, array<string, mixed>> $new_defs New category's definitions.
	 *
	 * @return array<string, array{id:string, attribute_id:int}> old attribute id => new attribute.
	 */
	public static function pair( array $old_defs, array $new_defs ): array {
		$by_id  = array();
		$by_key = array();

		foreach ( $new_defs as $definition ) {
			$entry = array(
				'id'           => (string) $definition['inpost_attribute_id'],
				'attribute_id' => (int) $definition['attribute_id'],
			);

			$by_id[ $entry['id'] ]                = $entry;
			$by_key[ self::key( $definition ) ] ??= $entry;
		}

		$pairs = array();

		foreach ( $old_defs as $definition ) {
			$id = (string) $definition['inpost_attribute_id'];

			if ( isset( $by_id[ $id ] ) ) {
				$pairs[ $id ] = $by_id[ $id ];
			} elseif ( isset( $by_key[ self::key( $definition ) ] ) ) {
				$pairs[ $id ] = $by_key[ self::key( $definition ) ];
			}
		}

		return $pairs;
	}

	/**
	 * The name-and-type key an attribute is recognised by across categories.
	 *
	 * @param array<string, mixed> $definition Definition.
	 */
	public static function key( array $definition ): string {
		return DictionaryValueMatcher::normalize( (string) ( $definition['name'] ?? '' ) ) . '|' . strtoupper( (string) ( $definition['type'] ?? '' ) );
	}

	/**
	 * Move one offer inside the transaction.
	 *
	 * @param array<string, mixed>             $offer           Offer aggregate or row.
	 * @param string                           $new_category_id Target category.
	 * @param array<int, array<string, mixed>> $new_defs        Target category's definitions.
	 * @param string                           $language        Language.
	 *
	 * @throws \RuntimeException When a write fails, so the transaction rolls back.
	 */
	private function move( array $offer, string $new_category_id, array $new_defs, string $language ): void {
		$offer_id = (int) $offer['entity_id'];
		$old      = (string) ( $offer['inpost_category_id'] ?? '' );

		if ( $old === $new_category_id ) {
			return;
		}

		$old_defs = '' !== $old ? $this->attributes->for_category( $old, $language ) : array();
		$pairs    = self::pair( $old_defs, $new_defs );
		$rows     = array();

		foreach ( $this->offers->load_attributes( $offer_id ) as $row ) {
			$id = (string) ( $row['inpost_attribute_id'] ?? '' );

			// Values from the product are read again under the new category's mapping; only values the
			// merchant set (or a hint filled) move.
			$row_category = (string) ( $row['inpost_category_id'] ?? '' );

			if ( $row_category !== $old || ! isset( $pairs[ $id ] ) || AttributeMappingRepository::SOURCE_PRODUCT === ( $row['value_source'] ?? '' ) ) {
				continue;
			}

			$rows[] = array(
				'inpost_attribute_id' => $pairs[ $id ]['id'],
				'attribute_id'        => $pairs[ $id ]['attribute_id'],
				'values'              => (array) $row['values'],
				'value_source'        => (string) ( $row['value_source'] ?? AttributeMappingRepository::SOURCE_MANUAL ),
			);
		}

		$saved = ( '' === $old || false !== $this->offers->replace_attributes( $offer_id, $old, array(), $language ) )
			&& false !== $this->offers->replace_attributes( $offer_id, $new_category_id, $rows, $language )
			&& $this->offers->save_local( $offer_id, array( 'inpost_category_id' => $new_category_id ) );

		if ( ! $saved ) {
			throw new \RuntimeException( 'Could not move the offer to the new category.' );
		}

		// An offer at InPost goes out again with the new category and its attributes.
		if ( '' !== trim( (string) ( $offer['inpost_offer_id'] ?? '' ) ) && empty( $offer['is_draft'] ) && empty( $offer['product_removed'] ) ) {
			$this->offers->flag_for_sync( array( $offer_id ) );
		}

		$this->logger->info(
			'Offer moved to another InPost category.',
			array(
				'offer_id' => $offer_id,
				'from'     => $old,
				'to'       => $new_category_id,
				'carried'  => count( $rows ),
				'user_id'  => get_current_user_id(),
			)
		);
	}

	/**
	 * Link the product's most specific shop category to the new InPost category, so other and future offers
	 * of that shop category land there too.
	 *
	 * @param array<string, mixed> $offer      Offer.
	 * @param int                  $mapping_id Target category's local id.
	 */
	private function relink( array $offer, int $mapping_id ): void {
		$product_id = (int) ( $offer['product_id'] ?? 0 );
		$owner      = 'product_variation' === get_post_type( $product_id ) ? (int) wp_get_post_parent_id( $product_id ) : $product_id;
		$terms      = $owner > 0 ? wp_get_post_terms( $owner, 'product_cat', array( 'fields' => 'ids' ) ) : array();

		if ( ! is_array( $terms ) || array() === $terms ) {
			return;
		}

		$deepest = 0;
		$depth   = -1;

		foreach ( $terms as $term_id ) {
			$level = count( get_ancestors( (int) $term_id, 'product_cat', 'taxonomy' ) );

			if ( $level > $depth ) {
				$deepest = (int) $term_id;
				$depth   = $level;
			}
		}

		$linked = $this->links->term_ids_for( $mapping_id );

		if ( in_array( $deepest, $linked, true ) ) {
			return;
		}

		$this->links->replace_links( $mapping_id, array_merge( $linked, array( $deepest ) ) );
		$this->logger->info(
			'Linked a shop category to an InPost category after an offer category change.',
			array(
				'term_id'    => $deepest,
				'mapping_id' => $mapping_id,
			)
		);
	}

	/**
	 * Values per old attribute: the ones the offer goes out with today.
	 *
	 * @param array<string, mixed>             $offer    Aggregate.
	 * @param array<int, array<string, mixed>> $old_defs Old category's definitions.
	 * @param \WC_Product|null                 $product  Product.
	 *
	 * @return array<string, string[]>
	 */
	private function values_by_attribute( array $offer, array $old_defs, ?\WC_Product $product ): array {
		$values = array();

		foreach ( $this->attributes->effective_values( (array) ( $offer['attributes'] ?? array() ), $old_defs, $product ) as $row ) {
			$filled = array_values( array_filter( array_map( 'strval', (array) ( $row['values'] ?? array() ) ), static fn( string $v ): bool => '' !== trim( $v ) ) );

			if ( array() !== $filled ) {
				$values[ (string) $row['inpost_attribute_id'] ] = $filled;
			}
		}

		return $values;
	}

	/**
	 * Definitions of the target category, fetched from InPost first when it has none yet.
	 *
	 * @param string $category_id Category.
	 * @param string $language    Language.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function new_definitions( string $category_id, string $language ): array {
		$definitions = $this->attributes->for_category( $category_id, $language );

		if ( array() === $definitions && $this->sync->sync_category( $category_id, $language ) ) {
			$this->attributes->flush_cache();
			$definitions = $this->attributes->for_category( $category_id, $language );
		}

		return $definitions;
	}

	/**
	 * The target category, or why it cannot be used.
	 *
	 * @param string $category_id Category.
	 *
	 * @return array<string, mixed>|string
	 */
	private function target( string $category_id ): array|string {
		$category = $this->reader->find_by_inpost_id( $category_id, $this->settings->api_language() );

		if ( null === $category || 1 !== (int) ( $category['is_active'] ?? 0 ) || 1 !== (int) ( $category['is_leaf'] ?? 0 ) ) {
			return __( 'Wybierz aktywną kategorię końcową InPost.', 'inpost-vonhalsky' );
		}

		return $category;
	}

	/**
	 * Offers of the other variations of the same variable product.
	 *
	 * @param array<string, mixed> $offer Offer.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function siblings( array $offer ): array {
		$product_id = (int) ( $offer['product_id'] ?? 0 );

		if ( 'product_variation' !== get_post_type( $product_id ) ) {
			return array();
		}

		$parent = wc_get_product( (int) wp_get_post_parent_id( $product_id ) );

		if ( ! $parent instanceof \WC_Product ) {
			return array();
		}

		$others = array_values( array_diff( array_map( 'intval', $parent->get_children() ), array( $product_id ) ) );

		return array_values(
			array_filter(
				array() === $others ? array() : $this->offers->find_by_products( $others ),
				static fn( array $sibling ): bool => (int) $sibling['entity_id'] !== (int) $offer['entity_id']
			)
		);
	}

	/**
	 * A failed preview.
	 *
	 * @param string $message Why.
	 *
	 * @return array{ok:false, message:string}
	 */
	private function fail( string $message ): array {
		return array(
			'ok'      => false,
			'message' => $message,
		);
	}
}
