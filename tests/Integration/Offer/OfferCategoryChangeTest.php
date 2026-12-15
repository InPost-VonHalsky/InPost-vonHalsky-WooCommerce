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
use Inpost\VonHalsky\Mapping\CategoryLinkRepository;
use Inpost\VonHalsky\Mapping\CategoryTreeReader;
use Inpost\VonHalsky\Offer\OfferCategoryChangeService;
use Inpost\VonHalsky\Offer\OfferPayloadBuilder;
use Inpost\VonHalsky\Offer\OfferRepository;
use Inpost\VonHalsky\Offer\OfferStatus;
use Inpost\VonHalsky\Plugin;
use Inpost\VonHalsky\Sync\AttributeSyncService;

/**
 * GOKINT-1136: an existing offer moves to any active leaf category; values the merchant set carry over to
 * the matching attribute, the rest are dropped, and only the new category's attributes are sent.
 */
final class OfferCategoryChangeTest extends \WP_UnitTestCase {

	private const OLD = 'cat-change-old';
	private const NEW = 'cat-change-new';

	private OfferRepository $offers;

	/**
	 * Local attribute ids by uuid.
	 *
	 * @var array<string, int>
	 */
	private array $attributes = array();

	private int $new_mapping_id;

	public function setUp(): void {
		parent::setUp();

		$this->offers = $this->get( OfferRepository::class );

		$old_mapping          = $this->category( self::OLD, 'Bluzy' );
		$this->new_mapping_id = $this->category( self::NEW, 'Koszulki' );

		$this->attribute( self::OLD, $old_mapping, 'old-colour', 'Kolor', 'DICTIONARY', false );
		$this->attribute( self::OLD, $old_mapping, 'old-material', 'Materiał', 'STRING', false );
		$this->attribute( self::NEW, $this->new_mapping_id, 'new-colour', 'Kolor', 'DICTIONARY', true );
		$this->attribute( self::NEW, $this->new_mapping_id, 'new-pattern', 'Wzór', 'STRING', true );

		$this->get( AttributeMappingRepository::class )->flush_cache();
	}

	public function test_preview_shows_kept_removed_and_new_attributes(): void {
		$offer_id = $this->offer( $this->product()->get_id() );

		$preview = $this->service()->preview( $offer_id, self::NEW );

		self::assertTrue( $preview['ok'], (string) $preview['message'] );
		self::assertSame( 'Koszulki', $preview['category']['name'] );
		self::assertSame( array( 'Kolor' ), array_column( $preview['kept'], 'name' ) );
		self::assertSame( array( 'Materiał' ), array_column( $preview['removed'], 'name' ) );
		self::assertSame( array( 'Wzór' ), array_column( $preview['added'], 'name' ) );
		self::assertSame( array( 'Wzór' ), $preview['missing_required'] );
	}

	public function test_apply_moves_the_offer_and_sends_only_the_new_categorys_attributes(): void {
		$product  = $this->product();
		$offer_id = $this->offer( $product->get_id(), OfferStatus::PUBLISHED );

		$result = $this->service()->apply( $offer_id, self::NEW );

		self::assertTrue( $result['ok'], $result['message'] );
		$offer = $this->offers->load_aggregate( $offer_id );
		self::assertSame( self::NEW, $offer['inpost_category_id'] );
		self::assertTrue( $offer['require_api_sync'], 'A live offer goes out again with its new category.' );

		$sent = $this->get( OfferPayloadBuilder::class )->build( $offer, wc_get_product( $product->get_id() ) );
		self::assertSame(
			array( 'new-colour' => array( 'Czerwony' ) ),
			array_column( (array) ( $sent['product']['attributes'] ?? array() ), 'values', 'id' )
		);
	}

	public function test_offer_under_review_cannot_move(): void {
		$offer_id = $this->offer( $this->product()->get_id(), OfferStatus::PENDING );

		self::assertFalse( $this->service()->preview( $offer_id, self::NEW )['ok'] );
		self::assertFalse( $this->service()->apply( $offer_id, self::NEW )['ok'] );
		self::assertSame( self::OLD, $this->offers->find( $offer_id )['inpost_category_id'] );
	}

	public function test_offer_rejected_in_review_can_move(): void {
		$offer_id = $this->offer( $this->product()->get_id(), OfferStatus::PENDING );
		$this->offers->save_remote( $offer_id, array( 'inpost_rejection_reasons' => wp_json_encode( array( array( 'code' => 'CATEGORY_INCORRECT' ) ) ) ) );

		self::assertTrue( $this->service()->apply( $offer_id, self::NEW )['ok'] );
	}

	public function test_branch_or_unknown_category_is_refused(): void {
		$offer_id = $this->offer( $this->product()->get_id() );

		self::assertFalse( $this->service()->preview( $offer_id, 'no-such-category' )['ok'] );
	}

	public function test_siblings_move_together(): void {
		$parent = new \WC_Product_Variable();
		$parent->set_name( 'Koszulka' );
		$parent->save();

		$ids = array();
		foreach ( array( 'S', 'M' ) as $size ) {
			$variation = new \WC_Product_Variation();
			$variation->set_parent_id( $parent->get_id() );
			$variation->set_regular_price( '20' );
			$variation->save();
			$ids[ $size ] = $this->offer( $variation->get_id() );
		}

		self::assertSame( 1, $this->service()->preview( $ids['S'], self::NEW )['siblings'] );

		$result = $this->service()->apply( $ids['S'], self::NEW, true );

		self::assertCount( 2, $result['moved'] );
		self::assertSame( self::NEW, $this->offers->find( $ids['M'] )['inpost_category_id'] );
	}

	public function test_relink_links_the_products_shop_category(): void {
		$term    = wp_insert_term( 'Test VH zmiana kategorii', 'product_cat' );
		$product = $this->product();
		wp_set_object_terms( $product->get_id(), array( (int) $term['term_id'] ), 'product_cat' );
		$offer_id = $this->offer( $product->get_id() );

		$this->service()->apply( $offer_id, self::NEW, false, true );

		self::assertContains( (int) $term['term_id'], $this->get( CategoryLinkRepository::class )->term_ids_for( $this->new_mapping_id ) );
	}

	/**
	 * An offer in the old category with manual values for both old attributes.
	 *
	 * @param int    $product_id Product.
	 * @param string $status     Status at InPost; DRAFT keeps it local.
	 */
	private function offer( int $product_id, string $status = OfferStatus::DRAFT ): int {
		$offer_id = $this->offers->create(
			array(
				'product_id'         => $product_id,
				'inpost_category_id' => self::OLD,
				'is_draft'           => OfferStatus::DRAFT === $status ? 1 : 0,
			)
		);
		$this->offers->save_local( $offer_id, array( 'inpost_category_id' => self::OLD ) );
		$this->offers->save_satellite( $offer_id, 'product', array( 'name' => 'Bluza' ) );

		if ( OfferStatus::DRAFT !== $status ) {
			$this->offers->save_remote(
				$offer_id,
				array(
					'status'          => $status,
					'inpost_offer_id' => 'off-cat-' . $offer_id,
				)
			);
		}

		$this->offers->replace_attributes(
			$offer_id,
			self::OLD,
			array(
				array(
					'inpost_attribute_id' => 'old-colour',
					'attribute_id'        => $this->attributes['old-colour'],
					'values'              => array( 'Czerwony' ),
					'value_source'        => 'manual',
				),
				array(
					'inpost_attribute_id' => 'old-material',
					'attribute_id'        => $this->attributes['old-material'],
					'values'              => array( 'Bawełna' ),
					'value_source'        => 'manual',
				),
			),
			$this->language()
		);

		return $offer_id;
	}

	private function product(): \WC_Product {
		$product = new \WC_Product_Simple();
		$product->set_name( 'Bluza' );
		$product->set_regular_price( '99.00' );
		$product->save();

		return $product;
	}

	/**
	 * An active leaf category.
	 *
	 * @param string $id   InPost id.
	 * @param string $name Name.
	 */
	private function category( string $id, string $name ): int {
		global $wpdb;

		$wpdb->insert(
			Schema::table( Schema::CATEGORY_MAPPING ),
			array(
				'inpost_category_id' => $id,
				'name'               => $name,
				'level'              => 1,
				'is_leaf'            => 1,
				'is_active'          => 1,
				'language'           => $this->language(),
			)
		);

		return (int) $wpdb->insert_id;
	}

	/**
	 * An attribute of a category.
	 *
	 * @param string $category   Category.
	 * @param int    $mapping_id Category local id.
	 * @param string $uuid       Attribute id.
	 * @param string $name       Name.
	 * @param string $type       Type.
	 * @param bool   $required   Required.
	 */
	private function attribute( string $category, int $mapping_id, string $uuid, string $name, string $type, bool $required ): void {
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

		$wpdb->insert(
			Schema::table( Schema::CATEGORY_ATTRIBUTE ),
			array(
				'inpost_category_id'  => $category,
				'category_mapping_id' => $mapping_id,
				'inpost_attribute_id' => $this->attributes[ $uuid ],
				'shop_attribute_key'  => null,
				'required'            => $required ? 1 : 0,
				'is_active'           => 1,
			)
		);
	}

	/**
	 * The service, with a transaction that opens savepoints instead of a transaction of its own: a START
	 * TRANSACTION would commit the test's transaction and leak its rows into the next tests.
	 */
	private function service(): OfferCategoryChangeService {
		$settings    = new Settings();
		$transaction = new Transaction( new Logger( $settings ) );
		$depth       = new \ReflectionProperty( $transaction, 'depth' );
		$depth->setAccessible( true );
		$depth->setValue( $transaction, 1 );

		return new OfferCategoryChangeService(
			$settings,
			$this->offers,
			$this->get( AttributeMappingRepository::class ),
			$this->get( CategoryTreeReader::class ),
			$this->get( CategoryLinkRepository::class ),
			$this->get( AttributeSyncService::class ),
			$transaction,
			new Logger( $settings )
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
