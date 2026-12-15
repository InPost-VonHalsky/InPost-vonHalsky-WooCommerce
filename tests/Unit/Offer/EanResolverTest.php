<?php
/**
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Tests\Unit\Offer;

use Inpost\VonHalsky\Config\Settings;
use Inpost\VonHalsky\Mapping\ShopAttributeProvider;
use Inpost\VonHalsky\Offer\EanResolver;
use PHPUnit\Framework\TestCase;

/**
 * The one EAN lookup shared by offer creation, bulk pre-validation and "Suggest a category": the source
 * mapped in the product field mapping wins, then WooCommerce's GTIN field, then the common plugin meta keys.
 */
final class EanResolverTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();

		$GLOBALS['inpost_vh_test_options'] = array();
	}

	private function resolve( \WC_Product $product ): string {
		return ( new EanResolver( new Settings(), new ShopAttributeProvider() ) )->resolve( $product );
	}

	private function map_ean_to( string $source ): void {
		update_option( Settings::FIELD_MAP_OPTION, array( 'ean' => $source ) );
	}

	public function test_mapped_source_wins_over_gtin_field_and_legacy_meta(): void {
		$this->map_ean_to( 'meta:custom_ean' );

		$product = new \WC_Product( 1, 0, array(), array( 'custom_ean' => ' 5901234123457 ', '_ean' => '5909990000647' ), '5909990000753' );

		self::assertSame( '5901234123457', $this->resolve( $product ) );
	}

	public function test_empty_mapped_source_falls_back_to_gtin_field(): void {
		$this->map_ean_to( 'meta:custom_ean' );

		$product = new \WC_Product( 1, 0, array(), array( '_ean' => '5909990000647' ), ' 5909990000753 ' );

		self::assertSame( '5909990000753', $this->resolve( $product ) );
	}

	public function test_without_mapping_or_gtin_field_reads_legacy_meta_keys(): void {
		$product = new \WC_Product( 1, 0, array(), array( '_gtin' => '5909990000647' ) );

		self::assertSame( '5909990000647', $this->resolve( $product ) );
	}

	public function test_no_ean_anywhere_is_empty(): void {
		$this->map_ean_to( 'meta:custom_ean' );

		self::assertSame( '', $this->resolve( new \WC_Product( 1 ) ) );
	}
}
