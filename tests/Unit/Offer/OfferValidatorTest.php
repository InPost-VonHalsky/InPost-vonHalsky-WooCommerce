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
use Inpost\VonHalsky\Offer\OfferValidator;
use Inpost\VonHalsky\Tests\Support\FakeWpdb;
use PHPUnit\Framework\TestCase;

/**
 * Covers the offer gate (F08): every per-field check in validate(), the error/warning severity split that
 * can_submit()/group() depend on, and from_api_rejection()'s several rejection-payload shapes. The image
 * branch (validate_images(), needs a real \WC_Product) is out of scope for this framework-free suite, same
 * as OfferPayloadBuilderTest.
 */
final class OfferValidatorTest extends TestCase {

	private FakeWpdb $wpdb;
	private OfferValidator $validator;

	protected function setUp(): void {
		parent::setUp();

		$GLOBALS['inpost_vh_test_options'] = array();

		$this->wpdb      = new FakeWpdb();
		$GLOBALS['wpdb'] = $this->wpdb;

		$settings        = new Settings();
		$this->validator = new OfferValidator(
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
		return array_replace_recursive(
			array(
				'inpost_category_id' => 'cat-1',
				'product'             => array(
					'name'                         => 'Kubek ceramiczny',
					'description'                  => 'Kubek ceramiczny o pojemności 330 ml, szkliwiony, można myć w zmywarce i podgrzewać w kuchence mikrofalowej.',
					'brand'                         => 'Acme',
					'ean'                           => '4006381333931',
					'sku'                           => 'SKU-1',
					'dimension_width'               => 100,
					'dimension_height'               => 80,
					'dimension_length'               => 60,
					'dimension_weight'                => 250,
					'manufacturer_product_number'   => '',
				),
				'price'               => array( 'gross_price_amount' => '19.90' ),
				'stock'               => array( 'quantity' => 5 ),
				'manufacturer'        => array(
					'name'                 => 'Acme Sp. z o.o.',
					'email'                => 'gpsr@acme.example',
					'phone'                => '',
					'address_country_code' => 'PL',
					'address_street'       => 'Krótka 1',
					'address_city'         => 'Warszawa',
					'address_postal_code'  => '00-001',
				),
				'gpsr'                => array( 'safety_information' => 'Przechowywać w suchym miejscu.' ),
				'attributes'          => array(),
			),
			$overrides
		);
	}

	/**
	 * @param array<string, mixed> $overrides
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function issues_for( array $overrides ): array {
		return $this->validator->validate( $this->offer( $overrides ) );
	}

	/**
	 * @param array<int, array<string, mixed>> $issues
	 *
	 * @return array<int, string>
	 */
	private function codes( array $issues ): array {
		return array_column( $issues, 'code' );
	}

	// -- manuals --------------------------------------------------------------------------------------------

	public function test_blank_manual_rows_are_ignored(): void {
		$issues = $this->issues_for( array( 'manuals' => array( array( 'title' => '', 'url' => '' ) ) ) );

		self::assertNotContains( 'manual_title_missing', $this->codes( $issues ) );
		self::assertNotContains( 'manual_url_missing', $this->codes( $issues ) );
	}

	public function test_manual_missing_title_and_invalid_url_are_errors(): void {
		$issues = $this->issues_for(
			array(
				'manuals' => array(
					array( 'title' => '', 'url' => 'https://example.com/manual.pdf' ),
					array( 'title' => 'Manual', 'url' => 'javascript:alert(1)' ),
				),
			)
		);
		$codes = $this->codes( $issues );

		self::assertContains( 'manual_title_missing', $codes );
		self::assertContains( 'manual_url_invalid', $codes );
		self::assertFalse( $this->validator->can_submit( $issues ) );
	}

	public function test_manual_contract_lengths_are_enforced(): void {
		$issues = $this->issues_for(
			array(
				'manuals' => array(
					array( 'title' => 'x', 'url' => 'https://example.com/manual.pdf' ),
					array( 'title' => str_repeat( 'x', 256 ), 'url' => 'https://example.com/manual.pdf' ),
					array( 'title' => 'Valid title', 'url' => 'https://example.com/' . str_repeat( 'x', 2050 ) ),
				),
			)
		);
		$codes = $this->codes( $issues );

		self::assertContains( 'manual_title_too_short', $codes );
		self::assertContains( 'manual_title_too_long', $codes );
		self::assertContains( 'manual_url_invalid', $codes );
	}

	public function test_manual_item_limit_is_an_error(): void {
		$manuals = array_map(
			static fn( int $index ): array => array( 'title' => 'Manual ' . $index, 'url' => 'https://example.com/' . $index ),
			range( 1, 21 )
		);

		self::assertContains( 'manuals_too_many', $this->codes( $this->issues_for( array( 'manuals' => $manuals ) ) ) );
	}

	public function test_manuals_are_not_validated_for_gpsr_exempt_offers(): void {
		$issues = $this->issues_for(
			array(
				'gpsr'    => array( 'does_not_require_info' => 1 ),
				'manuals' => array( array( 'title' => '', 'url' => 'not-a-url' ) ),
			)
		);

		self::assertNotContains( 'manual_title_missing', $this->codes( $issues ) );
		self::assertNotContains( 'manual_url_invalid', $this->codes( $issues ) );
	}

	// -- category ------------------------------------------------------------------------------------------

	public function test_missing_category_id_is_an_error(): void {
		$issues = $this->issues_for( array( 'inpost_category_id' => '' ) );

		self::assertContains( 'category_missing', $this->codes( $issues ) );
		self::assertFalse( $this->validator->can_submit( $issues ) );
	}

	// -- product info ---------------------------------------------------------------------------------------

	public function test_blank_required_product_fields_are_errors(): void {
		$issues = $this->issues_for(
			array( 'product' => array( 'name' => '', 'description' => '  ', 'brand' => '' ) )
		);
		$codes  = $this->codes( $issues );

		self::assertContains( 'name_missing', $codes );
		self::assertContains( 'description_missing', $codes );
		self::assertContains( 'brand_missing', $codes );
	}

	public function test_missing_ean_without_alt_identification_allowed_is_an_error(): void {
		$issues = $this->issues_for( array( 'product' => array( 'ean' => '' ) ) );

		self::assertContains( 'ean_missing', $this->codes( $issues ) );
	}

	public function test_missing_ean_with_alt_identification_allowed_and_present_is_only_a_warning(): void {
		$this->wpdb->get_results_queue = array( array(), array() );
		update_option( Settings::OPTION, array( Settings::ALLOW_ALT_IDENTIFICATION => true ) );

		$issues = $this->issues_for(
			array( 'product' => array( 'ean' => '', 'brand' => 'Acme', 'manufacturer_product_number' => 'MPN-1' ) )
		);
		$issue  = current(
			array_filter( $issues, static fn( array $i ): bool => 'ean_missing_alt_ok' === $i['code'] )
		);

		self::assertNotFalse( $issue );
		self::assertSame( OfferValidator::WARNING, $issue['severity'] );
		self::assertNotContains( 'ean_missing', $this->codes( $issues ) );
	}

	public function test_invalid_ean_checksum_is_an_error(): void {
		$issues = $this->issues_for( array( 'product' => array( 'ean' => '4006381333930' ) ) );

		self::assertContains( 'ean_invalid', $this->codes( $issues ) );
	}

	public function test_missing_sku_is_a_warning_not_an_error(): void {
		$issues = $this->issues_for( array( 'product' => array( 'sku' => '' ) ) );
		$issue  = current( array_filter( $issues, static fn( array $i ): bool => 'sku_missing' === $i['code'] ) );

		self::assertNotFalse( $issue );
		self::assertSame( OfferValidator::WARNING, $issue['severity'] );
	}

	public function test_description_shorter_than_inpost_publishes_is_a_warning_not_an_error(): void {
		$issues = $this->issues_for( array( 'product' => array( 'description' => '<p>Krótki opis kubka.</p>' ) ) );
		$issue  = current( array_filter( $issues, static fn( array $i ): bool => 'description_too_short' === $i['code'] ) );

		self::assertNotFalse( $issue );
		self::assertSame( OfferValidator::WARNING, $issue['severity'] );
		self::assertNotContains( 'description_too_short', $this->codes( $this->issues_for( array() ) ) );
	}

	// -- price and stock ------------------------------------------------------------------------------------

	public function test_invalid_price_is_an_error(): void {
		$issues = $this->issues_for( array( 'price' => array( 'gross_price_amount' => 0 ) ) );

		self::assertContains( 'price_invalid', $this->codes( $issues ) );
	}

	public function test_negative_stock_is_an_error_but_zero_stock_is_only_a_warning(): void {
		self::assertContains( 'stock_invalid', $this->codes( $this->issues_for( array( 'stock' => array( 'quantity' => 'nope' ) ) ) ) );

		$zero_issues = $this->issues_for( array( 'stock' => array( 'quantity' => 0 ) ) );
		$issue       = current( array_filter( $zero_issues, static fn( array $i ): bool => 'stock_zero' === $i['code'] ) );

		self::assertNotFalse( $issue );
		self::assertSame( OfferValidator::WARNING, $issue['severity'] );
	}

	// -- dimensions -------------------------------------------------------------------------------------------

	public function test_incomplete_dimensions_are_a_warning_reported_by_name(): void {
		$issues = $this->issues_for( array( 'product' => array( 'dimension_weight' => null ) ) );
		$issue  = current( array_filter( $issues, static fn( array $i ): bool => 'dimensions_incomplete' === $i['code'] ) );

		self::assertNotFalse( $issue );
		self::assertSame( OfferValidator::WARNING, $issue['severity'] );
		self::assertStringContainsString( 'waga', $issue['message'] );
	}

	/**
	 * The API accepts an offer without dimensions; only some categories may reject it later in review, so
	 * missing (or zero) dimensions must never block sending.
	 */
	public function test_offer_without_any_dimensions_can_still_be_submitted(): void {
		$issues = $this->issues_for(
			array(
				'product' => array(
					'dimension_width'  => null,
					'dimension_height' => 0,
					'dimension_length' => '',
					'dimension_weight' => null,
				),
			)
		);

		self::assertContains( 'dimensions_incomplete', $this->codes( $issues ) );
		self::assertTrue( $this->validator->can_submit( $issues ) );
	}

	// -- manufacturer / GPSR ------------------------------------------------------------------------------------

	public function test_gpsr_exempt_product_skips_manufacturer_checks(): void {
		$issues = $this->issues_for(
			array( 'gpsr' => array( 'does_not_require_info' => true ), 'manufacturer' => array( 'name' => '' ) )
		);

		self::assertNotContains( 'manufacturer_name_missing', $this->codes( $issues ) );
		self::assertContains( 'gpsr_exempt', $this->codes( $issues ) );
	}

	public function test_manufacturer_requires_a_name_and_a_contact_channel(): void {
		$issues = $this->issues_for( array( 'manufacturer' => array( 'name' => '', 'email' => '', 'phone' => '' ) ) );
		$codes  = $this->codes( $issues );

		self::assertContains( 'manufacturer_name_missing', $codes );
		self::assertContains( 'manufacturer_contact_missing', $codes );
	}

	public function test_phone_alone_satisfies_the_contact_requirement(): void {
		$issues = $this->issues_for( array( 'manufacturer' => array( 'email' => '', 'phone' => '+48123456789' ) ) );

		self::assertNotContains( 'manufacturer_contact_missing', $this->codes( $issues ) );
	}

	public function test_invalid_manufacturer_email_phone_and_country_are_errors(): void {
		$issues = $this->issues_for(
			array(
				'manufacturer' => array(
					'email'                => 'not-an-email',
					'phone'                => '123',
					'address_country_code' => 'POL',
				),
			)
		);
		$codes = $this->codes( $issues );

		self::assertContains( 'manufacturer_email_invalid', $codes );
		self::assertContains( 'manufacturer_phone_invalid', $codes );
		self::assertContains( 'manufacturer_country_invalid', $codes );
	}

	public function test_missing_manufacturer_address_fields_are_warnings(): void {
		$issues = $this->issues_for( array( 'manufacturer' => array( 'address_street' => '' ) ) );
		$issue  = current( array_filter( $issues, static fn( array $i ): bool => 'address_street_missing' === $i['code'] ) );

		self::assertNotFalse( $issue );
		self::assertSame( OfferValidator::WARNING, $issue['severity'] );
	}

	public function test_missing_gpsr_safety_information_is_a_warning(): void {
		$issues = $this->issues_for( array( 'gpsr' => array( 'safety_information' => '' ) ) );
		$issue  = current( array_filter( $issues, static fn( array $i ): bool => 'gpsr_safety_missing' === $i['code'] ) );

		self::assertNotFalse( $issue );
		self::assertSame( OfferValidator::WARNING, $issue['severity'] );
	}

	public function test_complete_offer_has_no_issues_and_can_be_submitted(): void {
		$this->wpdb->get_results_queue = array( array(), array() );

		$issues = $this->issues_for( array() );

		self::assertSame( array(), $issues );
		self::assertTrue( $this->validator->can_submit( $issues ) );
	}

	// -- required attributes -------------------------------------------------------------------------------

	/**
	 * @return array<string, string>
	 */
	private function attribute_row( string $id, string $shop_key ): array {
		return array(
			'relation_id'          => '1',
			'required'             => '1',
			'shop_attribute_key'   => $shop_key,
			'category_mapping_id'  => '9',
			'attribute_id'         => '5',
			'inpost_attribute_id'  => $id,
			'name'                 => 'Kolor',
			'type'                 => 'TEXT_VALUE',
			'expected_value'       => 'ONE',
			'description'          => '',
		);
	}

	public function test_unmapped_required_attribute_is_an_error(): void {
		$this->wpdb->get_results_queue = array( array( $this->attribute_row( 'attr-1', '' ) ), array() );

		$issues = $this->issues_for( array() );

		self::assertContains( 'attribute_unmapped', $this->codes( $issues ) );
	}

	public function test_mapped_required_attribute_with_no_supplied_value_is_an_error(): void {
		$this->wpdb->get_results_queue = array( array( $this->attribute_row( 'attr-1', 'core:color' ) ), array() );

		$issues = $this->issues_for( array( 'attributes' => array() ) );

		self::assertContains( 'attribute_value_missing', $this->codes( $issues ) );
	}

	public function test_mapped_required_attribute_with_a_supplied_value_has_no_issue(): void {
		$this->wpdb->get_results_queue = array( array( $this->attribute_row( 'attr-1', 'core:color' ) ), array() );

		$issues = $this->issues_for(
			array( 'attributes' => array( array( 'inpost_attribute_id' => 'attr-1', 'values' => array( 'Red' ) ) ) )
		);

		self::assertNotContains( 'attribute_value_missing', $this->codes( $issues ) );
		self::assertNotContains( 'attribute_unmapped', $this->codes( $issues ) );
	}

	public function test_attribute_check_is_skipped_when_category_is_missing(): void {
		$issues = $this->issues_for( array( 'inpost_category_id' => '' ) );

		self::assertEmpty( $this->wpdb->calls );
		self::assertNotContains( 'attribute_unmapped', $this->codes( $issues ) );
	}

	// -- can_submit / group ---------------------------------------------------------------------------------

	public function test_can_submit_is_false_only_when_an_error_is_present(): void {
		self::assertTrue( $this->validator->can_submit( array( array( 'severity' => OfferValidator::WARNING ) ) ) );
		self::assertFalse( $this->validator->can_submit( array( array( 'severity' => OfferValidator::ERROR ) ) ) );
	}

	public function test_group_buckets_issues_by_severity(): void {
		$grouped = $this->validator->group(
			array(
				array( 'severity' => OfferValidator::ERROR ),
				array( 'severity' => OfferValidator::WARNING ),
				array( 'severity' => OfferValidator::INFO ),
				array( 'severity' => 'unknown' ),
			)
		);

		self::assertCount( 1, $grouped[ OfferValidator::ERROR ] );
		self::assertCount( 1, $grouped[ OfferValidator::WARNING ] );
		self::assertCount( 1, $grouped[ OfferValidator::INFO ] );
	}

	// -- from_api_rejection ---------------------------------------------------------------------------------

	public function test_from_api_rejection_reads_string_entries_directly(): void {
		$issues = $this->validator->from_api_rejection( array( 'errors' => array( 'Something broke' ) ) );

		self::assertSame( OfferValidator::ERROR, $issues[0]['severity'] );
		self::assertSame( 'Something broke', $issues[0]['message'] );
	}

	public function test_from_api_rejection_picks_field_and_message_from_several_known_keys(): void {
		$issues = $this->validator->from_api_rejection(
			array( 'violations' => array( array( 'path' => 'product.ean', 'reason' => 'EAN duplicate' ) ) )
		);

		self::assertStringContainsString( 'EAN', $issues[0]['message'] );
		self::assertStringContainsString( 'EAN duplicate', $issues[0]['message'] );
	}

	public function test_from_api_rejection_skips_entries_with_neither_field_nor_message(): void {
		$issues = $this->validator->from_api_rejection( array( 'errors' => array( array( 'code' => 42 ) ) ) );

		self::assertSame( array(), $issues );
	}

	public function test_from_api_rejection_decodes_a_json_string_payload(): void {
		$issues = $this->validator->from_api_rejection( '{"errors":["bad request"]}' );

		self::assertSame( 'bad request', $issues[0]['message'] );
	}

	public function test_from_api_rejection_handles_a_single_error_object(): void {
		$issues = $this->validator->from_api_rejection( array( 'message' => 'Unauthorized' ) );

		self::assertSame( 'Unauthorized', $issues[0]['message'] );
	}

	public function test_from_api_rejection_of_an_unusable_payload_is_empty(): void {
		self::assertSame( array(), $this->validator->from_api_rejection( 123 ) );
		self::assertSame( array(), $this->validator->from_api_rejection( array() ) );
	}

	public function test_from_api_rejection_reads_inpost_validation_errors(): void {
		// metadata.validationErrors of a PENDING offer, as InPost returned it on stage.
		$issues = $this->validator->from_api_rejection(
			array(
				array(
					'validationCode'    => 'PRODUCT_DESCRIPTION_NOT_VALID',
					'validationMessage' => 'Opis produktu jest za krótki. Minimalna długość to 100 znaków.',
				),
				array( 'validationCode' => 'PRODUCT_DESCRIPTION_LANGUAGE_NOT_VALID' ),
			)
		);

		self::assertSame(
			array( 'Opis produktu jest za krótki. Minimalna długość to 100 znaków.', 'PRODUCT_DESCRIPTION_LANGUAGE_NOT_VALID' ),
			array_column( $issues, 'message' )
		);
	}

	// -- format_field_name ------------------------------------------------------------------------------------

	public function test_format_field_name_uses_the_known_map_when_available(): void {
		self::assertSame( 'EAN', OfferValidator::format_field_name( 'product.ean' ) );
	}

	public function test_format_field_name_falls_back_to_a_de_camel_cased_last_segment(): void {
		self::assertSame( 'Custom field', OfferValidator::format_field_name( 'some.customField' ) );
	}
}
