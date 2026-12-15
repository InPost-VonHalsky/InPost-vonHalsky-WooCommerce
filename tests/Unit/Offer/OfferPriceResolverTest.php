<?php
/**
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Tests\Unit\Offer;

use Inpost\VonHalsky\Config\Settings;
use Inpost\VonHalsky\Config\SettingsSanitizer;
use Inpost\VonHalsky\Offer\OfferPriceResolver;
use PHPUnit\Framework\TestCase;

/**
 * GOKINT-1139: the InPost price from the shop price, a % change and a rounding, or a manual price.
 */
final class OfferPriceResolverTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();

		$GLOBALS['inpost_vh_test_options']         = array();
		$GLOBALS['inpost_vh_test_settings_errors'] = array();
	}

	/**
	 * @dataProvider calculations
	 */
	public function test_calculate( float $price, float $percent, string $rounding, float $expected ): void {
		self::assertSame( $expected, OfferPriceResolver::calculate( $price, $percent, $rounding ) );
	}

	/**
	 * @return array<string, array{float, float, string, float}>
	 */
	public static function calculations(): array {
		return array(
			'defaults keep the shop price'        => array( 100.0, 0.0, OfferPriceResolver::ROUNDING_NONE, 100.0 ),
			'acceptance: +10% and ,99'            => array( 100.0, 10.0, OfferPriceResolver::ROUNDING_X99, 109.99 ),
			'+10% without rounding'               => array( 100.0, 10.0, OfferPriceResolver::ROUNDING_NONE, 110.0 ),
			',99 rounds up within the zloty'      => array( 104.5, 0.0, OfferPriceResolver::ROUNDING_X99, 104.99 ),
			',99 keeps a ,99 price'               => array( 49.99, 0.0, OfferPriceResolver::ROUNDING_X99, 49.99 ),
			'-5% to whole zloty'                  => array( 99.99, -5.0, OfferPriceResolver::ROUNDING_INTEGER, 95.0 ),
			'whole zloty rounds half up'          => array( 10.5, 0.0, OfferPriceResolver::ROUNDING_INTEGER, 11.0 ),
			'lowest percent'                      => array( 100.0, -90.0, OfferPriceResolver::ROUNDING_NONE, 10.0 ),
			'highest percent'                     => array( 100.0, 500.0, OfferPriceResolver::ROUNDING_NONE, 600.0 ),
			'grosze stay grosze'                  => array( 19.9, 2.5, OfferPriceResolver::ROUNDING_NONE, 20.4 ),
			'rounding never makes a price free'   => array( 0.3, 0.0, OfferPriceResolver::ROUNDING_INTEGER, 0.3 ),
			',99 of a price under one zloty'      => array( 0.5, 0.0, OfferPriceResolver::ROUNDING_X99, 0.99 ),
			'no price stays no price'             => array( 0.0, 10.0, OfferPriceResolver::ROUNDING_X99, 0.0 ),
		);
	}

	public function test_resolve_applies_the_settings_to_the_active_price(): void {
		$this->settings( array( Settings::PRICE_PERCENT => '10', Settings::PRICE_ROUNDING => 'x99' ) );

		$price = $this->resolver()->resolve( $this->product( '100', '120' ) );

		self::assertSame(
			array(
				'amount' => '109.99',
				'shop'   => '100.00',
				'mode'   => OfferPriceResolver::MODE_AUTO,
			),
			$price
		);
	}

	public function test_regular_price_source_ignores_a_running_sale(): void {
		$this->settings( array( Settings::PRICE_SOURCE => 'regular' ) );

		self::assertSame( '120.00', $this->resolver()->resolve( $this->product( '100', '120' ) )['amount'] );
	}

	public function test_regular_price_source_falls_back_to_the_active_price(): void {
		$this->settings( array( Settings::PRICE_SOURCE => 'regular' ) );

		self::assertSame( '100.00', $this->resolver()->resolve( $this->product( '100', '' ) )['amount'] );
	}

	public function test_manual_price_is_sent_as_it_is(): void {
		$this->settings( array( Settings::PRICE_PERCENT => '10', Settings::PRICE_ROUNDING => 'x99' ) );

		$price = $this->resolver()->resolve(
			$this->product( '100', '100' ),
			array(
				'price_mode'   => 'manual',
				'manual_price' => '79.5000',
			)
		);

		self::assertSame( '79.50', $price['amount'] );
		self::assertSame( '100.00', $price['shop'] );
		self::assertSame( OfferPriceResolver::MODE_MANUAL, $price['mode'] );
	}

	public function test_manual_mode_without_a_price_stays_automatic(): void {
		$price = $this->resolver()->resolve( $this->product( '100', '100' ), array( 'price_mode' => 'manual' ) );

		self::assertSame( OfferPriceResolver::MODE_AUTO, $price['mode'] );
		self::assertSame( '100.00', $price['amount'] );
	}

	public function test_percent_out_of_the_stored_range_is_clamped(): void {
		$this->settings( array( Settings::PRICE_PERCENT => '900' ) );

		self::assertSame( 500.0, $this->resolver()->percent() );
	}

	/**
	 * @dataProvider money_inputs
	 */
	public function test_parse_money( string $raw, ?string $expected ): void {
		self::assertSame( $expected, OfferPriceResolver::parse_money( $raw ) );
	}

	/**
	 * @return array<string, array{string, ?string}>
	 */
	public static function money_inputs(): array {
		return array(
			'comma'          => array( '49,99', '49.99' ),
			'dot'            => array( '49.9', '49.90' ),
			'thousands'      => array( '1 299,00', '1299.00' ),
			'whole'          => array( '15', '15.00' ),
			'zero'           => array( '0', null ),
			'negative'       => array( '-5', null ),
			'three decimals' => array( '1,999', null ),
			'text'           => array( 'abc', null ),
			'empty'          => array( '', null ),
		);
	}

	public function test_sanitizer_accepts_a_percent_with_a_comma(): void {
		$clean = ( new SettingsSanitizer( new Settings() ) )->sanitize( array( Settings::PRICE_PERCENT => '-2,50' ) );

		self::assertSame( '-2.5', $clean[ Settings::PRICE_PERCENT ] );
		self::assertSame( array(), $GLOBALS['inpost_vh_test_settings_errors'] );
	}

	public function test_sanitizer_keeps_the_stored_percent_when_out_of_range(): void {
		$this->settings( array( Settings::PRICE_PERCENT => '5' ) );

		$clean = ( new SettingsSanitizer( new Settings() ) )->sanitize( array( Settings::PRICE_PERCENT => '-95' ) );

		self::assertSame( '5', $clean[ Settings::PRICE_PERCENT ] );
		self::assertNotSame( array(), $GLOBALS['inpost_vh_test_settings_errors'] );
	}

	public function test_sanitizer_rejects_an_unknown_rounding(): void {
		$clean = ( new SettingsSanitizer( new Settings() ) )->sanitize( array( Settings::PRICE_ROUNDING => 'x95' ) );

		self::assertSame( OfferPriceResolver::ROUNDING_NONE, $clean[ Settings::PRICE_ROUNDING ] );
	}

	/**
	 * Store settings.
	 *
	 * @param array<string, mixed> $values Settings.
	 */
	private function settings( array $values ): void {
		$GLOBALS['inpost_vh_test_options'][ Settings::OPTION ] = $values;
	}

	private function resolver(): OfferPriceResolver {
		return new OfferPriceResolver( new Settings() );
	}

	private function product( string $price, string $regular ): \WC_Product {
		return new \WC_Product(
			1,
			0,
			array(),
			array(
				'_price'         => $price,
				'_regular_price' => $regular,
			)
		);
	}
}
