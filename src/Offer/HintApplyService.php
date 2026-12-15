<?php
/**
 * Fills an offer from an InPost catalogue hint (GOKINT-1144).
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Offer;

use Inpost\VonHalsky\Config\Settings;
use Inpost\VonHalsky\Log\Logger;
use Inpost\VonHalsky\Mapping\AttributeMappingRepository;
use Inpost\VonHalsky\Mapping\CategoryTreeReader;

defined( 'ABSPATH' ) || exit;

/**
 * Copies what the InPost catalogue knows about a product into an offer: brand, model, super model,
 * manufacturer number, dimensions, the category and the category attributes.
 *
 * Only empty fields are filled unless $overwrite. "Empty" for an attribute means the offer sends nothing for
 * it: neither a value set on the offer nor one from the product mapping. Attribute values are stored with
 * value_source "hint", so they win over the product like manual values and stay visible as their own source.
 *
 * The category is set when the offer has none. A different hint category is applied only with $overwrite,
 * through OfferCategoryChangeService, so values carry over and offers under review stay locked.
 */
final class HintApplyService {

	public const CATEGORY_KEPT    = 'kept';
	public const CATEGORY_SET     = 'set';
	public const CATEGORY_CHANGED = 'changed';
	public const CATEGORY_DIFFERS = 'differs';
	public const CATEGORY_MISSING = 'missing';

	/**
	 * Offer product fields a hint fills, hint key => offer_product column.
	 */
	private const FIELDS = array(
		'brand'                       => 'brand',
		'model'                       => 'model',
		'super_model'                 => 'super_model',
		'manufacturer_product_number' => 'manufacturer_product_number',
	);

	/**
	 * Hint dimension => offer_product column.
	 */
	private const DIMENSIONS = array(
		'width'  => 'dimension_width',
		'height' => 'dimension_height',
		'length' => 'dimension_length',
		'weight' => 'dimension_weight',
	);

	/**
	 * Constructor.
	 *
	 * @param Settings                        $settings        Settings.
	 * @param OfferRepository                 $offers          Offers.
	 * @param AttributeMappingRepository      $attributes      Attribute definitions.
	 * @param HintAttributeMapper             $mapper          Hint attributes -> category attributes.
	 * @param CategoryTreeReader              $reader          Category tree.
	 * @param Logger                          $logger          Logger.
	 * @param OfferCategoryChangeService|null $category_change Moves the offer when the hint category differs.
	 */
	public function __construct(
		private Settings $settings,
		private OfferRepository $offers,
		private AttributeMappingRepository $attributes,
		private HintAttributeMapper $mapper,
		private CategoryTreeReader $reader,
		private Logger $logger,
		private ?OfferCategoryChangeService $category_change = null
	) {}

	/**
	 * Apply a hint to an offer.
	 *
	 * @param int                  $offer_id  Offer id.
	 * @param array<string, mixed> $hint      Normalised hint (ProductHintNormalizer).
	 * @param bool                 $overwrite Replace values the offer already has.
	 *
	 * @return array{ok:bool, message:string, fields:array<int, string>, attributes:int, by_name:int, skipped:int, category:string, category_name:string}
	 */
	public function apply( int $offer_id, array $hint, bool $overwrite = false ): array {
		$offer = $this->offers->load_aggregate( $offer_id );

		if ( null === $offer ) {
			return $this->result( false, __( 'Nie znaleziono oferty.', 'inpost-vonhalsky' ) );
		}

		$category = $this->apply_category( $offer, (string) ( $hint['category_id'] ?? '' ), $overwrite );

		// The category may have moved: re-read the offer so attributes go to the current one.
		$offer  = $this->offers->load_aggregate( $offer_id ) ?? $offer;
		$fields = $this->apply_fields( $offer, $hint, $overwrite );
		$counts = $this->apply_attributes( $offer, (array) ( $hint['attributes'] ?? array() ), $overwrite );

		$changed = array() !== $fields || $counts['attributes'] > 0 || self::CATEGORY_CHANGED === $category['state'] || self::CATEGORY_SET === $category['state'];

		if ( $changed && '' !== trim( (string) ( $offer['inpost_offer_id'] ?? '' ) ) && empty( $offer['is_draft'] ) && empty( $offer['product_removed'] ) ) {
			$this->offers->flag_for_sync( array( $offer_id ) );
		}

		$this->logger->info(
			'Offer filled from an InPost catalogue hint.',
			array(
				'offer_id'        => $offer_id,
				'hint_product_id' => (string) ( $hint['product_id'] ?? '' ),
				'overwrite'       => $overwrite,
				'fields'          => $fields,
				'attributes'      => $counts['attributes'],
				'by_name'         => $counts['by_name'],
				'category'        => $category['state'],
			)
		);

		return array(
			'ok'            => true,
			'message'       => $this->summary( $fields, $counts, $category ),
			'fields'        => $fields,
			'attributes'    => $counts['attributes'],
			'by_name'       => $counts['by_name'],
			'skipped'       => $counts['skipped'],
			'category'      => $category['state'],
			'category_name' => $category['name'],
		);
	}

	/**
	 * Set or change the offer's category from the hint.
	 *
	 * @param array<string, mixed> $offer     Aggregate.
	 * @param string               $hint_cat  Hint category id.
	 * @param bool                 $overwrite Replace a different category.
	 *
	 * @return array{state:string, name:string}
	 */
	private function apply_category( array $offer, string $hint_cat, bool $overwrite ): array {
		$current = (string) ( $offer['inpost_category_id'] ?? '' );

		if ( '' === $hint_cat || $hint_cat === $current ) {
			return array(
				'state' => self::CATEGORY_KEPT,
				'name'  => '',
			);
		}

		$local = $this->reader->find_by_inpost_id( $hint_cat, $this->settings->api_language() );
		$name  = null !== $local ? (string) $local['name'] : '';

		if ( null === $local || 1 !== (int) ( $local['is_leaf'] ?? 0 ) || 1 !== (int) ( $local['is_active'] ?? 0 ) ) {
			return array(
				'state' => self::CATEGORY_MISSING,
				'name'  => $name,
			);
		}

		if ( '' === $current ) {
			$this->offers->save_local( (int) $offer['entity_id'], array( 'inpost_category_id' => $hint_cat ) );

			return array(
				'state' => self::CATEGORY_SET,
				'name'  => $name,
			);
		}

		if ( ! $overwrite || null === $this->category_change ) {
			return array(
				'state' => self::CATEGORY_DIFFERS,
				'name'  => $name,
			);
		}

		$moved = $this->category_change->apply( (int) $offer['entity_id'], $hint_cat );

		return array(
			'state' => $moved['ok'] ? self::CATEGORY_CHANGED : self::CATEGORY_DIFFERS,
			'name'  => $name,
		);
	}

	/**
	 * Fill product fields and dimensions.
	 *
	 * @param array<string, mixed> $offer     Aggregate.
	 * @param array<string, mixed> $hint      Hint.
	 * @param bool                 $overwrite Replace non-empty fields.
	 *
	 * @return array<int, string> Fields that were set.
	 */
	private function apply_fields( array $offer, array $hint, bool $overwrite ): array {
		$product = is_array( $offer['product'] ?? null ) ? $offer['product'] : array();
		$changes = array();

		foreach ( self::FIELDS as $key => $column ) {
			$value = trim( (string) ( $hint[ $key ] ?? '' ) );

			if ( '' === $value || ( ! $overwrite && '' !== trim( (string) ( $product[ $column ] ?? '' ) ) ) ) {
				continue;
			}

			$changes[ $column ] = $value;
		}

		foreach ( self::DIMENSIONS as $key => $column ) {
			$value = (int) ( ( (array) ( $hint['dimension'] ?? array() ) )[ $key ] ?? 0 );

			if ( $value <= 0 || ( ! $overwrite && (int) ( $product[ $column ] ?? 0 ) > 0 ) ) {
				continue;
			}

			$changes[ $column ] = $value;
		}

		if ( array() !== $changes ) {
			$this->offers->save_satellite( (int) $offer['entity_id'], 'product', $changes );
		}

		return array_keys( $changes );
	}

	/**
	 * Fill category attributes.
	 *
	 * @param array<string, mixed>             $offer           Aggregate.
	 * @param array<int, array<string, mixed>> $hint_attributes Hint attributes.
	 * @param bool                             $overwrite       Replace values the offer sends today.
	 *
	 * @return array{attributes:int, by_name:int, skipped:int}
	 */
	private function apply_attributes( array $offer, array $hint_attributes, bool $overwrite ): array {
		$counts   = array(
			'attributes' => 0,
			'by_name'    => 0,
			'skipped'    => 0,
		);
		$category = (string) ( $offer['inpost_category_id'] ?? '' );
		$mapped   = $this->mapper->map( $category, $hint_attributes );

		if ( array() === $mapped ) {
			return $counts;
		}

		$language    = $this->settings->api_language();
		$definitions = $this->attributes->for_category( $category, $language );
		$product     = wc_get_product( (int) ( $offer['product_id'] ?? 0 ) );
		$product     = $product instanceof \WC_Product ? $product : null;
		$offer_id    = (int) $offer['entity_id'];

		// What the offer sends today: values set on it, or from the product mapping.
		$filled = array();

		foreach ( $this->attributes->effective_values( (array) ( $offer['attributes'] ?? array() ), $definitions, $product ) as $row ) {
			$filled[ (string) $row['inpost_attribute_id'] ] = true;
		}

		$rows = array();

		foreach ( $this->offers->load_attributes( $offer_id ) as $row ) {
			if ( (string) ( $row['inpost_category_id'] ?? '' ) !== $category ) {
				continue;
			}

			$rows[ (string) $row['inpost_attribute_id'] ] = array(
				'inpost_attribute_id' => (string) $row['inpost_attribute_id'],
				'attribute_id'        => (int) $row['attribute_id'],
				'values'              => (array) $row['values'],
				'value_source'        => (string) ( $row['value_source'] ?? AttributeMappingRepository::SOURCE_MANUAL ),
			);
		}

		foreach ( $mapped as $attribute ) {
			$uuid = $attribute['inpost_attribute_id'];

			if ( ! $overwrite && isset( $filled[ $uuid ] ) ) {
				++$counts['skipped'];
				continue;
			}

			$rows[ $uuid ] = array(
				'inpost_attribute_id' => $uuid,
				'attribute_id'        => $attribute['attribute_id'],
				'values'              => $attribute['values'],
				'value_source'        => AttributeMappingRepository::SOURCE_HINT,
			);

			++$counts['attributes'];

			if ( HintAttributeMapper::BY_NAME === $attribute['matched_by'] ) {
				++$counts['by_name'];
			}
		}

		if ( $counts['attributes'] > 0 && false === $this->offers->replace_attributes( $offer_id, $category, array_values( $rows ), $language ) ) {
			$this->logger->error( 'Hint attributes could not be stored.', array( 'offer_id' => $offer_id ) );
			$counts['attributes'] = 0;
			$counts['by_name']    = 0;
		}

		return $counts;
	}

	/**
	 * One sentence for the merchant.
	 *
	 * @param array<int, string>                              $fields   Fields set.
	 * @param array{attributes:int, by_name:int, skipped:int} $counts   Attribute counts.
	 * @param array{state:string, name:string}                $category Category outcome.
	 */
	private function summary( array $fields, array $counts, array $category ): string {
		$parts = array(
			sprintf(
				/* translators: 1: attributes filled, 2: of which matched by name, 3: fields filled */
				__( 'Uzupełniono z katalogu InPost: %1$d atrybutów (w tym %2$d dopasowanych po nazwie) i %3$d pól produktu.', 'inpost-vonhalsky' ),
				$counts['attributes'],
				$counts['by_name'],
				count( $fields )
			),
		);

		if ( $counts['skipped'] > 0 ) {
			$parts[] = sprintf(
				/* translators: %d: attributes left as they were */
				__( 'Pominięto %d atrybutów, które oferta już ma (zaznacz „Nadpisz istniejące wartości”, aby je zastąpić).', 'inpost-vonhalsky' ),
				$counts['skipped']
			);
		}

		$parts[] = match ( $category['state'] ) {
			self::CATEGORY_SET     => sprintf( /* translators: %s: category */ __( 'Ustawiono kategorię „%s”.', 'inpost-vonhalsky' ), $category['name'] ),
			self::CATEGORY_CHANGED => sprintf( /* translators: %s: category */ __( 'Zmieniono kategorię na „%s”.', 'inpost-vonhalsky' ), $category['name'] ),
			self::CATEGORY_DIFFERS => sprintf( /* translators: %s: category */ __( 'Katalog InPost wskazuje inną kategorię („%s”); zaznacz „Nadpisz istniejące wartości”, aby ją ustawić.', 'inpost-vonhalsky' ), $category['name'] ),
			self::CATEGORY_MISSING => __( 'Kategorii z katalogu InPost nie ma w lokalnym drzewie — uruchom synchronizację kategorii.', 'inpost-vonhalsky' ),
			default                => '',
		};

		return trim( implode( ' ', array_filter( $parts ) ) );
	}

	/**
	 * An empty result.
	 *
	 * @param bool   $ok      Success.
	 * @param string $message Message.
	 *
	 * @return array{ok:bool, message:string, fields:array<int, string>, attributes:int, by_name:int, skipped:int, category:string, category_name:string}
	 */
	private function result( bool $ok, string $message ): array {
		return array(
			'ok'            => $ok,
			'message'       => $message,
			'fields'        => array(),
			'attributes'    => 0,
			'by_name'       => 0,
			'skipped'       => 0,
			'category'      => self::CATEGORY_KEPT,
			'category_name' => '',
		);
	}
}
