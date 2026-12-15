<?php
/**
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Tests\Integration\Admin;

use Inpost\VonHalsky\Admin\Menu;
use Inpost\VonHalsky\Plugin;
use Inpost\VonHalsky\Providers;

/**
 * Boots the admin-only wiring the way wp-admin does.
 *
 * The admin hooks are registered only when is_admin() is true at boot, which no other test reaches. A screen
 * wired to a method it does not have (OrdersScreen::register) therefore passed every suite and took down all
 * of wp-admin with a fatal "must be a valid callback" on staging.
 */
final class AdminScreensTest extends \WP_UnitTestCase {

	public function setUp(): void {
		parent::setUp();

		require_once ABSPATH . 'wp-admin/includes/plugin.php';

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		set_current_screen( 'dashboard' );

		Providers::hooks( Plugin::instance()->container() );
	}

	public function tearDown(): void {
		set_current_screen( 'front' );
		parent::tearDown();
	}

	public function test_every_admin_hook_of_the_plugin_is_callable(): void {
		global $wp_filter;

		$checked = 0;

		foreach ( array( 'admin_menu', 'admin_init' ) as $hook ) {
			foreach ( $wp_filter[ $hook ]->callbacks ?? array() as $callbacks ) {
				foreach ( $callbacks as $callback ) {
					$function = $callback['function'];

					if ( ! is_array( $function ) || ! is_object( $function[0] ) || ! str_starts_with( get_class( $function[0] ), 'Inpost\\VonHalsky\\' ) ) {
						continue;
					}

					self::assertTrue( is_callable( $function ), sprintf( '%s::%s() is hooked to %s but is not callable.', get_class( $function[0] ), $function[1], $hook ) );
					++$checked;
				}
			}
		}

		self::assertGreaterThan( 10, $checked );
	}

	public function test_admin_menu_declares_every_screen(): void {
		global $wp_filter, $menu, $submenu;

		$menu    = array();
		$submenu = array();

		// Only the plugin's own callbacks, in hook priority order: WooCommerce's admin_menu handlers expect a
		// fully booted wp-admin that this suite does not have.
		$callbacks = $wp_filter['admin_menu']->callbacks;
		ksort( $callbacks );

		foreach ( $callbacks as $at_priority ) {
			foreach ( $at_priority as $callback ) {
				$function = $callback['function'];

				if ( is_array( $function ) && is_object( $function[0] ) && str_starts_with( get_class( $function[0] ), 'Inpost\\VonHalsky\\' ) ) {
					call_user_func( $function );
				}
			}
		}

		$slugs = array_column( $submenu[ Menu::SLUG ] ?? array(), 2 );

		foreach ( array( Menu::PAGE_OFFERS, Menu::PAGE_ORDERS, Menu::PAGE_EVENTS, Menu::PAGE_CATEGORY_MAPPING, Menu::PAGE_ATTRIBUTE_MAPPING, Menu::PAGE_STATUS, Menu::PAGE_SETTINGS ) as $page ) {
			self::assertContains( $page, $slugs );
		}
	}
}
