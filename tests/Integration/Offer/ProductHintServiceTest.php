<?php
/**
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Tests\Integration\Offer;

use Inpost\VonHalsky\Config\Settings;
use Inpost\VonHalsky\Mapping\CategoryTreeReader;
use Inpost\VonHalsky\Mapping\ShopAttributeProvider;
use Inpost\VonHalsky\Offer\EanResolver;
use Inpost\VonHalsky\Offer\ProductHintService;
use Inpost\VonHalsky\Tests\Integration\Support\MockInpostApi;
use Inpost\VonHalsky\Tests\Support\ApiStackFactory;

/**
 * "Suggest a category" against the real SDK chain with only the network mocked. The hint endpoint answers
 * 404 for an EAN its catalogue does not know; the merchant must read that, not a bare HTTP error. The EAN
 * comes from the same place offer creation takes it, so a mapped source is searched by EAN, not by name.
 */
final class ProductHintServiceTest extends \WP_UnitTestCase {

	private MockInpostApi $api;

	public function setUp(): void {
		parent::setUp();

		$this->api = new MockInpostApi();
	}

	public function tearDown(): void {
		$this->api->uninstall();
		unregister_taxonomy( 'pa_ean' );
		parent::tearDown();
	}

	private function service(): ProductHintService {
		$settings = new Settings();

		return new ProductHintService(
			$settings,
			ApiStackFactory::offers_service(),
			new CategoryTreeReader(),
			new EanResolver( $settings, new ShopAttributeProvider() )
		);
	}

	private function suggest_for_ean( string $ean ): array {
		$product = new \WC_Product_Simple();
		$product->set_name( 'Ostatnie zyczenie' );
		$product->update_meta_data( '_ean', $ean );
		$product->save();

		return $this->service()->suggest( $product->get_id() );
	}

	/**
	 * Query parameters of every hint request sent.
	 *
	 * @return array<int, array<string, string>>
	 */
	private function sent_queries(): array {
		return array_map(
			static function ( $request ): array {
				parse_str( $request->getUri()->getQuery(), $query );

				return $query;
			},
			$this->api->requests()
		);
	}

	private function set_name_fallback( mixed $value ): void {
		$options = (array) get_option( Settings::OPTION, array() );

		$options[ Settings::HINT_NAME_FALLBACK ] = $value;
		update_option( Settings::OPTION, $options );
	}

	public function test_ean_from_the_mapped_global_attribute_is_searched_by_ean(): void {
		$attribute_id = wc_create_attribute( array( 'name' => 'EAN', 'slug' => 'ean' ) );
		self::assertIsInt( $attribute_id );
		register_taxonomy( 'pa_ean', array( 'product' ) );

		$term = wp_insert_term( '5901234123457', 'pa_ean' );
		self::assertIsArray( $term );

		$attribute = new \WC_Product_Attribute();
		$attribute->set_id( $attribute_id );
		$attribute->set_name( 'pa_ean' );
		$attribute->set_options( array( (int) $term['term_id'] ) );
		$attribute->set_visible( true );

		$product = new \WC_Product_Simple();
		$product->set_name( 'Ostatnie zyczenie' );
		$product->set_attributes( array( $attribute ) );
		$product->save();

		update_option( Settings::FIELD_MAP_OPTION, array( 'ean' => ShopAttributeProvider::SOURCE_TAX . ':pa_ean' ) );
		$this->api->queue_json( 404, array( 'message' => 'Not Found' ) );
		$this->api->install();

		$this->service()->suggest( $product->get_id() );

		$queries = $this->sent_queries();
		self::assertCount( 1, $queries );
		self::assertSame( '5901234123457', $queries[0]['ean'] ?? null );
		self::assertArrayNotHasKey( 'name', $queries[0] );
	}

	public function test_variation_without_ean_is_searched_by_its_parents_decoded_name(): void {
		$size = new \WC_Product_Attribute();
		$size->set_name( 'Rozmiar' );
		$size->set_options( array( 'S', 'M' ) );
		$size->set_visible( true );
		$size->set_variation( true );

		$parent = new \WC_Product_Variable();
		$parent->set_name( 'Koszulka <b>Basic</b> &amp; Co' );
		$parent->set_attributes( array( $size ) );
		$parent->save();

		$variation = new \WC_Product_Variation();
		$variation->set_parent_id( $parent->get_id() );
		$variation->set_attributes( array( 'rozmiar' => 'S' ) );
		$variation->set_regular_price( '30.00' );
		$variation->save();

		$this->api->queue_json( 404, array( 'message' => 'Not Found' ) );
		$this->api->install();

		$this->service()->suggest( $variation->get_id() );

		$queries = $this->sent_queries();
		self::assertCount( 1, $queries );
		self::assertSame( 'Koszulka Basic & Co', $queries[0]['name'] ?? null );
		self::assertArrayNotHasKey( 'ean', $queries[0] );
	}

	/**
	 * @dataProvider disabled_fallback_provider
	 */
	public function test_no_ean_with_name_fallback_off_calls_nothing( mixed $disabled ): void {
		$product = new \WC_Product_Simple();
		$product->set_name( 'Ostatnie zyczenie' );
		$product->save();

		$this->api->install();
		$this->set_name_fallback( $disabled );

		$result = $this->service()->suggest( $product->get_id() );

		self::assertFalse( $result['available'] );
		self::assertSame( __( 'Brak EAN, a wyszukiwanie podpowiedzi po nazwie jest wyłączone.', 'inpost-vonhalsky' ), $result['message'] );
		self::assertSame( array(), $this->api->requests() );
	}

	/**
	 * Stored as a real bool by the settings screen, or as a string when patched through WP-CLI.
	 *
	 * @return array<string, array{0:mixed}>
	 */
	public static function disabled_fallback_provider(): array {
		return array(
			'settings screen' => array( false ),
			'wp-cli string'   => array( 'no' ),
		);
	}

	public function test_unknown_product_404_reads_as_no_suggestion(): void {
		$this->api->queue_json( 404, array( 'errorCode' => 'RESOURCE_NOT_FOUND', 'errorMessage' => 'No results found' ) );
		$this->api->install();

		$result = $this->suggest_for_ean( '9788375780635' );

		self::assertFalse( $result['available'] );
		self::assertSame( __( 'InPost nie zna tego produktu — brak podpowiedzi.', 'inpost-vonhalsky' ), $result['message'] );
	}

	public function test_other_api_error_is_still_reported_as_an_error(): void {
		$this->api->queue_json( 400, array( 'errorCode' => 'BAD_REQUEST', 'errorMessage' => 'Invalid EAN format' ) );
		$this->api->install();

		$result = $this->suggest_for_ean( '9788375780636' );

		self::assertFalse( $result['available'] );
		self::assertSame( 'Invalid EAN format', $result['message'] );
	}
}
