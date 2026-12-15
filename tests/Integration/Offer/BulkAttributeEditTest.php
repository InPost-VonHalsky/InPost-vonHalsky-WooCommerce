<?php
/**
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Tests\Integration\Offer;

use Inpost\VonHalsky\Admin\Screen\BulkAttributeScreen;
use Inpost\VonHalsky\Config\Settings;
use Inpost\VonHalsky\Db\Schema;
use Inpost\VonHalsky\Mapping\AttributeMappingRepository;
use Inpost\VonHalsky\Offer\BulkAttributeEditService;
use Inpost\VonHalsky\Offer\OfferPayloadBuilder;
use Inpost\VonHalsky\Offer\OfferRepository;
use Inpost\VonHalsky\Offer\OfferStatus;
use Inpost\VonHalsky\Plugin;

/**
 * GOKINT-1137: several attributes on many offers at once, across categories that define the same attribute
 * under their own ids.
 */
final class BulkAttributeEditTest extends \WP_UnitTestCase {

	private const CAT_A    = 'cat-bulk-a';
	private const CAT_B    = 'cat-bulk-b';
	private const TAXONOMY = 'pa_kolor_bulk';

	private OfferRepository $offers;

	/**
	 * Local attribute ids by uuid.
	 *
	 * @var array<string, int>
	 */
	private array $attributes = array();

	/**
	 * Relation ids by uuid.
	 *
	 * @var array<string, int>
	 */
	private array $relations = array();

	public function setUp(): void {
		parent::setUp();

		if ( taxonomy_exists( self::TAXONOMY ) ) {
			unregister_taxonomy( self::TAXONOMY );
		}
		delete_transient( 'wc_attribute_taxonomies' );
		\WC_Cache_Helper::invalidate_cache_group( 'woocommerce-attributes' );
		wc_create_attribute( array( 'name' => 'Kolor bulk', 'slug' => 'kolor_bulk' ) );
		register_taxonomy( self::TAXONOMY, array( 'product' ) );

		$this->offers = $this->get( OfferRepository::class );

		// "Kolor" in both categories under different ids and option ids; "Kod" only in A.
		$this->attribute( self::CAT_A, 'a-colour', 'Kolor', 'DICTIONARY', array( 'A-RED' => 'Czerwony', 'A-BLUE' => 'Niebieski' ) );
		$this->attribute( self::CAT_B, 'b-colour', 'Kolor', 'DICTIONARY', array( 'B-RED' => 'Czerwony', 'B-BLUE' => 'Niebieski' ) );
		$this->attribute( self::CAT_A, 'a-code', 'Kod producenta', 'STRING', array() );

		$this->get( AttributeMappingRepository::class )->flush_cache();
	}

	public function test_same_attribute_in_two_categories_is_one_entry(): void {
		$ids = array( $this->offer( self::CAT_A ), $this->offer( self::CAT_B ) );

		$groups = $this->service()->collect( $ids )['groups'];

		$colour = array_values( array_filter( $groups, static fn( array $g ): bool => 'Kolor' === $g['name'] ) );
		self::assertCount( 1, $colour );
		self::assertCount( 2, $colour[0]['categories'] );
		self::assertSame( 2, $colour[0]['offers'] );
		self::assertSame( array( 'Czerwony', 'Niebieski' ), $colour[0]['options'] );
	}

	public function test_set_matches_the_dictionary_of_each_category_and_skips_offers_under_review(): void {
		$a      = $this->offer( self::CAT_A, array( 'a-colour' => array( 'Niebieski' ) ) );
		$b      = $this->offer( self::CAT_B );
		$review = $this->offer( self::CAT_A, array(), OfferStatus::PENDING );
		$change = array( $this->change( 'set', array( 'czerwony' ) ) );

		$plan = $this->service()->plan( array( $a, $b, $review ), $change );

		self::assertSame( 2, $plan['changes'] );
		self::assertSame( array( 'change', 'change', 'skip' ), array_column( $plan['rows'], 'result' ) );

		$result = $this->service()->apply( array( $a, $b, $review ), $change );

		self::assertSame( 2, $result['changed'] );
		self::assertSame( array( 'A-RED' ), $this->sent( $a, 'a-colour' ) );
		self::assertSame( array( 'B-RED' ), $this->sent( $b, 'b-colour' ) );
		self::assertSame( array(), $this->sent( $review, 'a-colour' ) );
		self::assertTrue( $this->offers->find( $a )['require_api_sync'], 'A live offer goes out with the new value.' );
	}

	public function test_value_outside_the_dictionary_is_skipped(): void {
		$a = $this->offer( self::CAT_A );

		$plan = $this->service()->plan( array( $a ), array( $this->change( 'set', array( 'Granatowy' ) ) ) );

		self::assertSame( 'skip', $plan['rows'][0]['result'] );
		self::assertSame( 0, $plan['changes'] );
	}

	public function test_cleared_value_stays_cleared_when_the_product_has_one(): void {
		$this->map( 'a-colour', 'tax:' . self::TAXONOMY );
		$a = $this->offer( self::CAT_A, array(), OfferStatus::PUBLISHED, 'Niebieski' );
		self::assertSame( array( 'A-BLUE' ), $this->sent( $a, 'a-colour' ) );

		$this->service()->apply( array( $a ), array( $this->change( 'clear' ) ) );

		self::assertSame( array(), $this->sent( $a, 'a-colour' ) );
	}

	public function test_restore_follows_the_product_again(): void {
		$this->map( 'a-colour', 'tax:' . self::TAXONOMY );
		$a = $this->offer( self::CAT_A, array( 'a-colour' => array( 'Czerwony' ) ), OfferStatus::PUBLISHED, 'Niebieski' );
		self::assertSame( array( 'A-RED' ), $this->sent( $a, 'a-colour' ) );

		$this->service()->apply( array( $a ), array( $this->change( 'restore' ) ) );

		self::assertSame( array( 'A-BLUE' ), $this->sent( $a, 'a-colour' ) );
	}

	public function test_map_saves_the_source_in_every_category_and_the_offers_follow_it(): void {
		$a = $this->offer( self::CAT_A, array( 'a-colour' => array( 'Czerwony' ) ), OfferStatus::PUBLISHED, 'Niebieski' );
		$b = $this->offer( self::CAT_B, array(), OfferStatus::PUBLISHED, 'Niebieski' );
		$change = array( $this->change( 'map', array(), 'tax:' . self::TAXONOMY ) );

		self::assertCount( 2, $this->service()->plan( array( $a, $b ), $change )['mappings'] );

		$result = $this->service()->apply( array( $a, $b ), $change );

		self::assertSame( 2, $result['mappings'] );
		self::assertSame( array( 'A-BLUE' ), $this->sent( $a, 'a-colour' ) );
		self::assertSame( array( 'B-BLUE' ), $this->sent( $b, 'b-colour' ) );
	}

	public function test_attribute_missing_in_a_category_is_skipped_with_a_reason(): void {
		$b = $this->offer( self::CAT_B );

		$plan = $this->service()->plan( array( $b ), array( array( 'key' => 'kod producenta|STRING', 'op' => 'set', 'values' => array( 'X-1' ), 'source' => '' ) ) );

		self::assertSame( 'skip', $plan['rows'][0]['result'] );
		self::assertNotSame( '', $plan['rows'][0]['reason'] );
	}

	/**
	 * DoD performance check: the largest allowed selection (200 offers), two attributes each, applied in one
	 * request without a timeout.
	 */
	public function test_two_hundred_offers_are_applied_in_one_request(): void {
		$ids = array();
		for ( $i = 0; $i < BulkAttributeEditService::MAX_OFFERS; $i++ ) {
			$ids[] = $this->offer( self::CAT_A, array( 'a-colour' => array( 'Niebieski' ) ) );
		}
		$changes = array(
			$this->change( 'set', array( 'Czerwony' ) ),
			array(
				'key'    => 'kod producenta|STRING',
				'op'     => 'set',
				'values' => array( 'KP-1' ),
				'source' => '',
			),
		);

		$started = microtime( true );
		$result  = $this->service()->apply( $ids, $changes );
		$elapsed = microtime( true ) - $started;

		self::assertSame( 400, $result['changed'] );
		self::assertLessThan( 30.0, $elapsed, sprintf( 'Applying took %.1f s.', $elapsed ) );
		fwrite( STDERR, sprintf( "\nBulk attribute edit: 200 offers x 2 attributes applied in %.2f s\n", $elapsed ) );
	}

	public function test_screen_lists_the_attributes_and_previews_the_changes(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$a     = $this->offer( self::CAT_A, array( 'a-colour' => array( 'Niebieski' ) ) );
		$token = BulkAttributeScreen::store_selection( array( $a ) );

		$_GET['token'] = $token;
		$html          = $this->render();

		self::assertStringContainsString( 'value="kolor|DICTIONARY"', $html );
		self::assertStringContainsString( 'value="kod producenta|STRING"', $html );
		self::assertStringNotContainsString( 'inpost_vh_bulk_attributes_apply', $html, 'No apply button before a preview.' );

		$_POST = array(
			'inpost_vh_preview' => '1',
			'_wpnonce'          => wp_create_nonce( 'inpost_vh_bulk_attributes_preview' ),
			'ops'               => array(
				array(
					'enabled' => '1',
					'key'     => 'kolor|DICTIONARY',
					'op'      => 'set',
					'values'  => array( 'Czerwony' ),
				),
			),
		);
		$_REQUEST = $_POST;
		$html     = $this->render();

		self::assertStringContainsString( 'inpost_vh_bulk_attributes_apply', $html );
		self::assertMatchesRegularExpression( '/<td>Niebieski<\/td><td>Czerwony<\/td>/', $html );

		$_GET     = array();
		$_POST    = array();
		$_REQUEST = array();
	}

	private function render(): string {
		ob_start();
		$this->get( BulkAttributeScreen::class )->render();

		return (string) ob_get_clean();
	}

	/**
	 * A change of the "Kolor" group.
	 *
	 * @param string   $op     Operation.
	 * @param string[] $values Values.
	 * @param string   $source Source.
	 *
	 * @return array<string, mixed>
	 */
	private function change( string $op, array $values = array(), string $source = '' ): array {
		return array(
			'key'    => 'kolor|DICTIONARY',
			'op'     => $op,
			'values' => $values,
			'source' => $source,
		);
	}

	/**
	 * An offer with manual values.
	 *
	 * @param string                  $category Category.
	 * @param array<string, string[]> $values   Manual values by attribute uuid.
	 * @param string                  $status   Status at InPost.
	 * @param string                  $colour   Product's colour term, '' for none.
	 */
	private function offer( string $category, array $values = array(), string $status = OfferStatus::PUBLISHED, string $colour = '' ): int {
		$product = new \WC_Product_Simple();
		$product->set_name( 'Kubek bulk' );
		$product->set_regular_price( '10.00' );
		$product->save();

		if ( '' !== $colour ) {
			$term = term_exists( $colour, self::TAXONOMY ) ?: wp_insert_term( $colour, self::TAXONOMY );
			wp_set_object_terms( $product->get_id(), array( (int) $term['term_id'] ), self::TAXONOMY );
		}

		$offer_id = $this->offers->create(
			array(
				'product_id' => $product->get_id(),
				'is_draft'   => 0,
			)
		);
		$this->offers->save_local( $offer_id, array( 'inpost_category_id' => $category ) );
		$this->offers->save_satellite( $offer_id, 'product', array( 'name' => 'Kubek bulk' ) );
		$this->offers->save_remote(
			$offer_id,
			array(
				'status'          => $status,
				'inpost_offer_id' => 'off-bulk-' . $offer_id,
			)
		);

		$rows = array();
		foreach ( $values as $uuid => $list ) {
			$rows[] = array(
				'inpost_attribute_id' => $uuid,
				'attribute_id'        => $this->attributes[ $uuid ],
				'values'              => $list,
				'value_source'        => 'manual',
			);
		}
		$this->offers->replace_attributes( $offer_id, $category, $rows, $this->language() );

		return $offer_id;
	}

	/**
	 * What the payload sends for an attribute.
	 *
	 * @param int    $offer_id Offer.
	 * @param string $uuid     Attribute.
	 *
	 * @return string[]
	 */
	private function sent( int $offer_id, string $uuid ): array {
		$this->get( AttributeMappingRepository::class )->flush_cache();
		$offer   = $this->offers->load_aggregate( $offer_id );
		$payload = $this->get( OfferPayloadBuilder::class )->build( $offer, wc_get_product( (int) $offer['product_id'] ) );

		return array_column( (array) ( $payload['product']['attributes'] ?? array() ), 'values', 'id' )[ $uuid ] ?? array();
	}

	/**
	 * Map an attribute to a shop source.
	 *
	 * @param string $uuid Attribute.
	 * @param string $key  Source key.
	 */
	private function map( string $uuid, string $key ): void {
		global $wpdb;

		$wpdb->update( Schema::table( Schema::CATEGORY_ATTRIBUTE ), array( 'shop_attribute_key' => $key ), array( 'entity_id' => $this->relations[ $uuid ] ) );
		$this->get( AttributeMappingRepository::class )->flush_cache();
	}

	/**
	 * An attribute of a category, with its dictionary.
	 *
	 * @param string                $category Category.
	 * @param string                $uuid     Attribute id.
	 * @param string                $name     Name.
	 * @param string                $type     Type.
	 * @param array<string, string> $options  Option id => label.
	 */
	private function attribute( string $category, string $uuid, string $name, string $type, array $options ): void {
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
				'category_mapping_id' => 1,
				'inpost_attribute_id' => $this->attributes[ $uuid ],
				'shop_attribute_key'  => null,
				'required'            => 0,
				'is_active'           => 1,
			)
		);
		$this->relations[ $uuid ] = (int) $wpdb->insert_id;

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

	private function service(): BulkAttributeEditService {
		return $this->get( BulkAttributeEditService::class );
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
