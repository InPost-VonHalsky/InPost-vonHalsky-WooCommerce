<?php
/**
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Tests\Integration\Offer;

use Inpost\VonHalsky\Config\Settings;
use Inpost\VonHalsky\Db\Schema;
use Inpost\VonHalsky\Log\Logger;
use Inpost\VonHalsky\Mapping\AttributeMappingRepository;
use Inpost\VonHalsky\Mapping\CategoryLinkRepository;
use Inpost\VonHalsky\Mapping\CategoryTreeReader;
use Inpost\VonHalsky\Mapping\ShopAttributeProvider;
use Inpost\VonHalsky\Offer\EanResolver;
use Inpost\VonHalsky\Offer\HintApplyService;
use Inpost\VonHalsky\Offer\HintAttributeMapper;
use Inpost\VonHalsky\Offer\HintCacheRepository;
use Inpost\VonHalsky\Offer\OfferCreationService;
use Inpost\VonHalsky\Offer\OfferRepository;
use Inpost\VonHalsky\Offer\ProductHintService;
use Inpost\VonHalsky\Plugin;
use Inpost\VonHalsky\Tests\Integration\Support\MockInpostApi;
use Inpost\VonHalsky\Tests\Support\ApiStackFactory;

/**
 * GOKINT-1144: drafts filled from the InPost catalogue - attributes matched by id, then by name; empty fields
 * only unless overwriting; answers cached; an unmapped shop category mapped from the hint.
 */
final class HintProductizationTest extends \WP_UnitTestCase {

	private const CATEGORY = 'cat-hint-target';
	private const EAN      = '5900048159997';

	private MockInpostApi $api;
	private OfferRepository $offers;
	private int $mapping_id;

	/**
	 * Local attribute ids by uuid.
	 *
	 * @var array<string, int>
	 */
	private array $attributes = array();

	public function setUp(): void {
		parent::setUp();

		global $wpdb;

		$this->api    = new MockInpostApi();
		$this->offers = $this->get( OfferRepository::class );

		$wpdb->insert(
			Schema::table( Schema::CATEGORY_MAPPING ),
			array(
				'inpost_category_id' => self::CATEGORY,
				'name'               => 'Kubki',
				'level'              => 1,
				'is_leaf'            => 1,
				'is_active'          => 1,
				'language'           => $this->language(),
			)
		);
		$this->mapping_id = (int) $wpdb->insert_id;

		// The category's own attributes...
		$this->attribute( 'cat-colour', 'Kolor', 'TEXT_VALUE', true, array( 'OPT-RED' => 'Czerwony' ) );
		$this->attribute( 'cat-capacity', 'Pojemność', 'NUMERIC', true );
		$this->attribute( 'cat-material', 'Materiał', 'TEXT_VALUE', true );
		// ...and "Kolor" defined in another category under another id, which is the one the hint names.
		$this->attribute( 'other-colour', 'Kolor', 'TEXT_VALUE', false );

		$this->get( AttributeMappingRepository::class )->flush_cache();
	}

	public function tearDown(): void {
		$this->api->uninstall();
		parent::tearDown();
	}

	public function test_attributes_match_by_id_then_by_name(): void {
		$mapped = $this->mapper()->map( self::CATEGORY, $this->hint()['attributes'] );

		self::assertSame(
			array(
				'cat-capacity' => array( 'values' => array( '350' ), 'by' => 'id' ),
				'cat-colour'   => array( 'values' => array( 'Czerwony' ), 'by' => 'name' ),
			),
			$this->by_uuid( $mapped )
		);
	}

	public function test_name_matching_can_be_switched_off(): void {
		$this->setting( Settings::HINT_ATTRIBUTE_BY_NAME, false );

		self::assertSame( array( 'cat-capacity' ), array_keys( $this->by_uuid( $this->mapper()->map( self::CATEGORY, $this->hint()['attributes'] ) ) ) );
	}

	public function test_non_numeric_value_of_a_numeric_attribute_is_left_out(): void {
		$mapped = $this->mapper()->map( self::CATEGORY, array( array( 'id' => 'cat-capacity', 'values' => array( 'duży' ) ) ) );

		self::assertSame( array(), $mapped );
	}

	public function test_apply_fills_only_empty_fields_and_keeps_manual_values(): void {
		$offer_id = $this->offer( array( 'brand' => 'Moja marka' ) );
		$this->offers->replace_attributes(
			$offer_id,
			self::CATEGORY,
			array(
				array(
					'inpost_attribute_id' => 'cat-capacity',
					'attribute_id'        => $this->attributes['cat-capacity'],
					'values'              => array( '500' ),
					'value_source'        => 'manual',
				),
			),
			$this->language()
		);

		$result = $this->apply()->apply( $offer_id, $this->hint(), false );

		$offer = $this->offers->load_aggregate( $offer_id );
		self::assertSame( 'Moja marka', $offer['product']['brand'], 'A brand the offer has stays.' );
		self::assertSame( 'MUG-350', $offer['product']['model'] );
		self::assertSame( 1, $result['attributes'] );
		self::assertSame( 1, $result['skipped'] );
		self::assertSame(
			array(
				'cat-capacity' => array( array( '500' ), 'manual' ),
				'cat-colour'   => array( array( 'Czerwony' ), 'hint' ),
			),
			$this->stored( $offer_id )
		);
	}

	public function test_overwrite_replaces_manual_values(): void {
		$offer_id = $this->offer( array( 'brand' => 'Moja marka' ) );

		$this->apply()->apply( $offer_id, $this->hint(), true );

		self::assertSame( 'Mugify', $this->offers->load_aggregate( $offer_id )['product']['brand'] );
	}

	public function test_same_ean_within_the_ttl_does_not_call_the_api_again(): void {
		$this->api->queue_json( 200, $this->response() );
		$this->api->install();

		$first  = $this->hints()->search( HintCacheRepository::TYPE_EAN, self::EAN );
		$second = $this->hints()->search( HintCacheRepository::TYPE_EAN, ' ' . self::EAN . ' ' );

		self::assertFalse( $first['cached'] );
		self::assertTrue( $second['cached'] );
		self::assertSame( $first['hints'], $second['hints'] );
		self::assertCount( 1, $this->api->requests() );
	}

	public function test_a_miss_is_cached_too(): void {
		$this->api->queue_json( 404, array( 'message' => 'No results found' ) );
		$this->api->install();

		$this->hints()->search( HintCacheRepository::TYPE_EAN, '5900048150000' );
		$again = $this->hints()->search( HintCacheRepository::TYPE_EAN, '5900048150000' );

		self::assertTrue( $again['ok'] );
		self::assertTrue( $again['cached'] );
		self::assertSame( array(), $again['hints'] );
		self::assertCount( 1, $this->api->requests() );
	}

	public function test_draft_of_an_unmapped_product_is_mapped_and_filled_from_the_catalogue(): void {
		$this->api->queue_json( 200, $this->response() );
		$this->api->install();
		$term    = wp_insert_term( 'Test VH kubki z podpowiedzi', 'product_cat' );
		$product = $this->product( (int) $term['term_id'] );

		$created = $this->creator()->create_draft( $product->get_id() );

		self::assertTrue( $created['ok'], $created['message'] );
		self::assertContains( (int) $term['term_id'], ( new CategoryLinkRepository() )->term_ids_for( $this->mapping_id ) );
		$offer = $this->offers->load_aggregate( $created['offer_id'] );
		self::assertSame( self::CATEGORY, $offer['inpost_category_id'] );
		self::assertSame( 'MUG-350', $offer['product']['model'] );
		self::assertArrayHasKey( 'cat-colour', $this->stored( $created['offer_id'] ) );
	}

	public function test_switched_off_productization_leaves_drafts_alone(): void {
		$this->setting( Settings::PRODUCTIZATION, false );
		$this->api->install();
		$term = wp_insert_term( 'Test VH kubki bez podpowiedzi', 'product_cat' );

		$created = $this->creator()->create_draft( $this->product( (int) $term['term_id'] )->get_id() );

		self::assertFalse( $created['ok'] );
		self::assertCount( 0, $this->api->requests(), 'No catalogue lookup when the setting is off.' );
	}

	/**
	 * A normalised hint: capacity under the category's own id, colour under another category's id.
	 *
	 * @return array<string, mixed>
	 */
	private function hint(): array {
		return array(
			'category_id'                 => self::CATEGORY,
			'product_name'                => 'Kubek 350 ml',
			'product_id'                  => 'hint-1',
			'brand'                       => 'Mugify',
			'model'                       => 'MUG-350',
			'super_model'                 => '',
			'manufacturer_product_number' => 'MP-1',
			'ean'                         => self::EAN,
			'attribute_count'             => 3,
			'attributes'                  => array(
				array( 'id' => 'cat-capacity', 'values' => array( '350' ) ),
				array( 'id' => 'other-colour', 'values' => array( 'czerwony' ) ),
				array( 'id' => 'unknown-attr', 'values' => array( 'x' ) ),
			),
			'dimension'                   => array( 'width' => 90 ),
		);
	}

	/**
	 * The hint endpoint's JSON for hint().
	 *
	 * @return array<string, mixed>
	 */
	private function response(): array {
		return array(
			'data' => array(
				array(
					'product' => array(
						'productId'                 => 'hint-1',
						'name'                      => 'Kubek 350 ml',
						'brand'                     => 'Mugify',
						'model'                     => 'MUG-350',
						'manufacturerProductNumber' => 'MP-1',
						'ean'                       => self::EAN,
						'categoryId'                => self::CATEGORY,
						'attributes'                => array(
							array( 'id' => 'cat-capacity', 'lang' => 'pl', 'values' => array( '350' ) ),
							array( 'id' => 'other-colour', 'lang' => 'pl', 'values' => array( 'czerwony' ) ),
						),
					),
				),
			),
		);
	}

	/**
	 * A draft in the target category.
	 *
	 * @param array<string, mixed> $product Offer product fields.
	 */
	private function offer( array $product ): int {
		$offer_id = $this->offers->create( array( 'product_id' => $this->product( 0 )->get_id() ) );
		$this->offers->save_local( $offer_id, array( 'inpost_category_id' => self::CATEGORY ) );
		$this->offers->save_satellite( $offer_id, 'product', array_merge( array( 'name' => 'Kubek' ), $product ) );

		return $offer_id;
	}

	/**
	 * A product with the test EAN, in a shop category.
	 *
	 * @param int $term_id Shop category, 0 for none.
	 */
	private function product( int $term_id ): \WC_Product {
		$product = new \WC_Product_Simple();
		$product->set_name( 'Kubek ceramiczny' );
		$product->set_regular_price( '19.99' );
		$product->update_meta_data( '_ean', self::EAN );
		if ( $term_id > 0 ) {
			$product->set_category_ids( array( $term_id ) );
		}
		$product->save();

		return $product;
	}

	/**
	 * Stored attribute rows: uuid => [values, source].
	 *
	 * @param int $offer_id Offer.
	 *
	 * @return array<string, array{0:array<int, string>, 1:string}>
	 */
	private function stored( int $offer_id ): array {
		$rows = array();
		foreach ( $this->offers->load_attributes( $offer_id ) as $row ) {
			$rows[ (string) $row['inpost_attribute_id'] ] = array( $row['values'], (string) $row['value_source'] );
		}
		ksort( $rows );

		return $rows;
	}

	/**
	 * Mapped attributes by uuid.
	 *
	 * @param array<int, array<string, mixed>> $mapped Mapper output.
	 *
	 * @return array<string, array{values:array<int, string>, by:string}>
	 */
	private function by_uuid( array $mapped ): array {
		$out = array();
		foreach ( $mapped as $row ) {
			$out[ $row['inpost_attribute_id'] ] = array(
				'values' => $row['values'],
				'by'     => $row['matched_by'],
			);
		}
		ksort( $out );

		return $out;
	}

	/**
	 * An attribute; linked to the target category when $in_category.
	 *
	 * @param string                $uuid        Attribute id.
	 * @param string                $name        Name.
	 * @param string                $type        Type.
	 * @param bool                  $in_category Part of the target category.
	 * @param array<string, string> $options     Dictionary options.
	 */
	private function attribute( string $uuid, string $name, string $type, bool $in_category, array $options = array() ): void {
		global $wpdb;

		$wpdb->insert(
			Schema::table( Schema::ATTRIBUTE ),
			array(
				'inpost_attribute_id' => $uuid,
				'name'                => $name,
				'type'                => $type,
				'lang'                => $this->language(),
				'expected_value'      => 'ONE',
				'description'         => '',
				'is_active'           => 1,
			)
		);
		$this->attributes[ $uuid ] = (int) $wpdb->insert_id;

		if ( $in_category ) {
			$wpdb->insert(
				Schema::table( Schema::CATEGORY_ATTRIBUTE ),
				array(
					'inpost_category_id'  => self::CATEGORY,
					'category_mapping_id' => $this->mapping_id,
					'inpost_attribute_id' => $this->attributes[ $uuid ],
					'shop_attribute_key'  => null,
					'required'            => 0,
					'is_active'           => 1,
				)
			);
		}

		foreach ( $options as $id => $label ) {
			$wpdb->insert(
				Schema::table( Schema::ATTRIBUTE_DICTIONARY ),
				array(
					'attribute_entity_id'         => $this->attributes[ $uuid ],
					'inpost_dictionary_option_id' => $id,
					'lang'                        => $this->language(),
					'value'                       => $label,
					'active'                      => 1,
				)
			);
		}
	}

	private function setting( string $key, mixed $value ): void {
		$options         = (array) get_option( Settings::OPTION, array() );
		$options[ $key ] = $value;
		update_option( Settings::OPTION, $options );
		$this->get( Settings::class )->flush();
	}

	private function mapper(): HintAttributeMapper {
		$settings = new Settings();

		return new HintAttributeMapper( $settings, $this->get( AttributeMappingRepository::class ), new Logger( $settings ) );
	}

	private function apply(): HintApplyService {
		$settings = new Settings();

		return new HintApplyService( $settings, $this->offers, $this->get( AttributeMappingRepository::class ), $this->mapper(), new CategoryTreeReader(), new Logger( $settings ) );
	}

	private function hints(): ProductHintService {
		$settings = new Settings();

		return new ProductHintService( $settings, ApiStackFactory::offers_service(), new CategoryTreeReader(), new EanResolver( $settings, new ShopAttributeProvider() ), new HintCacheRepository() );
	}

	private function creator(): OfferCreationService {
		$settings = new Settings();

		return new OfferCreationService(
			$settings,
			$this->offers,
			new CategoryLinkRepository(),
			$this->get( AttributeMappingRepository::class ),
			new ShopAttributeProvider(),
			new EanResolver( $settings, new ShopAttributeProvider() ),
			new Logger( $settings ),
			null,
			$this->hints(),
			$this->apply(),
			new CategoryTreeReader()
		);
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
