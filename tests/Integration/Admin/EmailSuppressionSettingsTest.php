<?php
/**
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Tests\Integration\Admin;

use Inpost\VonHalsky\Config\Settings;
use Inpost\VonHalsky\Config\SettingsSanitizer;
use Inpost\VonHalsky\Emails\EmailControl;

/**
 * Defaults and the sanitizer must agree with EmailControl::NEVER_SUPPRESS.
 *
 * The three lists drifted apart once: customer_new_account was defaulted and offered as "blocked" while
 * EmailControl always let it through, so the setting silently did nothing.
 */
final class EmailSuppressionSettingsTest extends \WP_UnitTestCase {

	public function test_defaults_never_list_an_unsuppressible_email(): void {
		$defaults = Settings::defaults()[ Settings::DISABLED_EMAIL_IDS ];

		$this->assertSame( array(), array_values( array_intersect( $defaults, EmailControl::NEVER_SUPPRESS ) ) );
	}

	public function test_sanitizer_strips_every_unsuppressible_email(): void {
		$input = array( Settings::DISABLED_EMAIL_IDS => array_merge( array( 'customer_note' ), EmailControl::NEVER_SUPPRESS ) );

		$clean = ( new SettingsSanitizer( new Settings() ) )->sanitize( $input );

		$this->assertSame( array( 'customer_note' ), $clean[ Settings::DISABLED_EMAIL_IDS ] );
	}
}
