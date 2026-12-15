<?php
/**
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Tests\Unit\Organization;

use Inpost\VonHalsky\Organization\OrganizationRepository;
use Inpost\VonHalsky\Tests\Support\FakeWpdb;
use PHPUnit\Framework\TestCase;

/**
 * Covers upsert_many()'s dedup/validation and, most importantly, deactivate_missing()'s refusal to treat
 * an empty listing as "deactivate everything" — the guard documented directly on that method against an
 * upstream call failure masquerading as "the account has no organizations".
 */
final class OrganizationRepositoryTest extends TestCase {

	private FakeWpdb $wpdb;
	private OrganizationRepository $repository;

	protected function setUp(): void {
		parent::setUp();

		$this->wpdb       = new FakeWpdb();
		$GLOBALS['wpdb']  = $this->wpdb;
		$this->repository = new OrganizationRepository();
	}

	public function test_find_rejects_a_blank_id_without_a_query(): void {
		self::assertNull( $this->repository->find( '' ) );
		self::assertEmpty( $this->wpdb->calls );
	}

	public function test_upsert_many_skips_rows_without_an_organization_id(): void {
		$this->wpdb->rows_affected = 1;

		$affected = $this->repository->upsert_many(
			array(
				array( 'organization_id' => 'org-1', 'name' => 'Acme' ),
				array( 'name' => 'No id' ),
			)
		);

		$prepared = $this->wpdb->calls_to( 'prepare' );
		self::assertCount( 1, $prepared, 'Only the row with an id should reach the INSERT.' );
		self::assertSame( 1, $affected );
	}

	public function test_upsert_many_with_nothing_usable_does_not_touch_the_database(): void {
		self::assertSame( 0, $this->repository->upsert_many( array( array( 'name' => 'No id' ) ) ) );
		self::assertEmpty( $this->wpdb->calls );
	}

	public function test_upsert_many_normalises_is_active_to_an_integer_and_preserves_first_seen_created_at(): void {
		$this->repository->upsert_many( array( array( 'organization_id' => 'org-1', 'is_active' => true ) ) );

		$row = $this->wpdb->calls_to( 'prepare' )[0]['args'][1];
		self::assertContains( 1, $row );

		// created_at is never in the ON DUPLICATE KEY UPDATE list; the SQL text is the only place that is
		// verifiable from here.
		$sql = $this->wpdb->calls_to( 'prepare' )[0]['args'][0];
		self::assertMatchesRegularExpression( '/ON DUPLICATE KEY UPDATE(?!.*`created_at`)/s', $sql );
	}

	public function test_deactivate_missing_refuses_an_empty_listing(): void {
		// An empty upstream listing is ambiguous (no access vs. a failed call) and must not be read as
		// "deactivate every organization we know about".
		self::assertSame( 0, $this->repository->deactivate_missing( array() ) );
		self::assertEmpty( $this->wpdb->calls );
	}

	public function test_deactivate_missing_excludes_the_seen_ids(): void {
		$this->wpdb->next_query_result = 3;

		$affected = $this->repository->deactivate_missing( array( 'org-1', 'org-2' ) );

		self::assertSame( 3, $affected );
		$prepared = $this->wpdb->calls_to( 'prepare' );
		self::assertStringContainsString( 'is_active = 1 AND organization_id NOT IN', $prepared[0]['args'][0] );
		self::assertSame( array( 'org-1', 'org-2' ), array_slice( $prepared[0]['args'][1], 2 ) );
	}

	public function test_select_options_skips_a_blank_id_and_labels_by_name(): void {
		$this->wpdb->next_get_results = array(
			array( 'organization_id' => 'org-1234567890', 'name' => 'Acme' ),
			array( 'organization_id' => '', 'name' => 'Ignored' ),
			array( 'organization_id' => 'org-2', 'name' => '' ),
		);

		$options = $this->repository->select_options();

		self::assertSame(
			array(
				'org-1234567890' => 'Acme (org-1234…)',
				'org-2'          => 'org-2',
			),
			$options
		);
	}

	public function test_count_and_last_cached_at_read_through_get_var(): void {
		$this->wpdb->next_get_var = 4;
		self::assertSame( 4, $this->repository->count() );

		$this->wpdb->next_get_var = '2026-01-02 03:04:05';
		self::assertSame( '2026-01-02 03:04:05', $this->repository->last_cached_at() );
	}
}
