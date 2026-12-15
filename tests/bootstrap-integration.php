<?php
/**
 * PHPUnit bootstrap for the integration suite.
 *
 * Unlike tests/bootstrap.php (framework-free stubs, no WordPress), this loads a REAL WordPress core +
 * WooCommerce + MySQL, via the wp-phpunit/wp-phpunit test library. It only works run from inside the
 * `wordpress` service of docker-compose.yml — see tests/wp-tests-config.php for why.
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

require dirname( __DIR__ ) . '/vendor/autoload.php';

define( 'WP_TESTS_CONFIG_FILE_PATH', __DIR__ . '/wp-tests-config.php' );

$wp_phpunit_dir = getenv( 'WP_PHPUNIT__DIR' );

if ( false === $wp_phpunit_dir || ! is_dir( $wp_phpunit_dir ) ) {
	fwrite( STDERR, "WP_PHPUNIT__DIR is not set; is wp-phpunit/wp-phpunit installed?\n" );
	exit( 1 );
}

require $wp_phpunit_dir . '/includes/functions.php';

/**
 * Load WooCommerce and this plugin the same way a real site would, before WordPress finishes loading —
 * tests_add_filter() on muplugins_loaded is wp-phpunit's hook for "activate this plugin for the run".
 */
tests_add_filter(
	'muplugins_loaded',
	static function (): void {
		require WP_PLUGIN_DIR . '/woocommerce/woocommerce.php';
		require dirname( __DIR__ ) . '/inpost-vonhalsky.php';
	}
);

/*
 * Neither WooCommerce nor this plugin were activated through WordPress's real activation hooks above —
 * they were just require()'d on muplugins_loaded, so their tables/options do not exist yet. Install both
 * once per test run, the same as a fresh site would on first activation. This must happen before 'init'
 * fires (WooCommerce's own init hook queries its tables via WC_Post_Types::register_taxonomies() and
 * WooCommerce::load_webhooks(), which errors if they don't exist yet) — 'init' fires inside the
 * includes/bootstrap.php require below, so installing after it returns is too late. WooCommerce's own
 * PHPUnit bootstrap installs on 'setup_theme' for the same reason: it runs after plugins are loaded but
 * still before 'init'.
 */
tests_add_filter(
	'setup_theme',
	static function (): void {
		\WC_Install::install();
		\Inpost\VonHalsky\Db\Activator::activate();
	}
);

require $wp_phpunit_dir . '/includes/bootstrap.php';
