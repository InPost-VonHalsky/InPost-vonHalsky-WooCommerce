<?php
/**
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Tests\Integration\Db;

use Inpost\VonHalsky\Config\Settings;
use Inpost\VonHalsky\Db\Schema;
use Inpost\VonHalsky\Db\Upgrader;
use Inpost\VonHalsky\Log\Logger;

/**
 * Installs synced before 1.0.2 stored ANY attributes as required, which blocked offers on fields InPost
 * does not require. The upgrade must clear exactly those and leave real requirements alone.
 */
final class AnyRequiredMigrationTest extends \WP_UnitTestCase {

	public function test_upgrade_from_1_0_1_unrequires_any_attributes_only(): void {
		global $wpdb;

		Schema::install();

		$any = $this->attribute( 'attr-any', 'ANY' );
		$one = $this->attribute( 'attr-one', 'ONE' );

		$any_relation = $this->relation( 'cat-sweets', $any );
		$one_relation = $this->relation( 'cat-sweets', $one );

		( new Upgrader( new Logger( new Settings() ) ) )->run( '1.0.1' );

		self::assertSame( '0', $this->required( Schema::CATEGORY_ATTRIBUTE, $any_relation ) );
		self::assertSame( '1', $this->required( Schema::CATEGORY_ATTRIBUTE, $one_relation ) );
		self::assertSame( '0', $this->required( Schema::ATTRIBUTE, $any ) );
		self::assertSame( '1', $this->required( Schema::ATTRIBUTE, $one ) );
		self::assertSame( INPOST_VH_DB_VERSION, (string) get_option( Schema::VERSION_OPTION ) );
		self::assertSame( '', (string) $wpdb->last_error );
	}

	/**
	 * Insert a required attribute row.
	 *
	 * @param string $uuid     Attribute UUID.
	 * @param string $expected expectedValue.
	 */
	private function attribute( string $uuid, string $expected ): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- test fixture.
		$wpdb->insert(
			Schema::table( Schema::ATTRIBUTE ),
			array(
				'inpost_attribute_id' => $uuid,
				'name'                => $uuid,
				'type'                => 'TEXT_VALUE',
				'lang'                => 'pl',
				'expected_value'      => $expected,
				'required'            => 1,
			)
		);

		return (int) $wpdb->insert_id;
	}

	/**
	 * Insert a required category-attribute relation.
	 *
	 * @param string $category     Category UUID.
	 * @param int    $attribute_id Local attribute id.
	 */
	private function relation( string $category, int $attribute_id ): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- test fixture.
		$wpdb->insert(
			Schema::table( Schema::CATEGORY_ATTRIBUTE ),
			array(
				'inpost_category_id'  => $category,
				'category_mapping_id' => 1,
				'inpost_attribute_id' => $attribute_id,
				'required'            => 1,
			)
		);

		return (int) $wpdb->insert_id;
	}

	/**
	 * The stored required flag of one row.
	 *
	 * @param string $table Schema table constant.
	 * @param int    $id    entity_id.
	 */
	private function required( string $table, int $id ): string {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test assertion.
		return (string) $wpdb->get_var(
			$wpdb->prepare( 'SELECT required FROM %i WHERE entity_id = %d', Schema::table( $table ), $id )
		);
	}
}
