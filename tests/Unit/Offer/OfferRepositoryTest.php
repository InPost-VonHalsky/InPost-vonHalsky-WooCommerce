<?php
/**
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Tests\Unit\Offer;

use Inpost\VonHalsky\Config\Settings;
use Inpost\VonHalsky\Db\SchemaInspector;
use Inpost\VonHalsky\Db\Transaction;
use Inpost\VonHalsky\Log\Logger;
use Inpost\VonHalsky\Offer\OfferRepository;
use Inpost\VonHalsky\Offer\OfferStatus;
use Inpost\VonHalsky\Tests\Support\FakeWpdb;
use PHPUnit\Framework\TestCase;

/**
 * The class docblock states the one invariant that matters here: save_local() and save_remote() are two
 * separate write paths that must never merge, enforced by which columns each is allowed to touch — a
 * merchant's price edit must never lose to a stale sync, and a sync's status refresh must never be
 * clobbered back by a merchant's edit. These tests assert that boundary directly, plus the read/CRUD
 * paths around it.
 */
final class OfferRepositoryTest extends TestCase {

	private FakeWpdb $wpdb;
	private OfferRepository $repository;

	protected function setUp(): void {
		parent::setUp();

		$GLOBALS['inpost_vh_test_options'] = array();

		$this->wpdb       = new FakeWpdb();
		$GLOBALS['wpdb']  = $this->wpdb;
		$this->repository = new OfferRepository( new Transaction( new Logger( new Settings() ) ) );
	}

	public function test_create_applies_its_own_defaults_and_ignores_remote_only_fields(): void {
		$this->repository->create(
			array(
				'product_id' => 7,
				// Not a local column: create() must not let a caller seed the initial status.
				'status'     => 'PUBLISHED',
			)
		);

		$insert = $this->wpdb->calls_to( 'insert' );
		$row    = $insert[0]['args'][1];

		self::assertSame( 7, $row['product_id'] );
		self::assertSame( OfferStatus::DRAFT, $row['status'], 'create() must not accept a caller-supplied status.' );
		self::assertSame( 1, $row['is_draft'] );
		self::assertSame( OfferStatus::VALIDATION_PENDING, $row['inpost_validation_status'] );
	}

	public function test_save_local_ignores_remote_owned_columns(): void {
		$this->wpdb->next_update_result = 1;

		$this->repository->save_local(
			5,
			array(
				'shipping_time' => 3,
				// Remote-owned; save_local() must silently drop it rather than write it.
				'status'        => 'PUBLISHED',
				'synced_at'     => '2026-01-01 00:00:00',
			)
		);

		$update = $this->wpdb->calls_to( 'update' );
		$row    = $update[0]['args'][1];

		self::assertArrayHasKey( 'shipping_time', $row );
		self::assertArrayNotHasKey( 'status', $row );
		self::assertArrayNotHasKey( 'synced_at', $row );
	}

	public function test_save_remote_ignores_local_owned_columns(): void {
		$this->wpdb->next_update_result = 1;

		$this->repository->save_remote(
			5,
			array(
				'status'          => 'PUBLISHED',
				// Merchant-owned; save_remote() must not let a sync overwrite it.
				'shipping_time'   => 99,
				'product_id'      => 123,
			)
		);

		$update = $this->wpdb->calls_to( 'update' );
		$row    = $update[0]['args'][1];

		self::assertArrayHasKey( 'status', $row );
		self::assertArrayNotHasKey( 'shipping_time', $row );
		self::assertArrayNotHasKey( 'product_id', $row );
	}

	public function test_save_remote_allows_an_explicit_null_to_clear_a_column(): void {
		$this->wpdb->next_update_result = 1;

		$this->repository->save_remote( 5, array( 'inpost_offer_id' => null ) );

		$row = $this->wpdb->calls_to( 'update' )[0]['args'][1];
		self::assertArrayHasKey( 'inpost_offer_id', $row );
		self::assertNull( $row['inpost_offer_id'] );
	}

	public function test_save_local_drops_an_explicit_null_instead_of_writing_it(): void {
		$this->wpdb->next_update_result = 1;

		$written = $this->repository->save_local( 5, array( 'external_id' => null, 'shipping_time' => 2 ) );

		self::assertTrue( $written );
		$row = $this->wpdb->calls_to( 'update' )[0]['args'][1];
		self::assertArrayNotHasKey( 'external_id', $row );
	}

	public function test_save_local_with_nothing_to_write_is_a_no_op(): void {
		self::assertFalse( $this->repository->save_local( 5, array( 'status' => 'PUBLISHED' ) ) );
		self::assertEmpty( $this->wpdb->calls_to( 'update' ) );
	}

	public function test_save_local_rejects_a_non_positive_offer_id(): void {
		self::assertFalse( $this->repository->save_local( 0, array( 'shipping_time' => 1 ) ) );
		self::assertEmpty( $this->wpdb->calls );
	}

	public function test_save_validation_derives_the_verdict_from_the_issues_rather_than_trusting_the_caller(): void {
		$this->wpdb->next_update_result = 1;

		$this->repository->save_validation(
			9,
			array( array( 'severity' => 'warning' ), array( 'severity' => 'error' ) )
		);

		$row = $this->wpdb->calls_to( 'update' )[0]['args'][1];
		self::assertSame( OfferStatus::VALIDATION_ERRORS, $row['inpost_validation_status'] );
	}

	public function test_find_rejects_a_non_positive_id_without_a_query(): void {
		self::assertNull( $this->repository->find( 0 ) );
		self::assertEmpty( $this->wpdb->calls );
	}

	public function test_find_by_inpost_id_rejects_a_blank_id(): void {
		self::assertNull( $this->repository->find_by_inpost_id( '' ) );
		self::assertEmpty( $this->wpdb->calls );
	}

	public function test_hydrate_converts_flags_and_decodes_json_columns(): void {
		$this->wpdb->next_get_row = array(
			'entity_id'                => '3',
			'product_id'               => '10',
			'is_draft'                 => '0',
			'require_api_sync'         => '1',
			'command_retry_count'      => '2',
			'inpost_validation'        => '[{"field":"ean"}]',
			'inpost_rejection_reasons' => '',
		);

		$offer = $this->repository->find( 3 );

		self::assertSame( 3, $offer['entity_id'] );
		self::assertFalse( $offer['is_draft'] );
		self::assertTrue( $offer['require_api_sync'] );
		self::assertSame( array( array( 'field' => 'ean' ) ), $offer['inpost_validation'] );
		self::assertSame( array(), $offer['inpost_rejection_reasons'] );
	}

	public function test_save_satellite_rejects_an_unknown_key_and_an_empty_payload(): void {
		self::assertFalse( $this->repository->save_satellite( 5, 'not-a-satellite', array( 'a' => 1 ) ) );
		self::assertFalse( $this->repository->save_satellite( 5, 'price', array() ) );
		self::assertEmpty( $this->wpdb->calls );
	}

	public function test_save_satellite_stamps_created_at_only_when_the_schema_has_it(): void {
		$this->assertSatelliteCreatedAt( 'price', false );
		$this->assertSatelliteCreatedAt( 'product', true );
		$this->assertSatelliteCreatedAt( 'gpsr', false );
	}

	public function test_save_satellite_reports_database_failure_and_accepts_zero_row_duplicate_success(): void {
		$this->wpdb->next_query_result = false;

		self::assertFalse( $this->repository->save_satellite( 5, 'gpsr', array( 'batch_number' => 'B-1' ) ) );
		self::assertCount( 1, $this->wpdb->calls_to( 'query' ) );

		$this->wpdb->calls             = array();
		$this->wpdb->next_query_result = 0;

		self::assertTrue( $this->repository->save_satellite( 5, 'gpsr', array( 'batch_number' => 'B-1' ) ) );
	}

	public function test_save_gpsr_uses_only_columns_present_in_its_schema(): void {
		self::assertTrue(
			$this->repository->save_satellite(
				5,
				'gpsr',
				array(
					'batch_number' => 'B-1',
					'created_at'   => '2026-01-01 00:00:00',
				)
			)
		);

		$sql = $this->wpdb->calls_to( 'query' )[0]['args'][0];
		self::assertStringContainsString( '(`batch_number`,`offer_id`,`updated_at`)', $sql );
		self::assertStringNotContainsString( '`created_at`', $sql );
	}

	public function test_replace_manuals_deletes_old_rows_and_preserves_order(): void {
		update_option( SchemaInspector::ENGINE_OPTION, 'InnoDB' );

		$written = $this->repository->replace_manuals(
			5,
			array(
				array( 'title' => 'First manual', 'url' => 'https://example.com/first.pdf', 'sort_order' => 0 ),
				array( 'title' => 'Second manual', 'url' => 'https://example.com/second.pdf', 'sort_order' => 1 ),
			)
		);

		self::assertSame( 2, $written );
		$queries = array_map( static fn( array $call ): string => $call['args'][0], $this->wpdb->calls_to( 'query' ) );
		self::assertSame( 'START TRANSACTION', $queries[0] );
		self::assertStringContainsString( 'DELETE FROM', $queries[1] );
		self::assertStringContainsString( "'First manual'", $queries[2] );
		self::assertStringContainsString( "'Second manual'", $queries[3] );
		self::assertSame( 'COMMIT', $queries[4] );
	}

	public function test_replace_manuals_retains_over_limit_rows_for_validation(): void {
		update_option( SchemaInspector::ENGINE_OPTION, 'InnoDB' );
		$manuals = array_map(
			static fn( int $index ): array => array( 'title' => 'Manual ' . $index, 'url' => 'https://example.com/' . $index ),
			range( 1, 21 )
		);

		self::assertSame( 21, $this->repository->replace_manuals( 5, $manuals ) );
		self::assertCount( 24, $this->wpdb->calls_to( 'query' ) );
	}

	public function test_replace_manuals_rolls_back_when_an_insert_fails(): void {
		update_option( SchemaInspector::ENGINE_OPTION, 'InnoDB' );
		$this->wpdb->next_query_result = false;

		self::assertFalse( $this->repository->replace_manuals( 5, array( array( 'title' => 'Manual one', 'url' => 'https://example.com/one' ) ) ) );
		$queries = array_map( static fn( array $call ): string => $call['args'][0], $this->wpdb->calls_to( 'query' ) );
		self::assertContains( 'ROLLBACK', $queries );
		self::assertNotContains( 'COMMIT', $queries );
	}

	private function assertSatelliteCreatedAt( string $key, bool $expected ): void {
		$this->wpdb->calls = array();
		$data = match ( $key ) {
			'price'   => array( 'gross_price_amount' => '10.00' ),
			'product' => array( 'name' => 'Example' ),
			'gpsr'    => array( 'batch_number' => 'B-1' ),
		};
		self::assertTrue( $this->repository->save_satellite( 5, $key, $data ) );
		$sql = $this->wpdb->calls_to( 'query' )[0]['args'][0];
		self::assertSame( $expected, str_contains( $sql, '`created_at`' ) );
	}


	public function test_replace_attributes_short_circuits_when_the_offer_has_no_product_row(): void {
		$this->wpdb->next_get_var = 0;

		$written = $this->repository->replace_attributes( 5, 'cat-1', array( array( 'inpost_attribute_id' => 'a1' ) ), 'pl' );

		self::assertSame( 0, $written );
		self::assertEmpty( $this->wpdb->calls_to( 'query' ), 'No DELETE should run when the offer has no product row to key on.' );
	}

	public function test_replace_attributes_skips_rows_without_an_attribute_uuid(): void {
		$this->wpdb->next_get_var = 42;

		$written = $this->repository->replace_attributes(
			5,
			'cat-1',
			array(
				array( 'inpost_attribute_id' => 'a1', 'values' => array( 'x' ) ),
				array( 'values' => array( 'y' ) ),
			),
			'pl'
		);

		self::assertSame( 1, $written );
	}

	public function test_flag_for_sync_with_no_valid_ids_touches_nothing(): void {
		// Only 0 is filtered out here: a negative id survives array_filter() (it is truthy) and is then
		// absint()'d positive by Query::id_list(), so it is not a "no valid ids" case.
		self::assertSame( 0, $this->repository->flag_for_sync( array( 0, 0 ) ) );
		self::assertEmpty( $this->wpdb->calls );
	}

	public function test_replace_attributes_propagates_insert_failure(): void {
		$this->wpdb->next_get_var      = 42;
		$this->wpdb->next_query_result = false;

		$written = $this->repository->replace_attributes(
			5,
			'cat-1',
			array( array( 'inpost_attribute_id' => 'a1', 'values' => array( 'x' ) ) ),
			'pl'
		);

		self::assertFalse( $written );
	}

	public function test_flag_for_sync_sets_the_resync_flag_for_the_given_ids(): void {
		$this->wpdb->next_query_result = 2;

		self::assertSame( 2, $this->repository->flag_for_sync( array( 1, 2 ) ) );

		$prepared = $this->wpdb->calls_to( 'prepare' );
		self::assertStringContainsString( 'require_api_sync = 1', $prepared[0]['args'][0] );
	}

	public function test_find_ids_by_filter_with_an_empty_id_list_returns_empty_without_a_query(): void {
		self::assertSame( array(), $this->repository->find_ids_by_filter( array( 'ids' => array( 0, 0 ) ) ) );
		self::assertEmpty( $this->wpdb->calls );
	}

	public function test_status_counts_combines_the_group_by_and_the_grand_total(): void {
		$this->wpdb->next_get_results = array(
			array( 'status' => 'PUBLISHED', 'n' => '4' ),
			array( 'status' => 'DRAFT', 'n' => '1' ),
		);
		$this->wpdb->next_get_var = 5;

		self::assertSame(
			array( 'PUBLISHED' => 4, 'DRAFT' => 1, 'all' => 5 ),
			$this->repository->status_counts()
		);
	}

	public function test_delete_rejects_a_non_positive_id_without_opening_a_transaction(): void {
		self::assertFalse( $this->repository->delete( 0 ) );
		self::assertEmpty( $this->wpdb->calls );
	}

	public function test_delete_skips_the_attributes_table_when_the_offer_has_no_product_row(): void {
		// InnoDB probe short-circuited via the cached option, so Transaction::run() executes the
		// callback directly without needing a real information_schema round trip.
		update_option( SchemaInspector::ENGINE_OPTION, 'InnoDB' );

		$this->wpdb->next_get_var       = 0; // offer_product_id() finds nothing.
		$this->wpdb->next_query_result  = 1;

		self::assertTrue( $this->repository->delete( 9 ) );

		$deleted_tables = array_map(
			static fn( array $c ): string => $c['args'][0],
			$this->wpdb->calls_to( 'query' )
		);

		self::assertCount( 0, array_filter( $deleted_tables, static fn( string $sql ): bool => str_contains( $sql, 'inpost_offer_attributes' ) ) );
	}
}
