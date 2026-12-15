<?php
/**
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Tests\Integration\Mapping;

use Inpost\VonHalsky\Admin\Screen\AttributeMappingScreen;
use Inpost\VonHalsky\Config\Settings;
use Inpost\VonHalsky\Db\Schema;
use Inpost\VonHalsky\Db\Upgrader;
use Inpost\VonHalsky\Mapping\AttributeMappingRepository;
use Inpost\VonHalsky\Mapping\ShopAttributeProvider;
use Inpost\VonHalsky\Mapping\ValueMapRepository;
use Inpost\VonHalsky\Offer\OfferCreationService;
use Inpost\VonHalsky\Offer\OfferPayloadBuilder;
use Inpost\VonHalsky\Offer\OfferRepository;
use Inpost\VonHalsky\Offer\OfferValidator;
use Inpost\VonHalsky\Plugin;

/**
 * GOKINT-1138: shop values mapped to dictionary options, values without an option kept out of the payload,
 * and attribute values copied from the product following the product.
 */
final class DictionaryValueMapTest extends \WP_UnitTestCase {

	private const CATEGORY  = 'cat-value-map';
	private const ATTRIBUTE = 'attr-value-map-uuid';
	private const TAXONOMY  = 'pa_kolor_vm';

	private int $attribute_id;
	private int $relation_id;

	public function setUp(): void {
		parent::setUp();

		global $wpdb;

		if ( taxonomy_exists( self::TAXONOMY ) ) {
			unregister_taxonomy( self::TAXONOMY );
		}
		delete_transient( 'wc_attribute_taxonomies' );
		\WC_Cache_Helper::invalidate_cache_group( 'woocommerce-attributes' );
		self::assertIsInt( wc_create_attribute( array( 'name' => 'Kolor VM', 'slug' => 'kolor_vm' ) ) );
		register_taxonomy( self::TAXONOMY, array( 'product' ) );

		$wpdb->insert(
			Schema::table( Schema::ATTRIBUTE ),
			array(
				'inpost_attribute_id' => self::ATTRIBUTE,
				'name'                => 'Kolor',
				'type'                => 'DICTIONARY',
				'lang'                => $this->language(),
				'expected_value'      => 'ONE',
				'description'         => '',
				'is_active'           => 1,
			)
		);
		$this->attribute_id = (int) $wpdb->insert_id;

		$wpdb->insert(
			Schema::table( Schema::CATEGORY_ATTRIBUTE ),
			array(
				'inpost_category_id'  => self::CATEGORY,
				'category_mapping_id' => 1,
				'inpost_attribute_id' => $this->attribute_id,
				'shop_attribute_key'  => 'tax:' . self::TAXONOMY,
				'required'            => 1,
				'is_active'           => 1,
			)
		);
		$this->relation_id = (int) $wpdb->insert_id;

		foreach ( array( 'OPT-BLUE' => 'Niebieski', 'OPT-RED' => 'Czerwony' ) as $id => $label ) {
			$wpdb->insert(
				Schema::table( Schema::ATTRIBUTE_DICTIONARY ),
				array(
					'attribute_entity_id'         => $this->attribute_id,
					'inpost_dictionary_option_id' => $id,
					'lang'                        => $this->language(),
					'value'                       => $label,
					'active'                      => 1,
				)
			);
		}

		$this->get( AttributeMappingRepository::class )->flush_cache();
	}

	/**
	 * The ticket's acceptance case.
	 */
	public function test_value_mapped_by_the_merchant_is_sent_as_its_option(): void {
		$offer_id = $this->draft( $this->product( 'Granatowy' ) );
		$this->get( ValueMapRepository::class )->save( $this->attribute_id, array( 'Granatowy' => 'OPT-BLUE' ) );
		$this->get( AttributeMappingRepository::class )->flush_cache();

		self::assertSame( array( 'OPT-BLUE' ), $this->sent_values( $offer_id ) );
		self::assertNotContains( 'attribute_value_not_in_dictionary', $this->codes( $offer_id ) );
		self::assertNotContains( 'attribute_value_missing', $this->codes( $offer_id ) );
	}

	public function test_value_without_an_option_is_not_sent_and_blocks_a_required_attribute(): void {
		$offer_id = $this->draft( $this->product( 'Granatowy' ) );

		self::assertSame( array(), $this->sent_values( $offer_id ) );
		self::assertContains( 'attribute_value_not_in_dictionary', $this->codes( $offer_id, OfferValidator::ERROR ) );
	}

	public function test_value_without_an_option_only_warns_for_an_optional_attribute(): void {
		global $wpdb;

		$wpdb->update( Schema::table( Schema::CATEGORY_ATTRIBUTE ), array( 'required' => 0 ), array( 'entity_id' => $this->relation_id ) );
		$offer_id = $this->draft( $this->product( 'Granatowy' ) );

		self::assertNotContains( 'attribute_value_not_in_dictionary', $this->codes( $offer_id, OfferValidator::ERROR ) );
		self::assertContains( 'attribute_value_not_in_dictionary', $this->codes( $offer_id, OfferValidator::WARNING ) );
	}

	public function test_mapping_to_a_deactivated_option_no_longer_resolves(): void {
		global $wpdb;

		$offer_id = $this->draft( $this->product( 'Granatowy' ) );
		$this->get( ValueMapRepository::class )->save( $this->attribute_id, array( 'Granatowy' => 'OPT-BLUE' ) );
		$wpdb->update( Schema::table( Schema::ATTRIBUTE_DICTIONARY ), array( 'active' => 0 ), array( 'inpost_dictionary_option_id' => 'OPT-BLUE' ) );
		$this->get( AttributeMappingRepository::class )->flush_cache();

		self::assertSame( array(), $this->sent_values( $offer_id ) );
	}

	/**
	 * A value copied into the draft from the product follows later product changes.
	 */
	public function test_value_copied_from_the_product_follows_the_product(): void {
		$product  = $this->product( 'Niebieski' );
		$offer_id = $this->draft( $product );
		self::assertSame( 'product', $this->stored_source( $offer_id ) );

		wp_set_object_terms( $product->get_id(), array( 'Czerwony' ), self::TAXONOMY );

		self::assertSame( array( 'OPT-RED' ), $this->sent_values( $offer_id ) );
	}

	public function test_manual_value_wins_over_the_product(): void {
		$product  = $this->product( 'Niebieski' );
		$offer_id = $this->draft( $product );
		$this->get( OfferRepository::class )->replace_attributes(
			$offer_id,
			self::CATEGORY,
			array(
				array(
					'inpost_attribute_id' => self::ATTRIBUTE,
					'attribute_id'        => $this->attribute_id,
					'values'              => array( 'Czerwony' ),
					'value_source'        => 'manual',
				),
			),
			$this->language()
		);

		wp_set_object_terms( $product->get_id(), array( 'Niebieski' ), self::TAXONOMY );

		self::assertSame( array( 'OPT-RED' ), $this->sent_values( $offer_id ) );
	}

	public function test_migration_keeps_existing_values_as_manual(): void {
		$offer_id = $this->draft( $this->product( 'Niebieski' ) );
		self::assertSame( 'product', $this->stored_source( $offer_id ) );

		Upgrader::keep_stored_attribute_values();

		self::assertSame( 'manual', $this->stored_source( $offer_id ) );
		self::assertFalse( get_option( Settings::VALUE_MAP_OPTION ) );
	}

	public function test_shop_values_of_a_global_attribute_are_listed(): void {
		$this->product( 'Granatowy' );
		$this->product( 'Niebieski' );

		$list = ( new ShopAttributeProvider() )->distinct_values( 'tax:' . self::TAXONOMY );

		self::assertTrue( $list['listable'] );
		self::assertSame( array( 'Granatowy', 'Niebieski' ), $list['values'] );
		self::assertFalse( ( new ShopAttributeProvider() )->distinct_values( 'core:name' )['listable'] );
	}

	public function test_value_mapping_screen_lists_shop_values_with_their_state(): void {
		$this->product( 'Granatowy' );
		$this->product( 'Niebieski' );
		$this->get( ValueMapRepository::class )->save( $this->attribute_id, array( 'Bordowy' => 'OPT-RED' ) );
		$this->get( AttributeMappingRepository::class )->flush_cache();

		$screen = $this->get( AttributeMappingScreen::class );
		$method = new \ReflectionMethod( $screen, 'render_value_map' );
		$method->setAccessible( true );
		ob_start();
		$method->invoke( $screen, self::CATEGORY, $this->attribute_id );
		$html = (string) ob_get_clean();

		// Two fields per row: Granatowy, Niebieski, the mapped Bordowy, and three empty rows.
		self::assertSame( 12, substr_count( $html, 'name="value_map[' ) );
		self::assertMatchesRegularExpression( '/Granatowy<input[^>]+><\/td><td><span class="inpost-vh-pill inpost-vh-pill--error">/', $html );
		self::assertMatchesRegularExpression( '/Niebieski<input[^>]+><\/td><td><span class="inpost-vh-pill inpost-vh-pill--ok">/', $html );
		self::assertStringContainsString( "value=\"OPT-RED\"  selected='selected'", $html );
	}

	/**
	 * A draft of the product in the test category.
	 *
	 * @param \WC_Product $product Product.
	 */
	private function draft( \WC_Product $product ): int {
		$created = $this->get( OfferCreationService::class )->create_draft( $product->get_id(), self::CATEGORY );
		self::assertGreaterThan( 0, $created['offer_id'], $created['message'] );

		return $created['offer_id'];
	}

	/**
	 * A simple product with one colour term.
	 *
	 * @param string $colour Term name.
	 */
	private function product( string $colour ): \WC_Product {
		$product = new \WC_Product_Simple();
		$product->set_name( 'Kubek ' . $colour );
		$product->set_regular_price( '10.00' );
		$term = term_exists( $colour, self::TAXONOMY ) ?: wp_insert_term( $colour, self::TAXONOMY );

		$attribute = new \WC_Product_Attribute();
		$attribute->set_id( wc_attribute_taxonomy_id_by_name( self::TAXONOMY ) );
		$attribute->set_name( self::TAXONOMY );
		$attribute->set_options( array( (int) $term['term_id'] ) );
		$product->set_attributes( array( $attribute ) );
		$product->save();
		wp_set_object_terms( $product->get_id(), array( (int) $term['term_id'] ), self::TAXONOMY );

		return $product;
	}

	/**
	 * The values the payload carries for the test attribute.
	 *
	 * @param int $offer_id Offer id.
	 *
	 * @return string[]
	 */
	private function sent_values( int $offer_id ): array {
		$offer   = $this->get( OfferRepository::class )->load_aggregate( $offer_id );
		$payload = $this->get( OfferPayloadBuilder::class )->build( $offer, wc_get_product( (int) $offer['product_id'] ) );

		foreach ( (array) ( $payload['product']['attributes'] ?? array() ) as $attribute ) {
			if ( self::ATTRIBUTE === $attribute['id'] ) {
				return $attribute['values'];
			}
		}

		return array();
	}

	/**
	 * Validation codes for the offer.
	 *
	 * @param int         $offer_id Offer id.
	 * @param string|null $severity Only this severity.
	 *
	 * @return string[]
	 */
	private function codes( int $offer_id, ?string $severity = null ): array {
		$offer  = $this->get( OfferRepository::class )->load_aggregate( $offer_id );
		$issues = $this->get( OfferValidator::class )->validate( $offer, wc_get_product( (int) $offer['product_id'] ) );

		return array_values(
			array_map(
				static fn( array $i ): string => (string) $i['code'],
				array_filter( $issues, static fn( array $i ): bool => null === $severity || $severity === $i['severity'] )
			)
		);
	}

	private function stored_source( int $offer_id ): string {
		$rows = $this->get( OfferRepository::class )->load_attributes( $offer_id );
		self::assertCount( 1, $rows );

		return (string) $rows[0]['value_source'];
	}

	private function language(): string {
		return ( new Settings() )->api_language();
	}

	/**
	 * A service from the plugin's container.
	 *
	 * @template T of object
	 * @param class-string<T> $id Service id.
	 *
	 * @return T
	 */
	private function get( string $id ): object {
		return Plugin::instance()->container()->get( $id );
	}
}
