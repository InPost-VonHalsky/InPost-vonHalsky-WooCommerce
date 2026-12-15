<?php
/**
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Tests\Integration;

/**
 * Verifies the integration harness itself: real WordPress, real WooCommerce, real MySQL, and the plugin
 * loaded. If this fails, nothing else in tests/Integration can be trusted either.
 */
final class SmokeTest extends \WP_UnitTestCase {

	public function test_wordpress_is_really_loaded(): void {
		self::assertTrue( function_exists( 'wp_insert_post' ) );
	}

	public function test_woocommerce_is_active(): void {
		self::assertTrue( class_exists( '\WC_Order' ) );
		self::assertTrue( function_exists( 'wc_create_order' ) );
	}

	public function test_plugin_classes_autoload(): void {
		self::assertTrue( class_exists( \Inpost\VonHalsky\Db\Schema::class ) );
	}

	public function test_wpdb_is_a_real_database_connection(): void {
		global $wpdb;

		self::assertNotNull( $wpdb->get_var( 'SELECT 1' ) );
	}
}
