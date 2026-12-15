<?php
/**
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Tests\Unit\Offer;

use Inpost\VonHalsky\Config\Settings;
use Inpost\VonHalsky\Log\Logger;
use Inpost\VonHalsky\Mapping\AttributeMappingRepository;
use Inpost\VonHalsky\Mapping\ShopAttributeProvider;
use Inpost\VonHalsky\Offer\ImageCollector;
use Inpost\VonHalsky\Offer\OfferPayloadBuilder;
use Inpost\VonHalsky\Offer\TaxRateInfo;
use PHPUnit\Framework\TestCase;

/**
 * Exercises payload assembly without a product (the image-collection branch, which needs a real
 * \WC_Product, is out of scope for this framework-free suite — see ImageCollector for that logic in
 * isolation). Covers the field-length clamping and the omit-empty-rather-than-send-blank rules the class
 * docblock calls out as deliberate.
 */
final class OfferPayloadBuilderTest extends TestCase {

	private OfferPayloadBuilder $builder;

	protected function setUp(): void {
		parent::setUp();

		$GLOBALS['inpost_vh_test_options'] = array();

		$settings      = new Settings();
		$this->builder = new OfferPayloadBuilder(
			$settings,
			new AttributeMappingRepository( new ShopAttributeProvider() ),
			new ImageCollector( $settings, new Logger( $settings ) )
		);
	}

	/**
	 * @param array<string, mixed> $overrides
	 *
	 * @return array<string, mixed>
	 */
	private function offer( array $overrides = array() ): array {
		return array_replace(
			array(
				'product' => array(
					'name'             => 'Kubek ceramiczny',
					'description'      => '<p>Opis <strong>produktu</strong></p>',
					'brand'            => 'Acme',
					'dimension_width'  => 100,
					'dimension_height' => 80,
					'dimension_length' => 60,
					'dimension_weight' => 250,
				),
				'stock'   => array( 'quantity' => 5, 'unit' => 'UNIT' ),
				'price'   => array( 'gross_price_amount' => '19.9', 'gross_price_currency' => 'PLN' ),
				'inpost_category_id' => 'cat-1',
			),
			$overrides
		);
	}

	public function test_build_produces_the_core_blocks(): void {
		$payload = $this->builder->build( $this->offer() );

		self::assertSame( 'Kubek ceramiczny', $payload['product']['name'] );
		self::assertSame( 'Opis produktu', $payload['product']['description'] );
		self::assertSame( 'cat-1', $payload['product']['categoryId'] );
		self::assertSame( array( 'width' => 100, 'height' => 80, 'length' => 60, 'weight' => 250 ), $payload['product']['dimension'] );
		self::assertSame( array( 'quantity' => 5, 'unit' => 'UNIT' ), $payload['stock'] );
		self::assertSame( '19.90', $payload['price']['grossPrice']['amount'] );
		self::assertSame( 'PLN', $payload['price']['grossPrice']['currency'] );
	}

	/**
	 * Every Dimension field is optional with a minimum of 1, so a zero would be a 400 where omission is not.
	 */
	public function test_missing_and_zero_dimensions_are_omitted_not_sent_as_zero(): void {
		$product = $this->offer()['product'];
		$partial = array_replace(
			$product,
			array( 'dimension_width' => null, 'dimension_height' => 0, 'dimension_length' => '' )
		);

		self::assertSame(
			array( 'weight' => 250 ),
			$this->builder->build( $this->offer( array( 'product' => $partial ) ) )['product']['dimension']
		);
	}

	public function test_offer_without_any_dimensions_sends_no_dimension_object(): void {
		$product = array_diff_key(
			$this->offer()['product'],
			array_flip( array( 'dimension_width', 'dimension_height', 'dimension_length', 'dimension_weight' ) )
		);

		self::assertArrayNotHasKey( 'dimension', $this->builder->build( $this->offer( array( 'product' => $product ) ) )['product'] );
	}

	public function test_offer_without_manuals_keeps_create_shape_but_clears_them_on_update(): void {
		$create = $this->builder->build( $this->offer() );

		self::assertArrayNotHasKey( 'manuals', $create['gpsr'] );
		self::assertSame( array( 'ceMarking' => false ), $create['gpsr'] );

		$update = $this->builder->build( $this->offer(), null, true );

		self::assertSame( array(), $update['gpsr']['manuals'] );
	}

	public function test_price_carries_the_stored_tax_rate_label(): void {
		$payload = $this->builder->build(
			$this->offer( array( 'price' => array( 'gross_price_amount' => '19.9', 'gross_price_currency' => 'PLN', 'tax_rate_info' => '8%' ) ) )
		);

		self::assertSame( '8%', $payload['price']['taxRateInfo'] );
	}

	public function test_price_without_a_stored_label_uses_the_configured_default(): void {
		self::assertSame( '23%', $this->builder->build( $this->offer() )['price']['taxRateInfo'] );

		$GLOBALS['inpost_vh_test_options'][ Settings::OPTION ] = array( Settings::DEFAULT_TAX_RATE_INFO => '5%' );
		$settings = new Settings();
		$builder  = new OfferPayloadBuilder(
			$settings,
			new AttributeMappingRepository( new ShopAttributeProvider() ),
			new ImageCollector( $settings, new Logger( $settings ) )
		);

		self::assertSame( '5%', $builder->build( $this->offer() )['price']['taxRateInfo'] );
	}

	/**
	 * The SDK's PriceTag is the API contract: taxRateInfo is required and non-nullable there, and its absence
	 * is exactly what made InPost answer every offer with HTTP 400.
	 */
	public function test_price_block_satisfies_the_sdk_price_contract(): void {
		$price = json_decode( (string) wp_json_encode( $this->builder->build( $this->offer() )['price'] ) );
		$model = \InpostApi\ObjectSerializer::deserialize( $price, '\InpostApi\Model\PriceTag' );

		self::assertInstanceOf( \InpostApi\Model\PriceTag::class, $model );
		self::assertSame( array(), $model->listInvalidProperties() );
		self::assertSame( '23%', $model->getTaxRateInfo() );
	}

	public function test_tax_rate_labels_drop_trailing_zeros(): void {
		self::assertSame( '23%', TaxRateInfo::format_rate( 23.0 ) );
		self::assertSame( '5.5%', TaxRateInfo::format_rate( 5.5 ) );
		self::assertSame( '0%', TaxRateInfo::format_rate( 0.0 ) );
	}

	public function test_negative_stock_is_clamped_to_zero(): void {
		$payload = $this->builder->build( $this->offer( array( 'stock' => array( 'quantity' => -3 ) ) ) );

		self::assertSame( 0, $payload['stock']['quantity'] );
	}

	public function test_name_is_clamped_to_the_api_limit(): void {
		$offer = $this->offer( array( 'product' => array_replace( $this->offer()['product'], array( 'name' => str_repeat( 'a', 300 ) ) ) ) );

		$payload = $this->builder->build( $offer );

		self::assertSame( 255, strlen( $payload['product']['name'] ) );
	}

	/**
	 * @dataProvider optional_top_level_field_provider
	 */
	public function test_optional_top_level_fields_are_omitted_when_blank( string $offer_key, string $payload_key ): void {
		$without = $this->builder->build( $this->offer( array( $offer_key => '' ) ) );
		self::assertArrayNotHasKey( $payload_key, $without );

		$with = $this->builder->build( $this->offer( array( $offer_key => 'value-1' ) ) );
		self::assertArrayHasKey( $payload_key, $with );
	}

	/**
	 * @return array<string, array{0:string, 1:string}>
	 */
	public static function optional_top_level_field_provider(): array {
		return array(
			'external id'   => array( 'external_id', 'externalId' ),
			'affiliation'   => array( 'affiliation_product_url', 'affiliationProductUrl' ),
		);
	}

	/**
	 * Stage answered `"shippingTime": 3` with HTTP 400; the contract is the SDK's ShippingTime { daysToShip }.
	 */
	public function test_shipping_time_is_omitted_when_null_but_sent_as_days_to_ship_when_present(): void {
		$without = $this->builder->build( $this->offer( array( 'shipping_time' => null ) ) );
		self::assertArrayNotHasKey( 'shippingTime', $without );

		$with  = $this->builder->build( $this->offer( array( 'shipping_time' => '3' ) ) );
		$model = \InpostApi\ObjectSerializer::deserialize( json_decode( (string) wp_json_encode( $with['shippingTime'] ) ), '\InpostApi\Model\ShippingTime' );

		self::assertSame( array( 'daysToShip' => 3 ), $with['shippingTime'] );
		self::assertSame( 3, $model->getDaysToShip() );
	}

	/**
	 * Every key and value shape of a fully populated payload must match the SDK's OfferProposal contract.
	 *
	 * Stage rejected offers one shape at a time (taxRateInfo missing, then shippingTime as a number); walking
	 * the generated model's openAPITypes finds every such mismatch at once instead of one 400 per deploy.
	 */
	public function test_full_payload_matches_the_sdk_offer_proposal_contract(): void {
		update_option( Settings::OPTION, array( Settings::RETURN_POLICY => 'Zwrot 14 dni', Settings::COMPLAINT_POLICY => 'Reklamacje 2 lata' ) );

		$settings = new Settings();
		$builder  = new OfferPayloadBuilder( $settings, new AttributeMappingRepository( new ShopAttributeProvider() ), new ImageCollector( $settings, new Logger( $settings ) ) );
		$payload  = $builder->build(
			$this->offer(
				array(
					'product'                 => array_replace( $this->offer()['product'], array( 'model' => 'M-1', 'sku' => 'SKU-1', 'ean' => '5909990000319', 'manufacturer_product_number' => 'MPN-1' ) ),
					'attributes'              => array( array( 'inpost_attribute_id' => '5c7a1e4e-0000-4000-8000-000000000001', 'values' => array( 'Cytryna' ) ) ),
					'external_id'             => 'ext-1',
					'shipping_time'           => 2,
					'affiliation_product_url' => 'https://example.com/p/1',
					'gpsr'                    => array( 'ce_marking' => 1, 'safety_information' => 'Informacja', 'batch_number' => 'B-1' ),
					'manufacturer'            => array(
						'name'                    => 'Producent',
						'address_street'          => 'Testowa',
						'address_building_number' => '1',
						'address_city'            => 'Warszawa',
						'address_postal_code'     => '00-001',
						'address_country_code'    => 'pl',
						'email'                   => 'gpsr@example.com',
						'phone'                   => '+48000000000',
						'website'                 => 'https://example.com',
					),
					'manuals'                 => array( array( 'title' => 'Instrukcja', 'url' => 'https://example.com/manual.pdf' ) ),
				)
			)
		);

		self::assertSame( array(), self::contract_violations( $payload, '\InpostApi\Model\OfferProposal', 'offer' ) );
	}

	/**
	 * @return string[] One line per key or value that the generated model does not accept.
	 */
	private static function contract_violations( mixed $value, string $type, string $path ): array {
		if ( str_ends_with( $type, '[]' ) ) {
			if ( ! is_array( $value ) || ! array_is_list( $value ) ) {
				return array( "{$path}: expected a list of {$type}" );
			}

			$violations = array();
			foreach ( $value as $index => $item ) {
				$violations = array_merge( $violations, self::contract_violations( $item, substr( $type, 0, -2 ), "{$path}[{$index}]" ) );
			}

			return $violations;
		}

		$class = ltrim( $type, '\\' );

		if ( class_exists( $class ) && method_exists( $class, 'getAllowableEnumValues' ) && ! method_exists( $class, 'openAPITypes' ) ) {
			return in_array( $value, $class::getAllowableEnumValues(), true ) ? array() : array( "{$path}: " . var_export( $value, true ) . " is not a {$type} value" );
		}

		if ( class_exists( $class ) && method_exists( $class, 'openAPITypes' ) ) {
			if ( ! is_array( $value ) || ( array() !== $value && array_is_list( $value ) ) ) {
				return array( "{$path}: expected an object ({$type}), got " . gettype( $value ) );
			}

			$types      = $class::openAPITypes();
			$properties = array_flip( $class::attributeMap() );
			$violations = array();

			foreach ( $value as $key => $item ) {
				if ( ! isset( $properties[ $key ] ) ) {
					$violations[] = "{$path}.{$key}: not part of {$type}";
					continue;
				}

				$violations = array_merge( $violations, self::contract_violations( $item, $types[ $properties[ $key ] ], "{$path}.{$key}" ) );
			}

			return $violations;
		}

		$valid = match ( $type ) {
			'string'          => is_string( $value ),
			'int'             => is_int( $value ),
			// Money travels as a decimal string on purpose; the API's JSON reader accepts numeric strings.
			'float', 'number' => is_int( $value ) || is_float( $value ) || ( is_string( $value ) && is_numeric( $value ) ),
			'bool'            => is_bool( $value ),
			default           => true,
		};

		return $valid ? array() : array( "{$path}: expected {$type}, got " . gettype( $value ) );
	}

	public function test_post_sale_falls_back_to_settings_when_the_offer_has_none(): void {
		update_option(
			Settings::OPTION,
			array(
				Settings::RETURN_POLICY    => 'Domyślny zwrot',
				Settings::COMPLAINT_POLICY => 'Domyślna reklamacja',
			)
		);

		$payload = $this->builder->build( $this->offer() );

		self::assertSame( array( 'description' => 'Domyślny zwrot' ), $payload['postSale']['returnPolicy'] );
		self::assertSame( array( 'description' => 'Domyślna reklamacja' ), $payload['postSale']['complaintPolicy'] );
	}

	public function test_post_sale_offer_values_win_over_settings(): void {
		update_option( Settings::OPTION, array( Settings::RETURN_POLICY => 'Domyślny' ) );

		$payload = $this->builder->build( $this->offer( array( 'post_sale_return_policy' => 'Ten produkt' ) ) );

		self::assertSame( array( 'description' => 'Ten produkt' ), $payload['postSale']['returnPolicy'] );
	}

	public function test_post_sale_block_is_omitted_entirely_when_nothing_is_configured(): void {
		$payload = $this->builder->build( $this->offer() );

		self::assertArrayNotHasKey( 'postSale', $payload );
	}

	public function test_gpsr_exemption_excludes_manufacturer_data(): void {
		$payload = $this->builder->build(
			$this->offer(
				array(
					'gpsr'         => array( 'does_not_require_info' => true, 'ce_marking' => true ),
					'manufacturer' => array( 'name' => 'Should be ignored' ),
				)
			)
		);

		self::assertSame( array( 'doesNotRequireGpsrInfo' => true ), $payload['gpsr'] );
	}

	public function test_gpsr_block_assembles_manufacturer_address_and_contact(): void {
		$payload = $this->builder->build(
			$this->offer(
				array(
					'gpsr'         => array( 'ce_marking' => true, 'safety_information' => 'Keep dry' ),
					'manufacturer' => array(
						'name'                     => 'Acme Sp. z o.o.',
						'address_street'           => 'Prosta',
						'address_building_number'  => '1',
						'address_city'             => 'Warszawa',
						'address_postal_code'      => '00-001',
						'address_country_code'     => 'pl',
						'email'                    => 'kontakt@acme.pl',
					),
				)
			)
		);

		self::assertTrue( $payload['gpsr']['ceMarking'] );
		self::assertSame( 'Keep dry', $payload['gpsr']['safetyInformation'] );
		self::assertSame( 'Acme Sp. z o.o.', $payload['gpsr']['manufacturer']['name'] );
		self::assertSame( 'PL', $payload['gpsr']['manufacturer']['address']['countryCode'], 'Country code must be upper-cased.' );
		self::assertSame( '1', $payload['gpsr']['manufacturer']['address']['building'] );
		self::assertSame( '00-001', $payload['gpsr']['manufacturer']['address']['postCode'] );
		self::assertSame( 'kontakt@acme.pl', $payload['gpsr']['manufacturer']['email'] );
	}

	public function test_gpsr_block_still_carries_ce_marking_false_when_nothing_is_configured(): void {
		// Unlike postSale (omitted when both fields are blank), gpsr always reports ceMarking, so an
		// unconfigured offer still sends `gpsr: {"ceMarking": false}` rather than omitting the key.
		$payload = $this->builder->build( $this->offer() );

		self::assertSame( array( 'ceMarking' => false ), $payload['gpsr'] );
	}

	public function test_free_text_attribute_values_pass_through_without_a_dictionary_lookup(): void {
		$payload = $this->builder->build(
			$this->offer(
				array(
					'attributes' => array(
						array(
							'inpost_attribute_id' => 'attr-uuid-1',
							'attribute_id'        => 0,
							'values'              => array( 'Wolny tekst', '', 'Wolny tekst' ),
						),
					),
				)
			)
		);

		self::assertSame(
			array( array( 'id' => 'attr-uuid-1', 'values' => array( 'Wolny tekst' ) ) ),
			$payload['product']['attributes'],
			'Blank values are dropped and duplicates de-duplicated even without a dictionary lookup.'
		);
	}

	public function test_manuals_are_sent_with_saved_values_and_order(): void {
		$payload = $this->builder->build(
			$this->offer(
				array(
					'manuals' => array(
						array( 'title' => 'First saved manual', 'url' => 'https://example.com/first.pdf' ),
						array( 'title' => 'Second saved manual', 'url' => 'https://example.com/second.pdf' ),
					),
				)
			)
		);

		self::assertSame(
			array(
				array( 'title' => 'First saved manual', 'url' => 'https://example.com/first.pdf' ),
				array( 'title' => 'Second saved manual', 'url' => 'https://example.com/second.pdf' ),
			),
			$payload['gpsr']['manuals']
		);
	}

	public function test_manuals_without_a_url_are_skipped(): void {
		$payload = $this->builder->build(
			$this->offer(
				array(
					'manuals' => array(
						array( 'title' => 'Instrukcja', 'url' => 'https://example.com/m.pdf' ),
						array( 'title' => 'No url' ),
					),
				)
			)
		);

		self::assertSame(
			array( array( 'title' => 'Instrukcja', 'url' => 'https://example.com/m.pdf' ) ),
			$payload['gpsr']['manuals']
		);
	}
}
