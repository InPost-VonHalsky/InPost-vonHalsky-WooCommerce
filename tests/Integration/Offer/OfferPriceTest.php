<?php
/**
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Tests\Integration\Offer;

use Inpost\VonHalsky\Config\Settings;
use Inpost\VonHalsky\Offer\OfferCreationService;
use Inpost\VonHalsky\Offer\OfferJobs;
use Inpost\VonHalsky\Offer\OfferPriceRecalculator;
use Inpost\VonHalsky\Offer\OfferRepository;
use Inpost\VonHalsky\Offer\OfferStatus;
use Inpost\VonHalsky\Offer\ProductHooks;
use Inpost\VonHalsky\Plugin;
use Inpost\VonHalsky\Scheduler\Scheduler;

/**
 * GOKINT-1139: the InPost price follows the price settings; a manual price follows nothing.
 */
final class OfferPriceTest extends \WP_UnitTestCase {

	private OfferRepository $offers;

	public function setUp(): void {
		parent::setUp();

		$this->offers = $this->get( OfferRepository::class );
		as_unschedule_all_actions( OfferJobs::HOOK_RECALCULATE_PRICES, array(), Scheduler::GROUP );
	}

	public function tearDown(): void {
		delete_option( Settings::OPTION );
		$this->get( Settings::class )->flush();
		as_unschedule_all_actions( OfferJobs::HOOK_RECALCULATE_PRICES, array(), Scheduler::GROUP );
		parent::tearDown();
	}

	public function test_draft_gets_the_price_from_the_settings(): void {
		$this->set_prices( '10', 'x99' );
		$product  = $this->product( '100' );
		$offer_id = $this->offers->create( array( 'product_id' => $product->get_id() ) );

		$this->get( OfferCreationService::class )->fill_from_product( $offer_id, $product, '' );

		$price = $this->offers->price_row( $offer_id );
		self::assertSame( '109.99', $this->money( $price['gross_price_amount'] ) );
		self::assertSame( '100.00', $this->money( $price['shop_price'] ) );
	}

	public function test_settings_change_reprices_automatic_offers_and_flags_only_changed_live_ones(): void {
		$live      = $this->live_offer( $this->product( '100' ), '100.00' );
		$draft     = $this->offers->create( array( 'product_id' => $this->product( '50' )->get_id() ) );
		$unchanged = $this->live_offer( $this->product( '9.99' ), '9.99' );
		$this->offers->save_satellite( $draft, 'price', array( 'gross_price_amount' => '50.00' ) );

		// x99 leaves 9.99 at 9.99, so that offer must not be resent.
		$this->set_prices( '0', 'x99' );
		$this->set_prices( '10', 'x99' );

		self::assertSame( '109.99', $this->money( $this->offers->price_row( $live )['gross_price_amount'] ) );
		self::assertTrue( $this->offers->find( $live )['require_api_sync'] );
		self::assertSame( '54.99', $this->money( $this->offers->price_row( $draft )['gross_price_amount'] ) );
		self::assertFalse( $this->offers->find( $draft )['require_api_sync'], 'A draft is not at InPost.' );
		self::assertSame( '10.99', $this->money( $this->offers->price_row( $unchanged )['gross_price_amount'] ) );
	}

	public function test_settings_change_leaves_manual_prices_alone(): void {
		$offer_id = $this->live_offer( $this->product( '100' ), '100.00' );
		$this->offers->save_satellite(
			$offer_id,
			'price',
			array(
				'price_mode'         => 'manual',
				'manual_price'       => '89.00',
				'gross_price_amount' => '89.00',
			)
		);

		$this->set_prices( '25', 'integer' );

		self::assertSame( '89.00', $this->money( $this->offers->price_row( $offer_id )['gross_price_amount'] ) );
		self::assertFalse( $this->offers->find( $offer_id )['require_api_sync'] );
	}

	public function test_shop_price_change_does_not_touch_a_manual_price(): void {
		$product  = $this->product( '100' );
		$offer_id = $this->live_offer( $product, '89.00' );
		$this->offers->save_satellite(
			$offer_id,
			'price',
			array(
				'price_mode'   => 'manual',
				'manual_price' => '89.00',
			)
		);
		$hooks = $this->get( ProductHooks::class );
		$hooks->evaluate( $product->get_id() );
		$this->offers->save_remote( $offer_id, array( 'require_api_sync' => 0 ) );

		$product->set_regular_price( '150' );
		$product->save();
		$hooks->evaluate( $product->get_id() );

		$price = $this->offers->price_row( $offer_id );
		self::assertSame( '89.00', $this->money( $price['gross_price_amount'] ) );
		self::assertSame( '150.00', $this->money( $price['shop_price'] ) );
		self::assertFalse( $this->offers->find( $offer_id )['require_api_sync'] );
	}

	public function test_shop_price_change_reprices_an_automatic_offer_through_the_settings(): void {
		$this->set_prices( '10', 'none' );
		$product  = $this->product( '100' );
		$offer_id = $this->live_offer( $product, '110.00' );
		$hooks    = $this->get( ProductHooks::class );
		$hooks->evaluate( $product->get_id() );
		$this->offers->save_remote( $offer_id, array( 'require_api_sync' => 0 ) );

		$product->set_regular_price( '200' );
		$product->save();
		$hooks->evaluate( $product->get_id() );

		self::assertSame( '220.00', $this->money( $this->offers->price_row( $offer_id )['gross_price_amount'] ) );
		self::assertTrue( $this->offers->find( $offer_id )['require_api_sync'] );
	}

	/**
	 * WooCommerce starts a scheduled sale from its own cron (wc_scheduled_sales), which saves the product.
	 */
	public function test_scheduled_sale_start_reprices_an_automatic_offer(): void {
		$product = $this->product( '100' );
		$product->set_sale_price( '80' );
		$product->set_date_on_sale_from( gmdate( 'Y-m-d', time() + DAY_IN_SECONDS ) );
		$product->save();
		$offer_id = $this->live_offer( $product, '100.00' );
		$hooks    = $this->get( ProductHooks::class );
		$hooks->register();
		$hooks->evaluate( $product->get_id() );
		$this->offers->save_remote( $offer_id, array( 'require_api_sync' => 0 ) );

		$product = wc_get_product( $product->get_id() );
		$product->set_date_on_sale_from( gmdate( 'Y-m-d', time() - DAY_IN_SECONDS ) );
		$product->save();
		// The sale start date is in the past now, but WooCommerce only swaps _price in its cron.
		update_post_meta( $product->get_id(), '_price', '100' );
		wc_scheduled_sales();
		$hooks->flush();

		self::assertSame( '80.00', $this->money( $this->offers->price_row( $offer_id )['gross_price_amount'] ) );
		self::assertTrue( $this->offers->find( $offer_id )['require_api_sync'] );
	}

	public function test_recalculation_continues_in_batches(): void {
		$this->live_offer( $this->product( '10' ), '10.00' );
		$this->live_offer( $this->product( '20' ), '20.00' );
		$this->live_offer( $this->product( '30' ), '30.00' );
		update_option( Settings::OPTION, array_merge( Settings::defaults(), array( Settings::PRICE_PERCENT => '50' ) ) );
		$this->get( Settings::class )->flush();

		$recalculator = $this->get( OfferPriceRecalculator::class );
		$first        = $recalculator->run( 0, 2 );
		$second       = $recalculator->run( $first['last_id'], 2 );

		self::assertFalse( $first['done'] );
		self::assertSame( 2, $first['changed'] );
		self::assertTrue( $second['done'] );
		self::assertSame( 1, $second['changed'] );
	}

	/**
	 * Save the price settings through the option, as the settings screen does.
	 *
	 * @param string $percent  Percent.
	 * @param string $rounding Rounding.
	 */
	private function set_prices( string $percent, string $rounding ): void {
		$current = get_option( Settings::OPTION, array() );
		$current = is_array( $current ) ? $current : array();

		update_option(
			Settings::OPTION,
			array_merge(
				Settings::defaults(),
				$current,
				array(
					Settings::PRICE_PERCENT  => $percent,
					Settings::PRICE_ROUNDING => $rounding,
				)
			)
		);
		$this->get( Settings::class )->flush();
	}

	/**
	 * A published simple product.
	 *
	 * @param string $price Regular price.
	 */
	private function product( string $price ): \WC_Product_Simple {
		$product = new \WC_Product_Simple();
		$product->set_name( 'Kubek' );
		$product->set_regular_price( $price );
		$product->save();

		return $product;
	}

	/**
	 * An offer at InPost with a stored price.
	 *
	 * @param \WC_Product $product Product.
	 * @param string      $price   Stored price.
	 */
	private function live_offer( \WC_Product $product, string $price ): int {
		$offer_id = $this->offers->create(
			array(
				'product_id' => $product->get_id(),
				'is_draft'   => 0,
			)
		);
		$this->offers->save_remote(
			$offer_id,
			array(
				'status'          => OfferStatus::PUBLISHED,
				'inpost_offer_id' => 'off-price-' . $offer_id,
			)
		);
		$this->offers->save_satellite( $offer_id, 'price', array( 'gross_price_amount' => $price ) );

		return $offer_id;
	}

	/**
	 * A DECIMAL as money.
	 *
	 * @param mixed $value Stored value.
	 */
	private function money( mixed $value ): string {
		return number_format( (float) $value, 2, '.', '' );
	}

	/**
	 * A service from the plugin's container.
	 *
	 * @template T of object
	 * @param class-string<T> $id Service id.
	 *
	 * @return T
	 */
	private function get( string $id ): object {
		return Plugin::instance()->container()->get( $id );
	}
}
