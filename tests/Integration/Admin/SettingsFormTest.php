<?php
/**
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Tests\Integration\Admin;

use Inpost\VonHalsky\Admin\Screen\SettingsScreen;
use Inpost\VonHalsky\Config\Settings;
use Inpost\VonHalsky\Plugin;

/**
 * The settings form and the sanitizer must agree on which switches exist.
 *
 * The sanitizer treats a yes/no setting missing from the submitted form as an unticked checkbox. A switch the
 * form does not render is therefore turned off by every save, with no way back from the panel: that is how
 * the name fallback for catalogue hints went dark on a shop whose settings had been saved once.
 */
final class SettingsFormTest extends \WP_UnitTestCase {

	public function test_every_yes_no_setting_has_a_field_on_the_form(): void {
		$screen = Plugin::instance()->container()->get( SettingsScreen::class );
		$fields = array();

		foreach ( $screen->sections() as $section ) {
			$fields += $section['fields'] ?? array();
		}

		foreach ( Settings::defaults() as $key => $default ) {
			if ( is_bool( $default ) ) {
				self::assertArrayHasKey( $key, $fields, sprintf( 'Setting "%s" is a yes/no switch with no field on the form, so every save turns it off.', $key ) );
			}
		}
	}
}
