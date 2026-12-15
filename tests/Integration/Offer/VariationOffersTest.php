<?php
/**
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Tests\Integration\Offer;

use Inpost\VonHalsky\Admin\Product\BulkListing;
use Inpost\VonHalsky\Config\Settings;
use Inpost\VonHalsky\Db\Schema;
use Inpost\VonHalsky\Mapping\CategoryLinkRepository;
use Inpost\VonHalsky\Offer\OfferCreationService;
use Inpost\VonHalsky\Offer\OfferRepository;
use Inpost\VonHalsky\Offer\ProductHooks;
use Inpost\VonHalsky\Offer\ProductPreValidation;
use Inpost\VonHalsky\Plugin;
use Inpost\VonHalsky\Support\Security;

/**
 * F07: a simple product is one offer, every variation is its own offer.
 *
 * On stage the plugin told the merchant to list a variable product's variations individually, but nothing
 * could: the products list only selects parents, and a variation - which has no categories of its own -
 * never resolved an InPost category.
 */
final class VariationOffersTest extends \WP_UnitTestCase {

	private const CATEGORY = 'cat-variations';

	private int $parent_id;

	/**
	 * Variation ids, keyed by size.
	 *
	 * @var array<string, int>
	 */
	private array $variations = array();

	public function setUp(): void {
		parent::setUp();

		global $wpdb;

		$term = wp_insert_term( 'Test VH warianty', 'product_cat' );
		self::assertIsArray( $term );

		$wpdb->insert(
			Schema::table( Schema::CATEGORY_MAPPING ),
			array(
				'inpost_category_id' => self::CATEGORY,
				'name'               => 'Koszulki',
				'level'              => 1,
				'is_leaf'            => 1,
				'is_active'          => 1,
				'language'           => ( new Settings() )->api_language(),
			)
		);
		( new CategoryLinkRepository() )->replace_links( (int) $wpdb->insert_id, array( (int) $term['term_id'] ) );

		$attribute = new \WC_Product_Attribute();
		$attribute->set_name( 'Rozmiar' );
		$attribute->set_options( array( 'S', 'M' ) );
		$attribute->set_visible( true );
		$attribute->set_variation( true );

		$parent = new \WC_Product_Variable();
		$parent->set_name( 'Test VH Koszulka' );
		$parent->set_description( 'Opis produktu nadrzednego' );
		$parent->set_category_ids( array( (int) $term['term_id'] ) );
		$parent->set_attributes( array( $attribute ) );
		$parent->update_meta_data( '_brand', 'TEST-VH Marka' );
		$parent->save();
		$this->parent_id = $parent->get_id();

		foreach ( array( 'S' => '5909990000647', 'M' => '5909990000753' ) as $size => $ean ) {
			$variation = new \WC_Product_Variation();
			$variation->set_parent_id( $this->parent_id );
			$variation->set_attributes( array( 'rozmiar' => $size ) );
			$variation->set_regular_price( '30.00' );
			$variation->set_sku( 'TEST-VH-VAR-' . $size );
			$variation->set_manage_stock( true );
			$variation->set_stock_quantity( 5 );
			$variation->update_meta_data( '_ean', $ean );
			$variation->save();

			$this->variations[ $size ] = $variation->get_id();
		}
	}

	public function test_bulk_action_on_a_variable_product_lists_each_variation(): void {
		$user = self::factory()->user->create( array( 'role' => 'administrator' ) );
		( new \WP_User( $user ) )->add_cap( Security::CAP );
		wp_set_current_user( $user );

		$url = $this->get( BulkListing::class )->handle_bulk_action( 'edit.php', BulkListing::BULK_ACTION, array( $this->parent_id ) );
		wp_parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );

		$listed = (array) get_transient( (string) ( $query['batch'] ?? '' ) );
		sort( $listed );

		self::assertSame( array_values( $this->variations ), $listed );
	}

	public function test_variation_resolves_its_parents_category_and_becomes_a_draft(): void {
		self::assertSame( self::CATEGORY, $this->get( ProductPreValidation::class )->check( $this->variations['S'] )['category'] );

		$result = $this->get( OfferCreationService::class )->create_draft( $this->variations['S'] );
		self::assertTrue( $result['ok'], $result['message'] );

		$offer = ( $this->get( OfferRepository::class ) )->load_aggregate( $result['offer_id'] );
		self::assertIsArray( $offer );
		self::assertSame( self::CATEGORY, (string) $offer['inpost_category_id'] );
		self::assertSame( $this->variations['S'], (int) $offer['product']['product_id'] );
		self::assertSame( 'TEST-VH Marka', (string) $offer['product']['brand'] );
		self::assertSame( 'Opis produktu nadrzednego', (string) $offer['product']['description'] );
		self::assertSame( '5909990000647', (string) $offer['product']['ean'] );

		self::assertFalse( $this->get( OfferCreationService::class )->create_draft( $this->parent_id )['ok'] );
	}

	public function test_variation_price_change_flags_its_live_offer_and_parent_removal_parks_it(): void {
		$offers   = $this->get( OfferRepository::class );
		$hooks    = $this->get( ProductHooks::class );
		$offer_id = $this->get( OfferCreationService::class )->create_draft( $this->variations['M'] )['offer_id'];

		$offers->save_local( $offer_id, array( 'is_draft' => 0 ) );
		$hooks->register();
		$hooks->evaluate( $this->variations['M'] );
		self::assertSame( 0, (int) $offers->find( $offer_id )['require_api_sync'] );

		$variation = wc_get_product( $this->variations['M'] );
		$variation->set_regular_price( '35.00' );
		$variation->save();
		$hooks->flush();

		self::assertSame( 1, (int) $offers->find( $offer_id )['require_api_sync'] );

		$hooks->on_product_removed( $this->parent_id );

		// Never sent to InPost, so it only becomes a local draft (GOKINT-1146).
		self::assertSame( 1, (int) $offers->find( $offer_id )['is_draft'] );
		self::assertTrue( $offers->find( $offer_id )['product_removed'] );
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
