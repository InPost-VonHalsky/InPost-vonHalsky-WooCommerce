<?php
/**
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Tests\Unit\Mapping;

use Inpost\VonHalsky\Mapping\CategoryLinkRepository;
use Inpost\VonHalsky\Tests\Support\FakeWpdb;
use PHPUnit\Framework\TestCase;

/**
 * Covers the many-to-many link table directly (resolve_for_product(), which also walks WordPress term
 * ancestry, is out of scope for this framework-free suite) and resolve_for_terms()'s depth ordering, which
 * is what makes a product in both a parent and a child shop category offer the more specific InPost
 * category first.
 */
final class CategoryLinkRepositoryTest extends TestCase {

	private FakeWpdb $wpdb;
	private CategoryLinkRepository $repository;

	protected function setUp(): void {
		parent::setUp();

		$this->wpdb       = new FakeWpdb();
		$GLOBALS['wpdb']  = $this->wpdb;
		$this->repository = new CategoryLinkRepository();
	}

	public function test_term_ids_for_rejects_a_non_positive_mapping_id(): void {
		self::assertSame( array(), $this->repository->term_ids_for( 0 ) );
		self::assertEmpty( $this->wpdb->calls );
	}

	public function test_term_ids_for_casts_every_id_to_int(): void {
		$this->wpdb->next_get_col = array( '3', '7' );

		self::assertSame( array( 3, 7 ), $this->repository->term_ids_for( 1 ) );
	}

	public function test_replace_links_keeps_links_that_stay_and_deletes_only_the_rest(): void {
		$written = $this->repository->replace_links( 1, array( 3, 3, -1, 0, 4 ) );

		// De-duplicated and filtered of non-positive ids, counted as links stored (not MySQL affected rows).
		self::assertSame( 2, $written );

		$queries = array_map( static fn( array $call ): string => (string) $call['args'][0], $this->wpdb->calls_to( 'query' ) );
		self::assertStringContainsString( 'INSERT INTO', $queries[0] );
		self::assertStringContainsString( 'DELETE FROM', $queries[1] );

		// The DELETE spares exactly the ids just stored.
		$delete = array_values( array_filter( $this->wpdb->calls_to( 'prepare' ), static fn( array $call ): bool => str_starts_with( (string) $call['args'][0], 'DELETE FROM' ) ) );
		self::assertStringContainsString( 'NOT IN (%d,%d)', $delete[0]['args'][0] );
		self::assertSame( array( 3, 4 ), array_slice( $delete[0]['args'][1], -2 ) );
	}

	/**
	 * Delete-then-insert wiped every link of the category when the insert failed, while the screen reported
	 * success; offers in those shop categories silently lost their InPost category.
	 */
	public function test_a_failed_insert_leaves_the_existing_links_untouched(): void {
		$this->wpdb->next_query_result = false;

		self::assertFalse( $this->repository->replace_links( 1, array( 3, 4 ) ) );

		foreach ( $this->wpdb->calls_to( 'query' ) as $call ) {
			self::assertStringNotContainsString( 'DELETE FROM', (string) $call['args'][0] );
		}
	}

	public function test_replace_links_with_no_term_ids_still_clears_existing_links(): void {
		$written = $this->repository->replace_links( 1, array() );

		self::assertSame( 0, $written );
		self::assertCount( 1, $this->wpdb->calls_to( 'query' ), 'The DELETE must still run even with no new links to add.' );
	}

	public function test_replace_links_rejects_a_non_positive_mapping_id(): void {
		self::assertSame( 0, $this->repository->replace_links( 0, array( 1, 2 ) ) );
		self::assertEmpty( $this->wpdb->calls );
	}

	public function test_delete_for_mapping_and_delete_for_term_reject_non_positive_ids(): void {
		self::assertSame( 0, $this->repository->delete_for_mapping( 0 ) );
		self::assertSame( 0, $this->repository->delete_for_term( 0 ) );
		self::assertEmpty( $this->wpdb->calls );
	}

	public function test_resolve_for_terms_with_no_term_ids_short_circuits(): void {
		self::assertSame( array(), $this->repository->resolve_for_terms( array( 0 ), 'pl' ) );
		self::assertEmpty( $this->wpdb->calls );
	}

	public function test_resolve_for_terms_orders_by_depth_then_by_name(): void {
		$this->wpdb->next_get_results = array(
			array( 'entity_id' => 1, 'inpost_category_id' => 'cat-shallow', 'name' => 'Elektronika', 'term_id' => 10 ),
			array( 'entity_id' => 2, 'inpost_category_id' => 'cat-deep', 'name' => 'Telefony', 'term_id' => 20 ),
		);

		$results = $this->repository->resolve_for_terms(
			array( 10, 20 ),
			'pl',
			array( 10 => 0, 20 => 2 ),
			array( 10 => 'Elektronika', 20 => 'Telefony' )
		);

		self::assertSame( 'cat-deep', $results[0]['inpost_category_id'], 'The deeper (more specific) shop term must sort first.' );
		self::assertSame( 2, $results[0]['depth'] );
		self::assertSame( 'cat-shallow', $results[1]['inpost_category_id'] );
	}

	public function test_resolve_for_terms_only_queries_active_leaf_categories(): void {
		$this->repository->resolve_for_terms( array( 5 ), 'pl' );

		$prepared = $this->wpdb->calls_to( 'prepare' )[0]['args'][0];
		self::assertStringContainsString( 'is_active = 1 AND c.is_leaf = 1', $prepared );
	}

	public function test_product_is_mapped_reflects_whether_any_category_resolved(): void {
		// product_is_mapped() delegates to resolve_for_product(), which needs WordPress term functions;
		// verified indirectly is out of scope here (see the class docblock). This asserts the
		// zero-product-id short circuit that resolve_for_product() itself performs.
		self::assertFalse( $this->repository->product_is_mapped( 0, 'pl' ) );
	}

	public function test_count_reads_through_get_var(): void {
		$this->wpdb->next_get_var = 12;

		self::assertSame( 12, $this->repository->count() );
	}
}
