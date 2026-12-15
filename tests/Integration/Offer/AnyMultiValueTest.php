<?php
/**
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Tests\Integration\Offer;

use Inpost\VonHalsky\Admin\Screen\OfferFormScreen;
use Inpost\VonHalsky\Config\Settings;
use Inpost\VonHalsky\Db\Schema;
use Inpost\VonHalsky\Offer\OfferCreationService;
use Inpost\VonHalsky\Offer\OfferPayloadBuilder;
use Inpost\VonHalsky\Offer\OfferRepository;
use Inpost\VonHalsky\Plugin;

/**
 * The API defines expectedValue ANY as none, one or many values. "Cechy dodatkowe" in "Cukierki i draże"
 * is ANY, yet its dictionary rendered as a single select and a WooCommerce attribute with two values sent
 * only the first.
 */
final class AnyMultiValueTest extends \WP_UnitTestCase {

	private const CATEGORY  = 'cat-any-multi';
	private const ATTRIBUTE = 'attr-any-multi-uuid';
	private const TAXONOMY  = 'pa_cechy';

	private int $attribute_id;

	/**
	 * @var int[]
	 */
	private array $term_ids = array();

	public function setUp(): void {
		parent::setUp();

		global $wpdb;

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		// The attribute table row is rolled back after every test, the registered taxonomy is not.
		if ( taxonomy_exists( self::TAXONOMY ) ) {
			unregister_taxonomy( self::TAXONOMY );
		}
		$this->flush_attribute_cache();
		self::assertIsInt( wc_create_attribute( array( 'name' => 'Cechy', 'slug' => 'cechy' ) ) );
		register_taxonomy( self::TAXONOMY, array( 'product' ) );
		$this->flush_attribute_cache();

		$language = ( new Settings() )->api_language();

		$wpdb->insert(
			Schema::table( Schema::ATTRIBUTE ),
			array(
				'inpost_attribute_id' => self::ATTRIBUTE,
				'name'                => 'Cechy dodatkowe',
				'type'                => 'DICTIONARY',
				'lang'                => $language,
				'expected_value'      => 'ANY',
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
				'required'            => 0,
				'is_active'           => 1,
			)
		);

		foreach ( array( 'opt-gluten' => 'Bez glutenu', 'opt-lactose' => 'Bez laktozy', 'opt-sugar' => 'Bez cukru' ) as $option_id => $label ) {
			$wpdb->insert(
				Schema::table( Schema::ATTRIBUTE_DICTIONARY ),
				array(
					'attribute_entity_id'         => $this->attribute_id,
					'inpost_dictionary_option_id' => $option_id,
					'lang'                        => $language,
					'value'                       => $label,
					'active'                      => 1,
				)
			);
		}

		foreach ( array( 'Bez glutenu', 'Bez laktozy' ) as $name ) {
			$term = wp_insert_term( $name, self::TAXONOMY );
			self::assertIsArray( $term );
			$this->term_ids[] = (int) $term['term_id'];
		}
	}

	public function test_a_draft_stores_and_sends_every_mapped_value_of_an_any_attribute(): void {
		[ $offer, $product ] = $this->draft();

		self::assertSame( array( array( 'Bez glutenu', 'Bez laktozy' ) ), array_column( $offer['attributes'], 'values' ) );
		self::assertSame(
			array(
				array(
					'id'     => self::ATTRIBUTE,
					'values' => array( 'opt-gluten', 'opt-lactose' ),
				),
			),
			$this->container( OfferPayloadBuilder::class )->build( $offer, $product )['product']['attributes']
		);
	}

	public function test_an_any_dictionary_renders_as_a_multi_select(): void {
		[ $offer, $product ] = $this->draft();

		$screen = $this->container( OfferFormScreen::class );
		$method = new \ReflectionMethod( $screen, 'render_attributes' );
		$method->setAccessible( true );

		ob_start();
		$method->invoke( $screen, $offer, $product );
		$html = (string) ob_get_clean();

		self::assertMatchesRegularExpression( '/<select name="attributes\[' . self::ATTRIBUTE . '\]\[\]"[^>]*\bmultiple\b/', $html );
		preg_match_all( '/<option value="([^"]*)"\s+selected/', $html, $matches );
		self::assertSame( array( 'Bez glutenu', 'Bez laktozy' ), $matches[1] );
	}

	/**
	 * A draft, created through the bulk action's service, for a product carrying both terms.
	 *
	 * @return array{0: array<string, mixed>, 1: \WC_Product}
	 */
	private function draft(): array {
		$attribute = new \WC_Product_Attribute();
		$attribute->set_id( wc_attribute_taxonomy_id_by_name( self::TAXONOMY ) );
		$attribute->set_name( self::TAXONOMY );
		$attribute->set_options( $this->term_ids );
		$attribute->set_visible( true );

		$product = new \WC_Product_Simple();
		$product->set_name( 'Draże owocowe' );
		$product->set_regular_price( '10.00' );
		$product->set_attributes( array( $attribute ) );
		$product->save();

		$created = $this->container( OfferCreationService::class )->create_draft( $product->get_id(), self::CATEGORY );
		self::assertGreaterThan( 0, $created['offer_id'], $created['message'] );

		$offer = $this->container( OfferRepository::class )->load_aggregate( $created['offer_id'] );
		self::assertIsArray( $offer );

		return array( $offer, wc_get_product( $product->get_id() ) );
	}

	private function flush_attribute_cache(): void {
		delete_transient( 'wc_attribute_taxonomies' );
		\WC_Cache_Helper::invalidate_cache_group( 'woocommerce-attributes' );
	}

	/**
	 * @template T of object
	 *
	 * @param class-string<T> $id Service.
	 *
	 * @return T
	 */
	private function container( string $id ): object {
		return Plugin::instance()->container()->get( $id );
	}
}
