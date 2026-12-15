<?php
/**
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Tests\Unit\Config;

use Inpost\VonHalsky\Config\Settings;
use Inpost\VonHalsky\Config\SettingsSanitizer;
use PHPUnit\Framework\TestCase;

/**
 * Covers the image URL override rule in SettingsSanitizer (https-only, public host, rejected -> '').
 */
final class SettingsSanitizerTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();

		$GLOBALS['inpost_vh_test_options']         = array();
		$GLOBALS['inpost_vh_test_settings_errors'] = array();
	}

	private function sanitize( string $key, string $value ): mixed {
		$clean = ( new SettingsSanitizer( new Settings() ) )->sanitize( array( $key => $value ) );

		return $clean[ $key ];
	}

	public function test_override_accepts_public_https_url(): void {
		self::assertSame(
			'https://cdn.example.com/placeholder.png',
			$this->sanitize( Settings::IMAGE_OVERRIDE_URL, '  https://cdn.example.com/placeholder.png ' )
		);
		self::assertSame( array(), $GLOBALS['inpost_vh_test_settings_errors'] );
	}

	/**
	 * @return array<string, array{0: string}>
	 */
	public function rejected_overrides(): array {
		return array(
			'http'           => array( 'http://cdn.example.com/x.png' ),
			'no scheme'      => array( 'cdn.example.com/x.png' ),
			'ftp'            => array( 'ftp://cdn.example.com/x.png' ),
			'localhost https' => array( 'https://localhost/x.png' ),
			'private ip'     => array( 'https://192.168.1.10/x.png' ),
			'garbage'        => array( 'not a url at all' ),
			'over 2048 chars' => array( 'https://cdn.example.com/' . str_repeat( 'a', 2048 ) ),
		);
	}

	/**
	 * @dataProvider rejected_overrides
	 */
	public function test_override_rejects_invalid_url( string $value ): void {
		self::assertSame( '', $this->sanitize( Settings::IMAGE_OVERRIDE_URL, $value ) );
	}

	public function test_override_empty_input_stays_empty_without_error(): void {
		self::assertSame( '', $this->sanitize( Settings::IMAGE_OVERRIDE_URL, '' ) );
		self::assertSame( array(), $GLOBALS['inpost_vh_test_settings_errors'] );
	}

	public function test_invalid_override_registers_settings_error(): void {
		$this->sanitize( Settings::IMAGE_OVERRIDE_URL, 'http://cdn.example.com/x.png' );

		self::assertCount( 1, $GLOBALS['inpost_vh_test_settings_errors'] );
		self::assertSame( Settings::OPTION, $GLOBALS['inpost_vh_test_settings_errors'][0]['setting'] );
		self::assertSame( 'error', $GLOBALS['inpost_vh_test_settings_errors'][0]['type'] );
	}

	public function test_other_url_settings_unchanged(): void {
		self::assertSame(
			'https://cdn.example.com',
			$this->sanitize( Settings::IMAGE_BASE_URL, 'https://cdn.example.com/' )
		);
	}
}
