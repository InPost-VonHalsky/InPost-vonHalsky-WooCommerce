<?php
/**
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Tests\Integration\Offer;

use Inpost\VonHalsky\Config\Settings;
use Inpost\VonHalsky\Db\Schema;
use Inpost\VonHalsky\Mapping\CategoryLinkRepository;
use Inpost\VonHalsky\Offer\OfferCreationService;
use Inpost\VonHalsky\Offer\OfferRepository;
use Inpost\VonHalsky\Offer\ProductHooks;
use Inpost\VonHalsky\Plugin;

/**
 * Product image changes flag live offers for resend without flagging unchanged saves or drafts.
 */
final class ProductImageResyncTest extends \WP_UnitTestCase {

	private const CATEGORY = 'cat-image-resync';

	private int $term_id;

	public function setUp(): void {
		parent::setUp();

		global $wpdb;

		$term = wp_insert_term( 'Test VH image resync', 'product_cat' );
		self::assertIsArray( $term );
		$this->term_id = (int) $term['term_id'];

		$wpdb->insert(
			Schema::table( Schema::CATEGORY_MAPPING ),
			array(
				'inpost_category_id' => self::CATEGORY,
				'name'               => 'Zdjęcia',
				'level'              => 1,
				'is_leaf'            => 1,
				'is_active'          => 1,
				'language'           => ( new Settings() )->api_language(),
			)
		);
		( new CategoryLinkRepository() )->replace_links( (int) $wpdb->insert_id, array( $this->term_id ) );
	}

	public function test_featured_image_replacement_flags_live_offer(): void {
		$product = $this->product();
		$first   = $this->attachment( $product->get_id(), 'featured-a.jpg' );
		$product->set_image_id( $first );
		$product->save();

		$offers   = $this->get( OfferRepository::class );
		$hooks    = $this->get( ProductHooks::class );
		$offer_id = $this->live_offer( $product, $offers, $hooks );

		$second = $this->attachment( $product->get_id(), 'featured-b.jpg' );
		$product->set_image_id( $second );
		$product->save();
		$hooks->flush();

		self::assertSame( 1, (int) $offers->find( $offer_id )['require_api_sync'] );
	}

	public function test_gallery_addition_and_reordering_flag_live_offer(): void {
		$product = $this->product();
		$first   = $this->attachment( $product->get_id(), 'gallery-a.jpg' );
		$product->set_gallery_image_ids( array( $first ) );
		$product->save();

		$offers   = $this->get( OfferRepository::class );
		$hooks    = $this->get( ProductHooks::class );
		$offer_id = $this->live_offer( $product, $offers, $hooks );

		$second = $this->attachment( $product->get_id(), 'gallery-b.jpg' );
		$product->set_gallery_image_ids( array( $first, $second ) );
		$product->save();
		$hooks->flush();
		self::assertSame( 1, (int) $offers->find( $offer_id )['require_api_sync'] );

		$offers->save_remote( $offer_id, array( 'require_api_sync' => 0 ) );
		$product->set_gallery_image_ids( array( $second, $first ) );
		$product->save();
		$hooks->flush();

		self::assertSame( 1, (int) $offers->find( $offer_id )['require_api_sync'] );
	}

	public function test_unchanged_product_save_does_not_flag_live_offer(): void {
		$product = $this->product();
		$image   = $this->attachment( $product->get_id(), 'unchanged.jpg' );
		$product->set_image_id( $image );
		$product->save();

		$offers   = $this->get( OfferRepository::class );
		$hooks    = $this->get( ProductHooks::class );
		$offer_id = $this->live_offer( $product, $offers, $hooks );

		$product->save();
		$hooks->flush();

		self::assertSame( 0, (int) $offers->find( $offer_id )['require_api_sync'] );
	}

	public function test_draft_image_change_is_not_flagged_and_later_live_change_uses_snapshot(): void {
		$product = $this->product();
		$first   = $this->attachment( $product->get_id(), 'draft-a.jpg' );
		$product->set_image_id( $first );
		$product->save();

		$offers   = $this->get( OfferRepository::class );
		$hooks    = $this->get( ProductHooks::class );
		$offer_id = $this->draft_offer( $product, $offers, $hooks );

		$second = $this->attachment( $product->get_id(), 'draft-b.jpg' );
		$product->set_image_id( $second );
		$product->save();
		$hooks->flush();
		self::assertSame( 0, (int) $offers->find( $offer_id )['require_api_sync'] );

		$offers->save_local( $offer_id, array( 'is_draft' => 0 ) );
		$offers->save_remote(
			$offer_id,
			array(
				'inpost_offer_id'  => 'image-draft-live',
				'require_api_sync' => 0,
			)
		);

		$third = $this->attachment( $product->get_id(), 'draft-c.jpg' );
		$product->set_image_id( $third );
		$product->save();
		$hooks->flush();

		self::assertSame( 1, (int) $offers->find( $offer_id )['require_api_sync'] );
	}

	public function test_parent_attached_gallery_deletion_flags_live_offer(): void {
		$product = $this->product();
		$image   = $this->attachment( $product->get_id(), 'deleted.jpg' );
		$product->set_gallery_image_ids( array( $image ) );
		$product->save();

		$offers   = $this->get( OfferRepository::class );
		$hooks    = $this->get( ProductHooks::class );
		$offer_id = $this->live_offer( $product, $offers, $hooks );

		wp_delete_attachment( $image, true );
		$hooks->flush();

		self::assertSame( 1, (int) $offers->find( $offer_id )['require_api_sync'] );
	}

	/**
	 * Create a product assigned to the mapped shop category.
	 */
	private function product(): \WC_Product_Simple {
		$product = new \WC_Product_Simple();
		$product->set_name( 'Test VH image product' );
		$product->set_category_ids( array( $this->term_id ) );
		$product->set_regular_price( '25.00' );
		$product->set_manage_stock( true );
		$product->set_stock_quantity( 5 );
		$product->set_sku( 'TEST-VH-IMAGE-' . wp_rand( 1, 999999 ) );
		$product->save();

		return $product;
	}

	/**
	 * Create a parent-attached JPEG attachment.
	 */
	private function attachment( int $product_id, string $filename ): int {
		return (int) self::factory()->attachment->create_object(
			$filename,
			$product_id,
			array( 'post_mime_type' => 'image/jpeg' )
		);
	}

	/**
	 * Create and baseline a live offer.
	 */
	private function live_offer( \WC_Product $product, OfferRepository $offers, ProductHooks $hooks ): int {
		$offer_id = $this->draft_offer( $product, $offers, $hooks );
		$offers->save_local( $offer_id, array( 'is_draft' => 0 ) );
		$offers->save_remote(
			$offer_id,
			array(
				'inpost_offer_id'  => 'image-live-' . $offer_id,
				'require_api_sync' => 0,
			)
		);
		$hooks->evaluate( $product->get_id() );
		$offers->save_remote( $offer_id, array( 'require_api_sync' => 0 ) );

		return $offer_id;
	}

	/**
	 * Create and baseline a draft offer.
	 */
	private function draft_offer( \WC_Product $product, OfferRepository $offers, ProductHooks $hooks ): int {
		$result = $this->get( OfferCreationService::class )->create_draft( $product->get_id() );
		self::assertTrue( $result['ok'], $result['message'] );

		$offer_id = (int) $result['offer_id'];
		$hooks->register();
		$hooks->evaluate( $product->get_id() );
		$offers->save_remote( $offer_id, array( 'require_api_sync' => 0 ) );

		return $offer_id;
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
