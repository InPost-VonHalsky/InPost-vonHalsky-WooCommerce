<?php
/**
 * Draft offer creation (F07/F11).
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Offer;

use Inpost\VonHalsky\Config\Settings;
use Inpost\VonHalsky\Log\Logger;
use Inpost\VonHalsky\Mapping\AttributeMappingRepository;
use Inpost\VonHalsky\Mapping\CategoryLinkRepository;
use Inpost\VonHalsky\Mapping\CategoryTreeReader;
use Inpost\VonHalsky\Mapping\ShopAttributeProvider;
use Inpost\VonHalsky\Offer\Validation\Rules;

defined( 'ABSPATH' ) || exit;

/**
 * Builds a draft offer from a WooCommerce product.
 *
 * The product stays the source of truth: everything here is copied from it, and a resend re-copies. The offer
 * row exists to hold what WooCommerce has nowhere to put — the InPost category, GPSR data, post-sale policies —
 * plus a snapshot of price and stock so ProductHooks can tell what actually changed.
 *
 * Dimensions are the fiddly part. WooCommerce stores them in whatever unit the shop is configured for; InPost
 * wants millimetres and grams. Converting at creation rather than at send time means the stored row is already
 * in API units, so nothing downstream has to remember the conversion.
 */
final class OfferCreationService {

	/**
	 * InPost price.
	 *
	 * @var OfferPriceResolver
	 */
	private OfferPriceResolver $prices;

	/**
	 * Constructor.
	 *
	 * @param Settings                   $settings        Settings.
	 * @param OfferRepository            $offers          Offer repository.
	 * @param CategoryLinkRepository     $links           Category links.
	 * @param AttributeMappingRepository $attributes      Attribute mappings.
	 * @param ShopAttributeProvider      $shop_attributes Shop data sources.
	 * @param EanResolver                $ean             EAN lookup.
	 * @param Logger                     $logger          Logger.
	 * @param OfferPriceResolver|null    $prices          InPost price; built from the settings when omitted.
	 * @param ProductHintService|null    $hints           InPost catalogue hints (GOKINT-1144).
	 * @param HintApplyService|null      $hint_apply      Fills a draft from a hint.
	 * @param CategoryTreeReader|null    $reader          Category tree, to check a hint's category.
	 */
	public function __construct(
		private Settings $settings,
		private OfferRepository $offers,
		private CategoryLinkRepository $links,
		private AttributeMappingRepository $attributes,
		private ShopAttributeProvider $shop_attributes,
		private EanResolver $ean,
		private Logger $logger,
		?OfferPriceResolver $prices = null,
		private ?ProductHintService $hints = null,
		private ?HintApplyService $hint_apply = null,
		private ?CategoryTreeReader $reader = null
	) {
		$this->prices = $prices ?? new OfferPriceResolver( $settings );
	}

	/**
	 * Create a draft offer for a product.
	 *
	 * @param int         $product_id         Product id.
	 * @param string|null $inpost_category_id Category override; resolved from the mapping when omitted.
	 *
	 * @return array{ok:bool, offer_id:int, message:string}
	 */
	public function create_draft( int $product_id, ?string $inpost_category_id = null ): array {
		$product = wc_get_product( $product_id );

		if ( ! $product instanceof \WC_Product ) {
			return $this->result( false, 0, __( 'Nie znaleziono produktu.', 'inpost-vonhalsky' ) );
		}

		// A variable parent has no price or stock of its own; its variations are the sellable units.
		if ( $product->is_type( 'variable' ) ) {
			return $this->result(
				false,
				0,
				__( 'Produkt z wariantami nie może być ofertą — utwórz oferty dla poszczególnych wariantów.', 'inpost-vonhalsky' )
			);
		}

		$existing = $this->offers->find_by_product( $product_id );

		if ( array() !== $existing ) {
			return $this->result(
				false,
				(int) $existing[0]['entity_id'],
				__( 'Ten produkt ma już ofertę InPost.', 'inpost-vonhalsky' )
			);
		}

		$language = $this->settings->api_language();

		if ( null === $inpost_category_id ) {
			$candidates = $this->links->resolve_for_product( $product_id, $language );

			// The most specific mapping wins; resolve_for_product() already ordered them by term depth.
			$inpost_category_id = array() !== $candidates ? (string) $candidates[0]['inpost_category_id'] : '';
		}

		// GOKINT-1144: with productization on, the InPost catalogue may name the category of an unmapped product;
		// the product's shop category is then linked to it, so its other products are mapped too.
		$hint = array();

		if ( '' === $inpost_category_id && $this->productization() ) {
			$hint               = $this->first_hint( $product_id );
			$inpost_category_id = $this->map_from_hint( $product, $hint );
		}

		if ( '' === $inpost_category_id ) {
			return $this->result(
				false,
				0,
				__( 'Produkt nie ma zmapowanej kategorii InPost. Zmapuj jego kategorię sklepu i spróbuj ponownie.', 'inpost-vonhalsky' )
			);
		}

		$offer_id = $this->offers->create(
			array(
				'product_id'                 => $product_id,
				'organization_id'            => $this->settings->organization_id(),
				'is_draft'                   => 1,
				'language'                   => $language,
				'inpost_category_id'         => $inpost_category_id,
				'shipping_time'              => (int) $this->settings->get( Settings::SHIPPING_TIME, 0 ),
				'post_sale_return_policy'    => $this->settings->get_string( Settings::RETURN_POLICY ),
				'post_sale_complaint_policy' => $this->settings->get_string( Settings::COMPLAINT_POLICY ),
				// A stable external id lets InPost's side correlate the offer with our product even if our
				// local ids change (a restore from backup, a migration).
				'external_id'                => $this->external_id( $product ),
			)
		);

		if ( 0 === $offer_id ) {
			return $this->result( false, 0, __( 'Nie udało się utworzyć oferty.', 'inpost-vonhalsky' ) );
		}

		if ( ! $this->fill_from_product( $offer_id, $product, $inpost_category_id ) ) {
			$this->logger->error( 'Draft offer was created, but some product data could not be stored.', array( 'offer_id' => $offer_id ) );

			return $this->result(
				false,
				$offer_id,
				__( 'Utworzono ofertę roboczą, ale nie udało się zapisać wszystkich danych produktu. Otwórz ją i uzupełnij dane.', 'inpost-vonhalsky' )
			);
		}

		// GOKINT-1144: fill what the product leaves empty (brand, model, attributes) from the catalogue.
		if ( $this->productization() && null !== $this->hint_apply ) {
			$hint = array() !== $hint ? $hint : $this->first_hint( $product_id );

			if ( array() !== $hint ) {
				$this->hint_apply->apply( $offer_id, $hint, false );
			}
		}

		$this->logger->info(
			'Draft offer created.',
			array(
				'offer_id'   => $offer_id,
				'product_id' => $product_id,
				'category'   => $inpost_category_id,
			)
		);

		/**
		 * Fires after a draft offer is created from a product.
		 *
		 * @param int $offer_id   Offer id.
		 * @param int $product_id Product id.
		 */
		do_action( 'inpost_vh_draft_offer_created', $offer_id, $product_id );

		return $this->result( true, $offer_id, __( 'Utworzono ofertę roboczą.', 'inpost-vonhalsky' ) );
	}

	/**
	 * Whether drafts are filled from the InPost catalogue: the "hints from the InPost catalogue" setting is on,
	 * the plugin is connected, and the hint services are wired.
	 */
	public function productization(): bool {
		return null !== $this->hints
			&& $this->settings->get_bool( Settings::PRODUCTIZATION, true )
			&& $this->settings->is_configured();
	}

	/**
	 * The first catalogue hint for a product, or none (also when the API fails: a draft never depends on it).
	 *
	 * @param int $product_id Product id.
	 *
	 * @return array<string, mixed>
	 */
	private function first_hint( int $product_id ): array {
		if ( null === $this->hints ) {
			return array();
		}

		$found = $this->hints->for_product( $product_id );

		return $found['ok'] ? (array) ( $found['hints'][0] ?? array() ) : array();
	}

	/**
	 * Link the product's most specific shop category to the hint's InPost category.
	 *
	 * Only when the hint category is a synced, active leaf, and never for WooCommerce's default
	 * "Uncategorized", whose products have nothing in common.
	 *
	 * @param \WC_Product          $product Product.
	 * @param array<string, mixed> $hint    Hint.
	 *
	 * @return string The mapped InPost category, or '' when nothing was mapped.
	 */
	private function map_from_hint( \WC_Product $product, array $hint ): string {
		$category_id = (string) ( $hint['category_id'] ?? '' );

		if ( '' === $category_id ) {
			return '';
		}

		$reader = $this->reader ?? new CategoryTreeReader();
		$local  = $reader->find_by_inpost_id( $category_id, $this->settings->api_language() );

		if ( null === $local || 1 !== (int) ( $local['is_leaf'] ?? 0 ) || 1 !== (int) ( $local['is_active'] ?? 0 ) ) {
			return '';
		}

		$owner   = $product->is_type( 'variation' ) ? $product->get_parent_id() : $product->get_id();
		$terms   = wp_get_post_terms( $owner, 'product_cat', array( 'fields' => 'ids' ) );
		$default = (int) get_option( 'default_product_cat', 0 );
		$deepest = 0;
		$depth   = -1;

		foreach ( is_array( $terms ) ? $terms : array() as $term_id ) {
			$term_id = (int) $term_id;

			if ( $term_id === $default ) {
				continue;
			}

			$level = count( get_ancestors( $term_id, 'product_cat', 'taxonomy' ) );

			if ( $level > $depth ) {
				$deepest = $term_id;
				$depth   = $level;
			}
		}

		if ( 0 === $deepest ) {
			return '';
		}

		$mapping_id = (int) $local['entity_id'];
		$linked     = $this->links->term_ids_for( $mapping_id );

		if ( ! in_array( $deepest, $linked, true ) && false === $this->links->replace_links( $mapping_id, array_merge( $linked, array( $deepest ) ) ) ) {
			return '';
		}

		$this->logger->info(
			'Shop category mapped from an InPost catalogue hint.',
			array(
				'product_id'         => $product->get_id(),
				'term_id'            => $deepest,
				'inpost_category_id' => $category_id,
			)
		);

		return $category_id;
	}

	/**
	 * Create drafts for several products.
	 *
	 * @param int[] $product_ids Product ids.
	 *
	 * @return array{created:int, skipped:int, messages:array<int, string>}
	 */
	public function create_drafts( array $product_ids ): array {
		$created  = 0;
		$skipped  = 0;
		$messages = array();

		foreach ( array_unique( array_map( 'intval', $product_ids ) ) as $product_id ) {
			$result = $this->create_draft( $product_id );

			if ( $result['ok'] ) {
				++$created;
				continue;
			}

			++$skipped;
			$messages[ $product_id ] = $result['message'];
		}

		return array(
			'created'  => $created,
			'skipped'  => $skipped,
			'messages' => $messages,
		);
	}

	/**
	 * Copy product data into the offer's satellites.
	 *
	 * @param int         $offer_id           Offer id.
	 * @param \WC_Product $product            Product.
	 * @param string      $inpost_category_id Category id.
	 *
	 * @return bool Whether every local row was stored.
	 */
	public function fill_from_product( int $offer_id, \WC_Product $product, string $inpost_category_id ): bool {
		$saved = $this->offers->save_satellite(
			$offer_id,
			'product',
			array(
				'product_id'                  => $product->get_id(),
				'name'                        => Rules::clamp( $this->mapped_or( 'name', $product, $product->get_name() ), 255 ),
				'description'                 => $this->mapped_or( 'description', $product, self::description_of( $product ) ),
				'brand'                       => Rules::clamp( $this->resolve_brand( $product ), 255 ),
				'model'                       => Rules::clamp( $this->mapped_or( 'model', $product, '' ), 100 ),
				'sku'                         => Rules::clamp( $this->mapped_or( 'sku', $product, (string) $product->get_sku() ), 191 ),
				'ean'                         => Rules::clamp( $this->ean->resolve( $product ), 64 ),
				'super_model'                 => Rules::clamp( $this->mapped_or( 'super_model', $product, '' ), 100 ),
				'manufacturer_product_number' => Rules::clamp( $this->resolve_mpn( $product ), 100 ),
				'dimension_width'             => $this->to_millimetres( $this->mapped_or( 'width', $product, (string) $product->get_width() ) ),
				'dimension_height'            => $this->to_millimetres( $this->mapped_or( 'height', $product, (string) $product->get_height() ) ),
				'dimension_length'            => $this->to_millimetres( $this->mapped_or( 'length', $product, (string) $product->get_length() ) ),
				'dimension_weight'            => $this->to_grams( $this->mapped_or( 'weight', $product, (string) $product->get_weight() ) ),
			)
		);

		// The InPost price (GOKINT-1139); an existing manual price is kept as it is.
		$price = $this->prices->resolve( $product, $this->offers->price_row( $offer_id ) ?? array() );

		$saved = $this->offers->save_satellite(
			$offer_id,
			'price',
			array(
				'gross_price_amount'   => $price['amount'],
				'shop_price'           => $price['shop'],
				'gross_price_currency' => get_woocommerce_currency(),
				'tax_rate_info'        => TaxRateInfo::for_product( $product, $this->settings ),
			)
		) && $saved;

		$saved = $this->offers->save_satellite(
			$offer_id,
			'stock',
			array(
				'quantity' => $this->resolve_stock( $product ),
				'unit'     => $this->settings->get_string( Settings::DEFAULT_STOCK_UNIT, 'UNIT' ),
			)
		) && $saved;

		$saved            = $this->offers->save_satellite( $offer_id, 'manufacturer', $this->manufacturer_defaults() ) && $saved;
		$saved            = $this->offers->save_satellite( $offer_id, 'gpsr', $this->gpsr_defaults() ) && $saved;
		$attributes_saved = false !== $this->fill_attributes( $offer_id, $product, $inpost_category_id );

		return $saved && $attributes_saved;
	}

	/**
	 * Populate attribute values from the merchant's mapping.
	 *
	 * This is where F06's mapping work pays off: everything mapped is filled automatically, and only the gaps
	 * need a human.
	 *
	 * @param int         $offer_id           Offer id.
	 * @param \WC_Product $product            Product.
	 * @param string      $inpost_category_id Category id.
	 *
	 * @return int|false Attributes filled, or false on database error.
	 */
	public function fill_attributes( int $offer_id, \WC_Product $product, string $inpost_category_id ): int|false {
		$language    = $this->settings->api_language();
		$definitions = $this->attributes->for_category( $inpost_category_id, $language );

		if ( array() === $definitions ) {
			return 0;
		}

		$rows = $this->attributes->mapped_values( $definitions, $product );

		if ( array() === $rows ) {
			return 0;
		}

		// Copied from the product, so read from the product again on every send (GOKINT-1138).
		$rows = array_map(
			static fn( array $row ): array => $row + array( 'value_source' => AttributeMappingRepository::SOURCE_PRODUCT ),
			$rows
		);

		return $this->offers->replace_attributes( $offer_id, $inpost_category_id, $rows, $language );
	}

	/**
	 * A mapped field's value, falling back to WooCommerce's own.
	 *
	 * The global field map (F06's flat layer) overrides the native property when set, which is what lets a shop
	 * whose "model" lives in a custom attribute map it once instead of per offer.
	 *
	 * @param string      $field    Field key from Settings::mappable_fields().
	 * @param \WC_Product $product  Product.
	 * @param string      $fallback WooCommerce's own value.
	 */
	private function mapped_or( string $field, \WC_Product $product, string $fallback ): string {
		$source = $this->settings->field_source( $field );

		if ( '' === $source ) {
			return $fallback;
		}

		$value = $this->shop_attributes->read_single( $source, $product );

		return '' !== $value ? $value : $fallback;
	}

	/**
	 * The brand to use.
	 *
	 * @param \WC_Product $product Product or variation; a variation's brand terms live on its parent.
	 */
	private function resolve_brand( \WC_Product $product ): string {
		$mapped = $this->settings->field_source( 'brand' );

		if ( '' !== $mapped ) {
			$value = $this->shop_attributes->read_single( $mapped, $product );

			if ( '' !== $value ) {
				return $value;
			}
		}

		$parent_id = $product->is_type( 'variation' ) ? $product->get_parent_id() : 0;
		$owner     = $parent_id > 0 ? $parent_id : $product->get_id();

		// WooCommerce 9.6 added a core product_brand taxonomy; before that every plugin used its own.
		foreach ( array( 'product_brand', 'pwb-brand', 'yith_product_brand' ) as $taxonomy ) {
			if ( ! taxonomy_exists( $taxonomy ) ) {
				continue;
			}

			$terms = wp_get_post_terms( $owner, $taxonomy, array( 'fields' => 'names' ) );

			if ( ! is_wp_error( $terms ) && array() !== $terms ) {
				return (string) $terms[0];
			}
		}

		$brand = (string) $product->get_meta( '_brand', true );

		return '' === $brand && $parent_id > 0 ? (string) get_post_meta( $parent_id, '_brand', true ) : $brand;
	}

	/**
	 * The product description; a variation without its own uses its parent's.
	 *
	 * A variation's description is an optional extra WooCommerce shows next to the parent's, so it is usually
	 * empty - and an offer without a description would not pass validation.
	 *
	 * @param \WC_Product $product Product or variation.
	 */
	private static function description_of( \WC_Product $product ): string {
		$own = (string) $product->get_description();

		if ( '' !== trim( $own ) || ! $product->is_type( 'variation' ) ) {
			return $own;
		}

		$parent = wc_get_product( $product->get_parent_id() );

		return $parent instanceof \WC_Product ? (string) $parent->get_description() : '';
	}

	/**
	 * The manufacturer part number to use.
	 *
	 * @param \WC_Product $product Product.
	 */
	private function resolve_mpn( \WC_Product $product ): string {
		$mapped = $this->settings->field_source( 'mpn' );

		if ( '' !== $mapped ) {
			$value = $this->shop_attributes->read_single( $mapped, $product );

			if ( '' !== $value ) {
				return $value;
			}
		}

		return (string) $product->get_meta( '_mpn', true );
	}

	/**
	 * The stock quantity to record.
	 *
	 * @param \WC_Product $product Product.
	 */
	private function resolve_stock( \WC_Product $product ): int {
		if ( ! $product->managing_stock() ) {
			// InPost requires a quantity. Reporting zero for an in-stock product would list it as sold out, so
			// a configured nominal value stands in.
			return $product->is_in_stock()
				? max( 1, (int) $this->settings->get( Settings::DEFAULT_STOCK_QUANTITY, 1 ) )
				: 0;
		}

		return max( 0, (int) $product->get_stock_quantity() );
	}

	/**
	 * Convert a WooCommerce dimension to millimetres.
	 *
	 * @param mixed $value Dimension in the shop's configured unit.
	 */
	private function to_millimetres( mixed $value ): ?int {
		if ( '' === $value || null === $value || ! is_numeric( $value ) ) {
			return null;
		}

		$unit = strtolower( (string) get_option( 'woocommerce_dimension_unit', 'cm' ) );

		$factor = match ( $unit ) {
			'mm' => 1.0,
			'cm' => 10.0,
			'm'  => 1000.0,
			'in' => 25.4,
			'yd' => 914.4,
			default => 10.0,
		};

		return (int) round( (float) $value * $factor );
	}

	/**
	 * Convert a WooCommerce weight to grams.
	 *
	 * @param mixed $value Weight in the shop's configured unit.
	 */
	private function to_grams( mixed $value ): ?int {
		if ( '' === $value || null === $value || ! is_numeric( $value ) ) {
			return null;
		}

		$unit = strtolower( (string) get_option( 'woocommerce_weight_unit', 'kg' ) );

		$factor = match ( $unit ) {
			'g'   => 1.0,
			'kg'  => 1000.0,
			'lbs' => 453.59237,
			'oz'  => 28.349523125,
			default => 1000.0,
		};

		return (int) round( (float) $value * $factor );
	}

	/**
	 * A stable external id for a product.
	 *
	 * @param \WC_Product $product Product.
	 */
	private function external_id( \WC_Product $product ): string {
		$sku = (string) $product->get_sku();

		return Rules::clamp(
			'' !== $sku ? 'wc-' . $sku : 'wc-id-' . $product->get_id(),
			191
		);
	}

	/**
	 * Manufacturer defaults from settings.
	 *
	 * @return array<string, mixed>
	 */
	private function manufacturer_defaults(): array {
		return array(
			'name'                     => $this->settings->get_string( Settings::MANUFACTURER_NAME ),
			'address_street'           => $this->settings->get_string( Settings::MANUFACTURER_STREET ),
			'address_building_number'  => $this->settings->get_string( Settings::MANUFACTURER_BUILDING ),
			'address_apartment_number' => $this->settings->get_string( Settings::MANUFACTURER_APARTMENT ),
			'address_city'             => $this->settings->get_string( Settings::MANUFACTURER_CITY ),
			'address_postal_code'      => $this->settings->get_string( Settings::MANUFACTURER_POSTAL_CODE ),
			'address_country_code'     => strtoupper( $this->settings->get_string( Settings::MANUFACTURER_COUNTRY_CODE ) ),
			'phone'                    => $this->settings->get_string( Settings::MANUFACTURER_PHONE ),
			'email'                    => $this->settings->get_string( Settings::MANUFACTURER_EMAIL ),
			'website'                  => $this->settings->get_string( Settings::MANUFACTURER_WEBSITE ),
		);
	}

	/**
	 * GPSR defaults from settings.
	 *
	 * @return array<string, mixed>
	 */
	private function gpsr_defaults(): array {
		return array(
			'batch_number'          => $this->settings->get_string( Settings::GPSR_BATCH_NUMBER ),
			'ce_marking'            => (bool) $this->settings->get( Settings::GPSR_CE_MARKING, false ) ? 1 : 0,
			'safety_information'    => $this->settings->get_string( Settings::GPSR_SAFETY_INFORMATION ),
			'does_not_require_info' => (bool) $this->settings->get( Settings::GPSR_DOES_NOT_REQUIRE_INFO, false ) ? 1 : 0,
		);
	}

	/**
	 * Build a result.
	 *
	 * @param bool   $ok       Success.
	 * @param int    $offer_id Offer id.
	 * @param string $message  Message.
	 *
	 * @return array{ok:bool, offer_id:int, message:string}
	 */
	private function result( bool $ok, int $offer_id, string $message ): array {
		return array(
			'ok'       => $ok,
			'offer_id' => $offer_id,
			'message'  => $message,
		);
	}
}
