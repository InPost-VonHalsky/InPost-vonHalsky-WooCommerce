<?php
/**
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Tests\Unit\Sync;

use Inpost\VonHalsky\Config\Settings;
use Inpost\VonHalsky\Log\Logger;
use Inpost\VonHalsky\Sync\AttributeUpserter;
use Inpost\VonHalsky\Tests\Support\FakeWpdb;
use PHPUnit\Framework\TestCase;

final class AttributeUpserterTest extends TestCase {

	private FakeWpdb $wpdb;

	private AttributeUpserter $upserter;

	protected function setUp(): void {
		parent::setUp();

		$GLOBALS['inpost_vh_test_options'] = array();
		$this->wpdb                      = new FakeWpdb();
		$GLOBALS['wpdb']                 = $this->wpdb;
		$this->upserter                   = new AttributeUpserter( new Logger( new Settings() ) );
	}

	public function test_pending_leaves_query_is_limited_to_mapped_shop_categories(): void {
		$this->wpdb->next_get_results = array(
			array(
				'entity_id'          => '12',
				'inpost_category_id' => 'leaf-12',
			),
		);

		$leaves = $this->upserter->pending_leaves( 'pl', '2026-01-01 00:00:00', 25 );

		self::assertSame(
			array( array( 'entity_id' => 12, 'inpost_category_id' => 'leaf-12' ) ),
			$leaves
		);
		$query = $this->wpdb->calls_to( 'get_results' )[0]['args'][0];
		self::assertStringContainsString( 'OR EXISTS (SELECT 1 FROM %i l WHERE l.mapping_id = c.entity_id)', $query );
		self::assertSame( 0, $this->wpdb->calls_to( 'prepare' )[0]['args'][1][2], 'A refresh run keeps the linked-only filter.' );
	}

	/**
	 * The first sync covers every leaf, linked ones first.
	 */
	public function test_pending_leaves_of_a_full_run_cover_every_leaf_mapped_first(): void {
		$this->wpdb->next_get_results = array();

		$this->upserter->pending_leaves( 'pl', '2026-01-01 00:00:00', 25, true );

		$prepare = $this->wpdb->calls_to( 'prepare' )[0]['args'];
		self::assertSame( 1, $prepare[1][2], 'A full run lifts the linked-only filter.' );
		self::assertStringContainsString( 'ORDER BY EXISTS (SELECT 1 FROM %i l2 WHERE l2.mapping_id = c.entity_id) DESC', $prepare[0] );
	}

	public function test_orphan_retirement_preserves_relations_for_unmapped_categories(): void {
		$this->wpdb->get_var_queue     = array( 1, 1 );
		$this->wpdb->next_query_result = 1;

		$this->upserter->deactivate_orphans( 'pl', '2026-01-01 00:00:00' );

		$updates = $this->wpdb->calls_to( 'query' );
		self::assertCount( 2, $updates );
		self::assertStringContainsString( 'AND NOT EXISTS (', $this->wpdb->calls_to( 'get_var' )[0]['args'][0] );
		self::assertStringContainsString( 'EXISTS (SELECT 1 FROM %i l WHERE l.mapping_id = c.entity_id)', $updates[1]['args'][0] );
	}
}
