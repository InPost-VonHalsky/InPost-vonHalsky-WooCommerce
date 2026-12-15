<?php
/**
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Tests\Integration\Offer;

use Inpost\VonHalsky\Config\Settings;
use Inpost\VonHalsky\Offer\ProductPreValidation;
use Inpost\VonHalsky\Plugin;

/**
 * Bulk pre-validation reads the EAN where offer creation does: a product whose EAN sits only in the source
 * mapped in the product field mapping must not be warned about a missing EAN.
 */
final class ProductPreValidationTest extends \WP_UnitTestCase {

	public function test_ean_from_the_mapped_source_is_not_reported_missing(): void {
		update_option( Settings::FIELD_MAP_OPTION, array( 'ean' => 'meta:custom_ean' ) );

		$product = new \WC_Product_Simple();
		$product->set_name( 'Ostatnie zyczenie' );
		$product->set_regular_price( '30.00' );
		$product->update_meta_data( 'custom_ean', '5901234123457' );
		$product->save();

		$reasons = Plugin::instance()->container()->get( ProductPreValidation::class )->check( $product->get_id() )['reasons'];

		foreach ( $reasons as $reason ) {
			self::assertStringNotContainsString( 'EAN', $reason );
		}
	}
}
