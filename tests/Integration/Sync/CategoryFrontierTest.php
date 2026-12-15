<?php
/**
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Tests\Integration\Sync;

use Inpost\VonHalsky\Db\Schema;
use Inpost\VonHalsky\Sync\CategoryFrontier;

/**
 * A re-sync must expand depth-limited branches again.
 *
 * The API returns three levels per request. On the second sync of a shop the level-4 rows from the first run
 * were still in the table, the frontier counted them as "already expanded", nothing below level 3 was fetched,
 * and the final batch retired every deeper category — on stage 3191 of 9155, including the mapped ones.
 */
final class CategoryFrontierTest extends \WP_UnitTestCase {

	private const RUN_STARTED = '2026-09-23 20:56:49';

	public function test_children_from_a_previous_run_do_not_hide_a_branch_from_the_frontier(): void {
		$branch = $this->category( 'branch-l3', 3, false, self::RUN_STARTED );
		$this->category( 'child-l4', 4, true, '2026-09-23 10:40:00', $branch );

		$frontier = new CategoryFrontier();

		self::assertSame( array( 'branch-l3' ), array_column( $frontier->next( 'pl', 3, self::RUN_STARTED ), 'inpost_category_id' ) );
		self::assertSame( 3, $frontier->next_pending_level( 'pl', 0, self::RUN_STARTED ) );
	}

	public function test_a_branch_whose_children_were_stored_by_this_run_is_expanded(): void {
		$branch = $this->category( 'branch-l3', 3, false, self::RUN_STARTED );
		$this->category( 'child-l4', 4, true, '2026-09-23 20:57:03', $branch );

		$frontier = new CategoryFrontier();

		self::assertSame( array(), $frontier->next( 'pl', 3, self::RUN_STARTED ) );
		self::assertNull( $frontier->next_pending_level( 'pl', 0, self::RUN_STARTED ) );
	}

	private function category( string $id, int $level, bool $leaf, string $synced_at, ?int $parent = null ): int {
		global $wpdb;

		$wpdb->insert(
			Schema::table( Schema::CATEGORY_MAPPING ),
			array(
				'inpost_category_id' => $id,
				'name'               => $id,
				'parent_id'          => $parent,
				'level'              => $level,
				'is_leaf'            => $leaf ? 1 : 0,
				'is_active'          => 1,
				'language'           => 'pl',
				'created_at'         => $synced_at,
				'updated_at'         => $synced_at,
				'synced_at'          => $synced_at,
			)
		);

		return (int) $wpdb->insert_id;
	}
}
