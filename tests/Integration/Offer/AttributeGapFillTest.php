<?php
/**
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Tests\Integration\Offer;

use Inpost\VonHalsky\Config\Settings;
use Inpost\VonHalsky\Db\Schema;
use Inpost\VonHalsky\Db\Transaction;
use Inpost\VonHalsky\Log\Logger;
use Inpost\VonHalsky\Mapping\AttributeMappingRepository;
use Inpost\VonHalsky\Mapping\ShopAttributeProvider;
use Inpost\VonHalsky\Offer\ImageCollector;
use Inpost\VonHalsky\Offer\OfferPayloadBuilder;
use Inpost\VonHalsky\Offer\OfferRepository;
use Inpost\VonHalsky\Offer\OfferValidator;

/**
 * A draft stores its attribute values when it is created. On stage, a required attribute mapped afterwards
 * was reported as "mapped, but the product has no value" for a product that had the value, and the payload
 * went out without it. The validator and the payload now read the same rows: stored values, plus the
 * product's mapped value for each attribute the draft lacks.
 */
final class AttributeGapFillTest extends \WP_UnitTestCase {

	private const CATEGORY  = 'cat-gap-fill';
	private const ATTRIBUTE = 'attr-gap-fill-uuid';

	private OfferRepository $offers;
	private OfferValidator $validator;
	private OfferPayloadBuilder $builder;
	private int $attribute_id;

	public function setUp(): void {
		parent::setUp();

		global $wpdb;

		$settings = new Settings();
		$mapping  = new AttributeMappingRepository( new ShopAttributeProvider() );
		$images   = new ImageCollector( $settings, new Logger( $settings ) );

		$this->offers    = new OfferRepository( new Transaction( new Logger( $settings ) ) );
		$this->validator = new OfferValidator( $settings, $mapping, $images );
		$this->builder   = new OfferPayloadBuilder( $settings, $mapping, $images );

		$wpdb->insert(
			Schema::table( Schema::ATTRIBUTE ),
			array(
				'inpost_attribute_id' => self::ATTRIBUTE,
				'name'                => 'Zapach',
				'type'                => 'STRING',
				'lang'                => $settings->api_language(),
				'expected_value'      => 'ONE',
				'is_active'           => 1,
			)
		);
		$this->attribute_id = (int) $wpdb->insert_id;

		// Mapped only after the draft below exists, the way the stage tester did it.
		$wpdb->insert(
			Schema::table( Schema::CATEGORY_ATTRIBUTE ),
			array(
				'inpost_category_id'  => self::CATEGORY,
				'category_mapping_id' => 1,
				'inpost_attribute_id' => $this->attribute_id,
				'shop_attribute_key'  => 'core:sku',
				'required'            => 1,
				'is_active'           => 1,
			)
		);
	}

	public function test_mapped_product_value_fills_an_attribute_the_draft_lacks(): void {
		[ $offer, $product ] = $this->draft( 'ZAPACH-LAWENDA' );

		self::assertNotContains( 'attribute_value_missing', array_column( $this->validator->validate( $offer, $product ), 'code' ) );
		self::assertSame(
			array(
				array(
					'id'     => self::ATTRIBUTE,
					'values' => array( 'ZAPACH-LAWENDA' ),
				),
			),
			$this->builder->build( $offer, $product )['product']['attributes']
		);
	}

	public function test_stored_value_wins_over_the_mapped_product_value(): void {
		[ $offer, $product ] = $this->draft( 'ZAPACH-LAWENDA' );

		$offer['attributes'] = array(
			array(
				'inpost_attribute_id' => self::ATTRIBUTE,
				'attribute_id'        => $this->attribute_id,
				'values'              => array( 'Wpisany w formularzu' ),
			),
		);

		self::assertSame(
			array( 'Wpisany w formularzu' ),
			$this->builder->build( $offer, $product )['product']['attributes'][0]['values']
		);
	}

	public function test_product_without_the_mapped_value_is_still_reported(): void {
		[ $offer, $product ] = $this->draft( '' );

		self::assertContains( 'attribute_value_missing', array_column( $this->validator->validate( $offer, $product ), 'code' ) );
		self::assertArrayNotHasKey( 'attributes', $this->builder->build( $offer, $product )['product'] );
	}

	/**
	 * A draft with no stored attribute rows, for a product with the given SKU.
	 *
	 * @param string $sku SKU, the mapped source of the required attribute.
	 *
	 * @return array{0: array<string, mixed>, 1: \WC_Product}
	 */
	private function draft( string $sku ): array {
		$product = new \WC_Product_Simple();
		$product->set_name( 'Test VH gap fill' );
		$product->set_regular_price( '10.00' );
		$product->set_sku( $sku );
		$product->save();

		$offer_id = $this->offers->create(
			array(
				'product_id'         => $product->get_id(),
				'inpost_category_id' => self::CATEGORY,
			)
		);

		$offer = $this->offers->load_aggregate( $offer_id );
		self::assertIsArray( $offer );
		self::assertSame( array(), (array) ( $offer['attributes'] ?? array() ) );

		return array( $offer, $product );
	}
}
