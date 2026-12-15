<?php
/**
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Tests\Integration\Sync;

use Inpost\VonHalsky\Config\Settings;
use Inpost\VonHalsky\Db\Schema;
use Inpost\VonHalsky\Mapping\CategoryLinkRepository;
use Inpost\VonHalsky\Plugin;
use Inpost\VonHalsky\Sync\AttributeSyncService;
use Inpost\VonHalsky\Sync\AttributeUpserter;
use Inpost\VonHalsky\Sync\SyncRunRepository;

/**
 * The first attribute sync fetches every InPost leaf category; later syncs only refresh the mapped ones.
 */
final class AttributeSyncScopeTest extends \WP_UnitTestCase {

	private string $language;
	private int $linked;
	private int $unlinked;

	public function setUp(): void {
		parent::setUp();

		global $wpdb;

		$this->language = ( new Settings() )->api_language();
		delete_option( AttributeSyncService::FULL_PENDING_OPTION . $this->language );

		// Older runs of other tests must not make this one look like a later sync.
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET is_active = 0 WHERE lang = %s', Schema::table( Schema::ATTRIBUTE ), $this->language ) );

		// Created in this order so the unlinked leaf has the lower id: ordering by id alone would put it first.
		$this->unlinked = $this->leaf( 'cat-scope-unlinked' );
		$this->linked   = $this->leaf( 'cat-scope-linked' );

		$term = wp_insert_term( 'Test VH zakres atrybutów', 'product_cat' );
		( new CategoryLinkRepository() )->replace_links( $this->linked, array( (int) $term['term_id'] ) );
	}

	public function tearDown(): void {
		delete_option( AttributeSyncService::FULL_PENDING_OPTION . $this->language );
		parent::tearDown();
	}

	public function test_first_sync_without_attributes_covers_every_leaf(): void {
		self::assertSame( AttributeSyncService::SCOPE_ALL, $this->service()->scope_for( $this->language ) );
	}

	public function test_later_sync_only_refreshes_mapped_leaves(): void {
		$this->attribute();

		self::assertSame( AttributeSyncService::SCOPE_MAPPED, $this->service()->scope_for( $this->language ) );
	}

	public function test_interrupted_first_sync_stays_full(): void {
		$this->attribute();
		update_option( AttributeSyncService::FULL_PENDING_OPTION . $this->language, '1', false );

		self::assertSame( AttributeSyncService::SCOPE_ALL, $this->service()->scope_for( $this->language ) );
	}

	public function test_full_run_takes_unmapped_leaves_too_mapped_first(): void {
		$ids = array_column( $this->upserter()->pending_leaves( $this->language, '2000-01-01 00:00:00', 1000, true ), 'entity_id' );

		self::assertContains( $this->unlinked, $ids );
		self::assertLessThan( array_search( $this->unlinked, $ids, true ), array_search( $this->linked, $ids, true ), 'Mapped leaves come first.' );
	}

	public function test_refresh_run_skips_unmapped_leaves(): void {
		$ids = array_column( $this->upserter()->pending_leaves( $this->language, '2000-01-01 00:00:00', 1000 ), 'entity_id' );

		self::assertContains( $this->linked, $ids );
		self::assertNotContains( $this->unlinked, $ids );
	}

	public function test_finished_full_run_clears_the_pending_flag(): void {
		update_option( AttributeSyncService::FULL_PENDING_OPTION . $this->language, '1', false );
		$run_id = ( new SyncRunRepository() )->start( SyncRunRepository::TYPE_ATTRIBUTES, $this->language, 'batching', array( 'scope' => AttributeSyncService::SCOPE_ALL ) );
		self::assertNotNull( $run_id );

		$this->service()->run_finalise( (int) $run_id );

		self::assertFalse( get_option( AttributeSyncService::FULL_PENDING_OPTION . $this->language ) );
	}

	/**
	 * An active leaf category.
	 *
	 * @param string $id InPost id.
	 */
	private function leaf( string $id ): int {
		global $wpdb;

		$wpdb->insert(
			Schema::table( Schema::CATEGORY_MAPPING ),
			array(
				'inpost_category_id' => $id,
				'name'               => $id,
				'level'              => 1,
				'is_leaf'            => 1,
				'is_active'          => 1,
				'language'           => $this->language,
			)
		);

		return (int) $wpdb->insert_id;
	}

	/**
	 * One active attribute, so the store is no longer empty.
	 */
	private function attribute(): void {
		global $wpdb;

		$wpdb->insert(
			Schema::table( Schema::ATTRIBUTE ),
			array(
				'inpost_attribute_id' => 'attr-scope-' . wp_generate_password( 6, false ),
				'name'                => 'Kolor',
				'type'                => 'STRING',
				'lang'                => $this->language,
				'expected_value'      => 'ONE',
				'description'         => '',
				'is_active'           => 1,
			)
		);
	}

	private function service(): AttributeSyncService {
		return Plugin::instance()->container()->get( AttributeSyncService::class );
	}

	private function upserter(): AttributeUpserter {
		return Plugin::instance()->container()->get( AttributeUpserter::class );
	}
}
