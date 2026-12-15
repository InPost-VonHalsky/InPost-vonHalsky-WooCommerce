<?php
/**
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Tests\Integration\Admin;

use Inpost\VonHalsky\Admin\Screen\OfferFormScreen;
use Inpost\VonHalsky\Config\Settings;
use Inpost\VonHalsky\Db\Schema;
use Inpost\VonHalsky\Offer\OfferCreationService;
use Inpost\VonHalsky\Offer\OfferRepository;
use Inpost\VonHalsky\Plugin;

/**
 * A draft stores its attribute values once, when it is created. A mapping saved afterwards reached the
 * validator and the payload (effective_values()), but the offer form kept showing an empty "Zapach" for a
 * product whose global attribute held "Kwiatowy". Dictionary selects also compared case-sensitively and
 * said nothing when the product value is not a dictionary option.
 */
final class OfferFormAttributeValuesTest extends \WP_UnitTestCase {

	private const CATEGORY  = 'cat-form-values';
	private const ATTRIBUTE = 'attr-form-values-uuid';
	private const TAXONOMY  = 'pa_zapach';

	private int $attribute_id;
	private int $relation_id;
	private int $term_id;

	public function setUp(): void {
		parent::setUp();

		global $wpdb;

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		// The attribute table row is rolled back after every test, the registered taxonomy is not.
		if ( taxonomy_exists( self::TAXONOMY ) ) {
			unregister_taxonomy( self::TAXONOMY );
		}
		$this->flush_attribute_cache();
		self::assertIsInt( wc_create_attribute( array( 'name' => 'Zapach', 'slug' => 'zapach' ) ) );
		register_taxonomy( self::TAXONOMY, array( 'product' ) );
		$this->flush_attribute_cache();

		$term          = wp_insert_term( 'Kwiatowy', self::TAXONOMY );
		$this->term_id = is_array( $term ) ? (int) $term['term_id'] : 0;
		self::assertGreaterThan( 0, $this->term_id );

		$wpdb->insert(
			Schema::table( Schema::ATTRIBUTE ),
			array(
				'inpost_attribute_id' => self::ATTRIBUTE,
				'name'                => 'Zapach',
				'type'                => 'STRING',
				'lang'                => ( new Settings() )->api_language(),
				'expected_value'      => 'NULL_OR_ONE',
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
				'shop_attribute_key'  => null,
				'required'            => 0,
				'is_active'           => 1,
			)
		);
		$this->relation_id = (int) $wpdb->insert_id;
	}

	public function test_draft_created_before_the_mapping_shows_the_product_value(): void {
		$product = $this->product( array( $this->term_id ) );
		$created = $this->container( OfferCreationService::class )->create_draft( $product->get_id(), self::CATEGORY );
		self::assertGreaterThan( 0, $created['offer_id'], $created['message'] );
		self::assertSame( array(), $this->container( OfferRepository::class )->load_attributes( $created['offer_id'] ) );

		$this->map( 'tax:' . self::TAXONOMY );
		$html = $this->render( $created['offer_id'], $product );

		self::assertSame( 'Kwiatowy', $this->text_value( $html ) );
		self::assertStringContainsString( $this->from_product_note(), $html );
	}

	public function test_stored_value_wins_over_the_product_value(): void {
		$this->map( 'tax:' . self::TAXONOMY );
		$product  = $this->product( array( $this->term_id ) );
		$offer_id = $this->offer( $product, array( 'Cytrusowy' ) );

		$html = $this->render( $offer_id, $product );

		self::assertSame( 'Cytrusowy', $this->text_value( $html ) );
		self::assertStringNotContainsString( $this->from_product_note(), $html );
	}

	public function test_product_without_the_attribute_shows_an_empty_field(): void {
		$this->map( 'tax:' . self::TAXONOMY );
		$product = $this->product( array() );

		$html = $this->render( $this->offer( $product ), $product );

		self::assertSame( '', $this->text_value( $html ) );
		self::assertStringNotContainsString( $this->from_product_note(), $html );
	}

	public function test_dictionary_option_is_selected_regardless_of_case(): void {
		$this->map( 'tax:' . self::TAXONOMY );
		$this->dictionary( array( 'kwiatowy', 'Cytrusowy' ) );
		$product = $this->product( array( $this->term_id ) );

		$html = $this->render( $this->offer( $product ), $product );

		self::assertSame( array( 'kwiatowy' ), $this->selected_options( $html ) );
		self::assertStringContainsString( $this->from_product_note(), $html );
		self::assertStringNotContainsString( $this->not_in_dictionary_tail(), $html );
	}

	public function test_stored_option_id_selects_its_option(): void {
		$this->dictionary( array( 'Cytrusowy', 'Morski' ) );
		$product = $this->product( array() );

		$html = $this->render( $this->offer( $product, array( 'OPT-1' ) ), $product );

		self::assertSame( array( 'Morski' ), $this->selected_options( $html ) );
		self::assertStringNotContainsString( $this->not_in_dictionary_tail(), $html );
	}

	public function test_product_value_outside_the_dictionary_is_flagged(): void {
		$this->map( 'tax:' . self::TAXONOMY );
		$this->dictionary( array( 'Cytrusowy', 'Morski' ) );
		$product = $this->product( array( $this->term_id ) );

		$html = $this->render( $this->offer( $product ), $product );

		self::assertSame( array(), $this->selected_options( $html ) );
		self::assertStringContainsString( esc_html( sprintf( $this->not_in_dictionary(), 'Kwiatowy' ) ), $html );
		// Saving would not store it, so the form must not claim it would.
		self::assertStringNotContainsString( $this->from_product_note(), $html );
	}

	public function test_every_value_of_a_multi_valued_free_text_attribute_gets_a_field(): void {
		global $wpdb;

		$wpdb->update( Schema::table( Schema::ATTRIBUTE ), array( 'expected_value' => 'AT_LEAST_ONE' ), array( 'entity_id' => $this->attribute_id ) );
		$this->map( 'tax:' . self::TAXONOMY );
		$second  = wp_insert_term( 'Cytrusowy', self::TAXONOMY );
		$product = $this->product( array( $this->term_id, is_array( $second ) ? (int) $second['term_id'] : 0 ) );

		$html = $this->render( $this->offer( $product ), $product );

		preg_match_all( '/<input type="text" name="attributes\[' . self::ATTRIBUTE . '\]\[\]"[^>]*value="([^"]*)"/', $html, $matches );
		self::assertSame( array( 'Cytrusowy', 'Kwiatowy' ), $matches[1] );
	}

	/**
	 * The offer form's attribute section.
	 *
	 * @param int         $offer_id Offer id.
	 * @param \WC_Product $product  Product.
	 */
	private function render( int $offer_id, \WC_Product $product ): string {
		$offer = $this->container( OfferRepository::class )->load_aggregate( $offer_id );
		self::assertIsArray( $offer );

		$screen = $this->container( OfferFormScreen::class );
		$method = new \ReflectionMethod( $screen, 'render_attributes' );
		$method->setAccessible( true );

		ob_start();
		$method->invoke( $screen, $offer, wc_get_product( $product->get_id() ) );

		return (string) ob_get_clean();
	}

	private function text_value( string $html ): ?string {
		return 1 === preg_match( '/<input type="text" name="attributes\[' . self::ATTRIBUTE . '\]"[^>]*value="([^"]*)"/', $html, $match ) ? $match[1] : null;
	}

	/**
	 * The note's text before the field label, in the active locale, as rendered.
	 */
	private function from_product_note(): string {
		return esc_html( explode( '%s', __( 'Wartość pobrana z produktu (%s) i aktualizowana po jego zmianie. Zmień ją tutaj, aby ustawić wartość na stałe.', 'inpost-vonhalsky' ) )[0] );
	}

	private function not_in_dictionary(): string {
		return __( 'Wartość „%s” nie występuje w słowniku InPost dla tego atrybutu i nie zostanie wysłana. Wybierz opcję z listy albo zmapuj tę wartość w Mapowaniu atrybutów.', 'inpost-vonhalsky' );
	}

	/**
	 * The warning's text after the value, in the active locale, as rendered.
	 */
	private function not_in_dictionary_tail(): string {
		return esc_html( explode( '%s', $this->not_in_dictionary() )[1] );
	}

	/**
	 * @return string[]
	 */
	private function selected_options( string $html ): array {
		self::assertStringContainsString( '<select name="attributes[' . self::ATTRIBUTE . ']', $html );
		preg_match_all( '/<option value="([^"]*)"\s+selected/', $html, $matches );

		return $matches[1];
	}

	/**
	 * A draft for the product holding exactly the given stored values (none by default), whatever the
	 * mapping filled in when it was created.
	 *
	 * @param \WC_Product $product Product.
	 * @param string[]    $values  Stored values.
	 */
	private function offer( \WC_Product $product, array $values = array() ): int {
		$created = $this->container( OfferCreationService::class )->create_draft( $product->get_id(), self::CATEGORY );
		self::assertGreaterThan( 0, $created['offer_id'], $created['message'] );

		$rows = array() === $values ? array() : array(
			array(
				'inpost_attribute_id' => self::ATTRIBUTE,
				'attribute_id'        => $this->attribute_id,
				'values'              => $values,
			),
		);

		self::assertNotFalse(
			$this->container( OfferRepository::class )->replace_attributes( $created['offer_id'], self::CATEGORY, $rows, ( new Settings() )->api_language() )
		);

		return $created['offer_id'];
	}

	/**
	 * A simple product carrying the given pa_zapach terms.
	 *
	 * @param int[] $term_ids Terms.
	 */
	private function product( array $term_ids ): \WC_Product {
		$product = new \WC_Product_Simple();
		$product->set_name( 'Proszek' );
		$product->set_regular_price( '10.00' );

		if ( array() !== $term_ids ) {
			$attribute = new \WC_Product_Attribute();
			$attribute->set_id( wc_attribute_taxonomy_id_by_name( self::TAXONOMY ) );
			$attribute->set_name( self::TAXONOMY );
			$attribute->set_options( $term_ids );
			$attribute->set_visible( true );
			$product->set_attributes( array( $attribute ) );
		}

		$product->save();

		return $product;
	}

	/**
	 * Dictionary options OPT-0, OPT-1, ... for the attribute.
	 *
	 * @param string[] $values Option labels.
	 */
	private function dictionary( array $values ): void {
		global $wpdb;

		foreach ( $values as $index => $value ) {
			$wpdb->insert(
				Schema::table( Schema::ATTRIBUTE_DICTIONARY ),
				array(
					'attribute_entity_id'         => $this->attribute_id,
					'inpost_dictionary_option_id' => 'OPT-' . $index,
					'lang'                        => ( new Settings() )->api_language(),
					'value'                       => $value,
					'active'                      => 1,
				)
			);
		}
	}

	private function map( string $key ): void {
		global $wpdb;

		$wpdb->update( Schema::table( Schema::CATEGORY_ATTRIBUTE ), array( 'shop_attribute_key' => $key ), array( 'entity_id' => $this->relation_id ) );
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
