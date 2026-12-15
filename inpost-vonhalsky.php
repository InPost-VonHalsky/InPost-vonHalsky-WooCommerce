<?php
/**
 * Plugin Name:       InPost VonHalsky
 * Plugin URI:        https://inpost.pl/
 * Description:       Integracja WooCommerce z marketplace InPost (InPost Buy): synchronizacja kategorii i atrybutów, mapowanie, oferty, zamówienia i zdarzenia.
 * Version:           1.0.0
 * Requires at least: 6.5
 * Requires PHP:      8.1
 * Requires Plugins:  woocommerce
 * Author:            InPost
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       inpost-vonhalsky
 * Domain Path:       /languages
 * Update URI:        false
 *
 * WC requires at least: 8.0
 * WC tested up to:      11.1
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

if ( defined( 'INPOST_VH_VERSION' ) ) {
	return;
}

const INPOST_VH_VERSION     = '1.0.0';
const INPOST_VH_DB_VERSION  = '1.1.3';
const INPOST_VH_PLUGIN_FILE = __FILE__;

define( 'INPOST_VH_PATH', plugin_dir_path( __FILE__ ) );
define( 'INPOST_VH_URL', plugin_dir_url( __FILE__ ) );
define( 'INPOST_VH_BASENAME', plugin_basename( __FILE__ ) );

/**
 * Commit this copy was built from, written to build.php by the Docker image build; empty in a git checkout.
 * The Status screen shows it, so a deployment can be matched to the code it actually serves.
 */
define( 'INPOST_VH_BUILD', is_readable( INPOST_VH_PATH . 'build.php' ) ? (string) ( require INPOST_VH_PATH . 'build.php' ) : '' );

/**
 * Minimum supported dependency versions. Checked by Requirements.
 */
const INPOST_VH_MIN_PHP = '8.1';
const INPOST_VH_MIN_WP  = '6.5';
const INPOST_VH_MIN_WC  = '8.0';

/**
 * Autoloaders.
 *
 * `vendor/` holds only Action Scheduler, which must NOT be prefixed: WooCommerce ships its own copy
 * and Action Scheduler's loader deliberately serves the newest registered version site-wide. A
 * prefixed copy would register a second, invisible scheduler with its own tables and runner, so
 * actions scheduled by one would never be executed by the other.
 *
 * `vendor-prefixed/` holds the InPost SDK, Guzzle, PSR interfaces and league/oauth2-client, all
 * prefixed to Inpost\VonHalsky\Vendor\ by PHP-Scoper so they cannot collide with another plugin's
 * copy of the same libraries.
 */
foreach ( array( 'vendor-prefixed/autoload.php', 'vendor/autoload.php' ) as $inpost_vh_autoload ) {
	if ( is_readable( INPOST_VH_PATH . $inpost_vh_autoload ) ) {
		require_once INPOST_VH_PATH . $inpost_vh_autoload;
	}
}
unset( $inpost_vh_autoload );

/**
 * Own PSR-4 autoloader.
 *
 * Hand-rolled rather than delegating to Composer so the plugin stays functional when only
 * `composer install --no-dev` has been run for the vendor tree, and so activation errors are
 * reportable instead of fatal.
 */
spl_autoload_register(
	static function ( string $class_name ): void {
		if ( ! str_starts_with( $class_name, 'Inpost\\VonHalsky\\' ) ) {
			return;
		}
		// Vendor classes are handled by the scoped Composer autoloader.
		if ( str_starts_with( $class_name, 'Inpost\\VonHalsky\\Vendor\\' ) ) {
			return;
		}

		$relative = substr( $class_name, strlen( 'Inpost\\VonHalsky\\' ) );
		$path     = INPOST_VH_PATH . 'src/' . str_replace( '\\', '/', $relative ) . '.php';

		if ( is_readable( $path ) ) {
			require_once $path;
		}
	}
);

/**
 * Declare HPOS (custom order tables) compatibility.
 *
 * Must run on before_woocommerce_init. The plugin never touches $wpdb->posts or post meta for
 * orders, so this declaration is accurate rather than optimistic.
 */
add_action(
	'before_woocommerce_init',
	static function (): void {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility(
				'custom_order_tables',
				INPOST_VH_PLUGIN_FILE,
				true
			);
		}
	}
);

/**
 * Load bundled Action Scheduler as early as possible so its version negotiation sees us.
 */
add_action(
	'plugins_loaded',
	static function (): void {
		$as = INPOST_VH_PATH . 'vendor/woocommerce/action-scheduler/action-scheduler.php';
		if ( is_readable( $as ) ) {
			require_once $as;
		}
	},
	0
);

/**
 * Boot. Priority 20 so WooCommerce (priority 10 territory) is fully loaded and its version is known.
 */
add_action(
	'plugins_loaded',
	static function (): void {
		\Inpost\VonHalsky\Plugin::instance()->boot();
	},
	20
);

register_activation_hook( __FILE__, array( \Inpost\VonHalsky\Db\Activator::class, 'activate' ) );
register_deactivation_hook( __FILE__, array( \Inpost\VonHalsky\Db\Deactivator::class, 'deactivate' ) );
