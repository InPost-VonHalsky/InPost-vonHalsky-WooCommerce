<?php
/**
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Tests\Unit\Mapping;

use Inpost\VonHalsky\Mapping\AttributeMappingRepository;
use Inpost\VonHalsky\Mapping\ShopAttributeProvider;
use Inpost\VonHalsky\Tests\Support\FakeWpdb;
use PHPUnit\Framework\TestCase;

/**
 * Covers the read-shape derivation in for_category() (is_mapped/has_dictionary/required), the two-pass
 * resolve_option_id() lookup (merchant mapping, label, then id-as-value fallback) that OfferPayloadBuilder depends on,
 * and copy_mappings()'s "fill gaps unless overwrite" rule.
 */
final class AttributeMappingRepositoryTest extends TestCase {

	private FakeWpdb $wpdb;
	private AttributeMappingRepository $repository;

	protected function setUp(): void {
		parent::setUp();

		$this->wpdb       = new FakeWpdb();
		$GLOBALS['wpdb']  = $this->wpdb;
		$this->repository = new AttributeMappingRepository( new ShopAttributeProvider() );
	}

	public function test_for_category_rejects_a_blank_category_id_without_a_query(): void {
		self::assertSame( array(), $this->repository->for_category( '', 'pl' ) );
		self::assertEmpty( $this->wpdb->calls );
	}

	public function test_for_category_derives_is_mapped_and_has_dictionary(): void {
		$this->wpdb->get_results_queue = array(
			array(
				array(
					'relation_id' => '1', 'required' => '1', 'shop_attribute_key' => 'core:sku',
					'category_mapping_id' => '9', 'attribute_id' => '5', 'inpost_attribute_id' => 'attr-1',
					'name' => 'Kolor', 'type' => 'DICTIONARY', 'expected_value' => 'ONE', 'description' => '',
				),
				array(
					'relation_id' => '2', 'required' => '0', 'shop_attribute_key' => '',
					'category_mapping_id' => '9', 'attribute_id' => '6', 'inpost_attribute_id' => 'attr-2',
					'name' => 'Material', 'type' => 'TEXT_VALUE', 'expected_value' => 'NULL_OR_ONE', 'description' => '',
				),
			),
			// The follow-up dictionaries_for() query.
			array(),
		);

		$attributes = $this->repository->for_category( 'cat-1', 'pl' );

		self::assertTrue( $attributes[0]['required'] );
		self::assertTrue( $attributes[0]['is_mapped'] );
		self::assertSame( 'SKU', $attributes[0]['shop_attribute_label'] );
		self::assertFalse( $attributes[1]['required'] );
		self::assertFalse( $attributes[1]['is_mapped'] );
	}

	public function test_unmapped_required_keeps_only_required_and_unmapped(): void {
		$this->wpdb->get_results_queue = array(
			array(
				array( 'relation_id' => '1', 'required' => '1', 'shop_attribute_key' => '', 'attribute_id' => '5', 'inpost_attribute_id' => 'a1', 'name' => 'A', 'type' => 't', 'expected_value' => 'ONE', 'description' => '' ),
				array( 'relation_id' => '2', 'required' => '1', 'shop_attribute_key' => 'core:sku', 'attribute_id' => '6', 'inpost_attribute_id' => 'a2', 'name' => 'B', 'type' => 't', 'expected_value' => 'ONE', 'description' => '' ),
				array( 'relation_id' => '3', 'required' => '0', 'shop_attribute_key' => '', 'attribute_id' => '7', 'inpost_attribute_id' => 'a3', 'name' => 'C', 'type' => 't', 'expected_value' => 'NULL_OR_ONE', 'description' => '' ),
			),
			array(),
		);

		$unmapped = $this->repository->unmapped_required( 'cat-1', 'pl' );

		self::assertCount( 1, $unmapped );
		self::assertSame( 'a1', $unmapped[0]['inpost_attribute_id'] );
	}

	public function test_set_mapping_rejects_a_non_positive_relation_id(): void {
		self::assertFalse( $this->repository->set_mapping( 0, 'core:sku' ) );
		self::assertEmpty( $this->wpdb->calls );
	}

	public function test_set_mapping_rejects_an_invalid_key(): void {
		self::assertFalse( $this->repository->set_mapping( 1, 'attr:' ) );
		self::assertEmpty( $this->wpdb->calls );
	}

	public function test_set_mapping_stores_a_blank_key_as_null_to_clear_it(): void {
		$this->wpdb->next_update_result = 1;

		self::assertTrue( $this->repository->set_mapping( 1, '' ) );

		$row = $this->wpdb->calls_to( 'update' )[0]['args'][1];
		self::assertNull( $row['shop_attribute_key'] );
	}

	public function test_set_mappings_counts_saved_and_rejected(): void {
		$this->wpdb->next_update_result = 1;

		$result = $this->repository->set_mappings( array( 1 => 'core:sku', 0 => 'core:name' ) );

		self::assertSame( array( 'saved' => 1, 'rejected' => 1 ), $result );
	}

	public function test_copy_mappings_short_circuits_when_the_target_category_has_no_attributes(): void {
		$this->wpdb->next_get_results = array();

		$result = $this->repository->copy_mappings( 'cat-a', 'cat-b', 'pl' );

		self::assertSame( array( 'copied' => 0, 'skipped' => 0 ), $result );
	}

	/**
	 * InPost can define a separate attribute per category under the same name, so an id-only copy between
	 * "Proszki do prania" and "Zele i proszki do zmywarki" copied nothing.
	 */
	public function test_copy_mappings_falls_back_to_a_unique_name_and_type(): void {
		$row = static fn( int $relation, string $uuid, string $name, string $type, string $key ): array => array(
			'relation_id' => (string) $relation, 'required' => '0', 'shop_attribute_key' => $key, 'category_mapping_id' => '1',
			'attribute_id' => (string) $relation, 'inpost_attribute_id' => $uuid, 'name' => $name, 'type' => $type,
			'expected_value' => 'ANY', 'description' => '',
		);

		$this->wpdb->get_results_queue = array(
			array(
				$row( 1, 's-zapach', 'Zapach', 'TEXT_VALUE', 'core:sku' ),
				$row( 2, 's-kod', 'Kod producenta', 'TEXT_VALUE', 'core:name' ),
				$row( 3, 'shared-kolor', 'Kolor', 'TEXT_VALUE', 'core:name' ),
				$row( 4, 's-smak-1', 'Smak', 'TEXT_VALUE', 'core:sku' ),
				$row( 5, 's-smak-2', 'Smak', 'TEXT_VALUE', 'core:name' ),
			),
			array(),
			array(
				$row( 11, 't-zapach', ' zapach', 'TEXT_VALUE', '' ),
				$row( 12, 't-kod', 'Kod producenta', 'NUMERIC', '' ),
				$row( 13, 'shared-kolor', 'Barwa', 'TEXT_VALUE', '' ),
				$row( 14, 't-smak', 'Smak', 'TEXT_VALUE', '' ),
			),
			array(),
		);
		$this->wpdb->next_update_result = 1;

		$result = $this->repository->copy_mappings( 'cat-powders', 'cat-dishwasher', 'pl' );

		$updated = array();
		foreach ( $this->wpdb->calls_to( 'update' ) as $call ) {
			$updated[ $call['args'][2]['entity_id'] ] = $call['args'][1]['shop_attribute_key'];
		}

		self::assertSame( array( 'copied' => 2, 'skipped' => 0 ), $result );
		// Same name and type -> copied; same id under another name -> copied; a different type or a name
		// that two source attributes share -> left alone.
		self::assertSame( array( 11 => 'core:sku', 13 => 'core:name' ), $updated );
	}

	/**
	 * ANY accepts none, one or many values, so a WooCommerce attribute with "gluten, laktoza" must go out
	 * whole; only single-valued kinds are cut to the first value.
	 */
	public function test_mapped_values_keep_every_value_only_where_the_attribute_takes_many(): void {
		$product = new class() extends \WC_Product {
			/** @return string[] */
			public function get_meta( string $key, bool $single = true ): array {
				return array( 'gluten', 'laktoza' );
			}
		};

		$definition = static fn( string $uuid, string $expected ): array => array(
			'inpost_attribute_id' => $uuid,
			'attribute_id'        => 7,
			'expected_value'      => $expected,
			'shop_attribute_key'  => 'meta:_allergens',
		);

		$rows = $this->repository->mapped_values(
			array( $definition( 'any', 'ANY' ), $definition( 'at-least-one', 'AT_LEAST_ONE' ), $definition( 'null-or-one', 'NULL_OR_ONE' ), $definition( 'one', 'ONE' ) ),
			$product
		);

		self::assertSame(
			array(
				'any'          => array( 'gluten', 'laktoza' ),
				'at-least-one' => array( 'gluten', 'laktoza' ),
				'null-or-one'  => array( 'gluten' ),
				'one'          => array( 'gluten' ),
			),
			array_column( $rows, 'values', 'inpost_attribute_id' )
		);
	}

	public function test_resolve_option_id_returns_null_for_a_non_positive_attribute_or_blank_value(): void {
		self::assertNull( $this->repository->resolve_option_id( 0, 'Czerwony', 'pl' ) );
		self::assertNull( $this->repository->resolve_option_id( 5, '  ', 'pl' ) );
		self::assertEmpty( $this->wpdb->calls );
	}

	public function test_resolve_option_id_matches_by_label_first(): void {
		$this->queue_dictionary();

		self::assertSame( 'opt-red', $this->repository->resolve_option_id( 5, ' czerwony ', 'pl' ) );
	}

	public function test_resolve_option_id_falls_back_to_matching_the_stored_option_id_itself(): void {
		$this->queue_dictionary();

		self::assertSame( 'opt-red', $this->repository->resolve_option_id( 5, 'opt-red', 'pl' ) );
	}

	public function test_resolve_option_id_returns_null_when_nothing_matches(): void {
		$this->queue_dictionary();

		self::assertNull( $this->repository->resolve_option_id( 5, 'nope', 'pl' ) );
	}

	/**
	 * GOKINT-1138: the merchant's value mapping wins over the label.
	 */
	public function test_resolve_option_id_uses_the_merchants_value_mapping(): void {
		$this->queue_dictionary(
			array(
				array(
					'shop_value_key'              => 'granatowy',
					'shop_value'                  => 'Granatowy',
					'inpost_dictionary_option_id' => 'opt-blue',
				),
			)
		);

		self::assertSame( 'opt-blue', $this->repository->resolve_option_id( 5, 'GRANATOWY', 'pl' ) );
	}

	public function test_resolve_option_id_reads_the_dictionary_once_per_request(): void {
		$this->queue_dictionary();

		$this->repository->resolve_option_id( 5, 'Czerwony', 'pl' );
		$this->repository->resolve_option_id( 5, 'Niebieski', 'pl' );

		self::assertCount( 2, $this->wpdb->calls_to( 'get_results' ), 'One dictionary and one value map query.' );
	}

	/**
	 * Queue the dictionary of attribute 5 (red, blue) and its value mapping.
	 *
	 * @param array<int, array<string, string>> $value_map Value map rows.
	 */
	private function queue_dictionary( array $value_map = array() ): void {
		$this->wpdb->get_results_queue = array(
			array(
				array(
					'attribute_entity_id'         => '5',
					'inpost_dictionary_option_id' => 'opt-red',
					'value'                       => 'Czerwony',
				),
				array(
					'attribute_entity_id'         => '5',
					'inpost_dictionary_option_id' => 'opt-blue',
					'value'                       => 'Niebieski',
				),
			),
			$value_map,
		);
	}

	public function test_dictionaries_for_with_no_ids_short_circuits(): void {
		self::assertSame( array(), $this->repository->dictionaries_for( array( 0, 0 ), 'pl' ) );
		self::assertEmpty( $this->wpdb->calls );
	}

	public function test_dictionaries_for_groups_options_by_attribute_id(): void {
		$this->wpdb->next_get_results = array(
			array( 'attribute_entity_id' => '5', 'inpost_dictionary_option_id' => 'opt-red', 'value' => 'Czerwony' ),
			array( 'attribute_entity_id' => '5', 'inpost_dictionary_option_id' => 'opt-green', 'value' => 'Zielony' ),
			array( 'attribute_entity_id' => '6', 'inpost_dictionary_option_id' => 'opt-x', 'value' => 'X' ),
		);

		$grouped = $this->repository->dictionaries_for( array( 5, 6 ), 'pl' );

		self::assertCount( 2, $grouped[5] );
		self::assertCount( 1, $grouped[6] );
		self::assertSame( array( 'option_id' => 'opt-red', 'value' => 'Czerwony' ), $grouped[5][0] );
	}
}
