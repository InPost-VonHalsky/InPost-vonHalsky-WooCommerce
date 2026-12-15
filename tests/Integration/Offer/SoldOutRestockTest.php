<?php
/**
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Tests\Integration\Offer;

use Inpost\VonHalsky\Config\Settings;
use Inpost\VonHalsky\Db\Transaction;
use Inpost\VonHalsky\Events\EventSyncService;
use Inpost\VonHalsky\Log\Logger;
use Inpost\VonHalsky\Offer\OfferRepository;
use Inpost\VonHalsky\Offer\OfferStatus;
use Inpost\VonHalsky\Offer\ProductHooks;
use Inpost\VonHalsky\Plugin;
use Inpost\VonHalsky\Tests\Integration\Support\MockInpostApi;
use Inpost\VonHalsky\Tests\Support\ApiStackFactory;

/**
 * A product without stock management is offered with a nominal quantity. After one sale InPost marked the
 * offer SOLDOUT while the shop still showed the product in stock, and nothing ever restocked the offer.
 */
final class SoldOutRestockTest extends \WP_UnitTestCase {

	private OfferRepository $offers;
	private MockInpostApi $api;

	public function setUp(): void {
		parent::setUp();

		$this->offers = new OfferRepository( new Transaction( new Logger( new Settings() ) ) );
		$this->api    = new MockInpostApi();
		Plugin::instance()->container()->get( ProductHooks::class )->register();
	}

	public function tearDown(): void {
		$this->api->uninstall();
		parent::tearDown();
	}

	public function test_sold_out_offer_of_a_product_without_stock_management_is_flagged_to_restock(): void {
		$offer_id = $this->live_offer( $this->product( false ), OfferStatus::PUBLISHED );

		$this->refresh_to( $offer_id, OfferStatus::SOLDOUT );

		self::assertTrue( $this->offers->find( $offer_id )['require_api_sync'] );
	}

	public function test_sold_out_offer_of_a_product_with_managed_stock_follows_the_shop(): void {
		$offer_id = $this->live_offer( $this->product( true ), OfferStatus::PUBLISHED );

		$this->refresh_to( $offer_id, OfferStatus::SOLDOUT );

		self::assertFalse( $this->offers->find( $offer_id )['require_api_sync'] );
	}

	public function test_offer_that_stays_sold_out_is_not_resent_again(): void {
		$offer_id = $this->live_offer( $this->product( false ), OfferStatus::SOLDOUT );

		$this->refresh_to( $offer_id, OfferStatus::SOLDOUT );

		self::assertFalse( $this->offers->find( $offer_id )['require_api_sync'] );
	}

	public function test_product_marked_out_of_stock_is_not_restocked(): void {
		$product = $this->product( false );
		$product->set_stock_status( 'outofstock' );
		$product->save();
		$offer_id = $this->live_offer( $product, OfferStatus::PUBLISHED );

		$this->refresh_to( $offer_id, OfferStatus::SOLDOUT );

		self::assertFalse( $this->offers->find( $offer_id )['require_api_sync'] );
	}

	/**
	 * The restock resend leaves the local status SOLDOUT until a later refresh. A second sale in that window
	 * refreshes SOLDOUT over SOLDOUT, so only the SOLDOUT event can restock it.
	 */
	public function test_sold_out_event_restocks_an_offer_already_sold_out_locally(): void {
		$offer_id = $this->live_offer( $this->product( false ), OfferStatus::SOLDOUT );

		$this->sweep_event( $offer_id, OfferStatus::SOLDOUT, OfferStatus::SOLDOUT );

		self::assertTrue( $this->offers->find( $offer_id )['require_api_sync'] );
	}

	public function test_sold_out_event_restocks_a_product_on_backorder(): void {
		$product = $this->product( false );
		$product->set_stock_status( 'onbackorder' );
		$product->save();
		$offer_id = $this->live_offer( $product, OfferStatus::SOLDOUT );

		$this->sweep_event( $offer_id, OfferStatus::SOLDOUT, OfferStatus::SOLDOUT );

		self::assertTrue( $this->offers->find( $offer_id )['require_api_sync'] );
	}

	public function test_sold_out_event_restocks_with_a_fresh_snapshot(): void {
		$offer_id = $this->live_offer( $this->product( false ), OfferStatus::SOLDOUT );
		// Left behind while automatic sync was off and the product was out of stock.
		$this->offers->save_satellite(
			$offer_id,
			'stock',
			array(
				'quantity' => 0,
				'unit'     => 'UNIT',
			)
		);

		$this->sweep_event( $offer_id, OfferStatus::SOLDOUT, OfferStatus::SOLDOUT );

		self::assertTrue( $this->offers->find( $offer_id )['require_api_sync'] );
		self::assertGreaterThanOrEqual( 1, (int) $this->offers->load_aggregate( $offer_id )['stock']['quantity'] );
	}

	public function test_sold_out_event_leaves_a_product_with_managed_stock_alone(): void {
		$offer_id = $this->live_offer( $this->product( true ), OfferStatus::SOLDOUT );

		$this->sweep_event( $offer_id, OfferStatus::SOLDOUT, OfferStatus::SOLDOUT );

		self::assertFalse( $this->offers->find( $offer_id )['require_api_sync'] );
	}

	public function test_sold_out_event_does_not_restock_a_product_marked_out_of_stock(): void {
		$product = $this->product( false );
		$product->set_stock_status( 'outofstock' );
		$product->save();
		$offer_id = $this->live_offer( $product, OfferStatus::SOLDOUT );

		$this->sweep_event( $offer_id, OfferStatus::SOLDOUT, OfferStatus::SOLDOUT );

		self::assertFalse( $this->offers->find( $offer_id )['require_api_sync'] );
	}

	public function test_sold_out_event_does_not_restock_with_automatic_sync_off(): void {
		$offer_id = $this->live_offer( $this->product( false ), OfferStatus::SOLDOUT );

		$this->sweep_event( $offer_id, OfferStatus::SOLDOUT, OfferStatus::SOLDOUT, array( Settings::AUTO_SYNC => false ) );

		self::assertFalse( $this->offers->find( $offer_id )['require_api_sync'] );
	}

	public function test_sold_out_event_for_an_offer_since_restocked_sends_nothing(): void {
		$offer_id = $this->live_offer( $this->product( false ), OfferStatus::SOLDOUT );

		$this->sweep_event( $offer_id, OfferStatus::SOLDOUT, OfferStatus::PUBLISHED );

		self::assertFalse( $this->offers->find( $offer_id )['require_api_sync'] );
	}

	/**
	 * The restock resend raises the quantity, so what InPost reports for it is not a sell-out.
	 */
	public function test_event_after_the_restock_resend_does_not_restock_again(): void {
		$offer_id = $this->live_offer( $this->product( false ), OfferStatus::SOLDOUT );

		$this->sweep_event( $offer_id, 'UPDATED', OfferStatus::SOLDOUT );

		self::assertFalse( $this->offers->find( $offer_id )['require_api_sync'] );
	}

	/**
	 * A simple product, in stock.
	 *
	 * @param bool $manage_stock Whether WooCommerce counts its stock (then 3 units).
	 */
	private function product( bool $manage_stock ): \WC_Product_Simple {
		$product = new \WC_Product_Simple();
		$product->set_name( 'Minecraft Bee Plushie' );
		$product->set_regular_price( '56.99' );
		$product->set_manage_stock( $manage_stock );

		if ( $manage_stock ) {
			$product->set_stock_quantity( 3 );
		}

		$product->save();

		return $product;
	}

	/**
	 * An offer InPost already serves, with nothing waiting to be sent.
	 *
	 * @param \WC_Product $product Product.
	 * @param string      $status  Status stored before the refresh.
	 */
	private function live_offer( \WC_Product $product, string $status ): int {
		$offer_id = $this->offers->create(
			array(
				'product_id' => $product->get_id(),
				'is_draft'   => 0,
			)
		);
		$this->offers->save_remote(
			$offer_id,
			array(
				'status'           => $status,
				'inpost_offer_id'  => 'off-restock-' . $offer_id,
				'require_api_sync' => 0,
			)
		);

		return $offer_id;
	}

	/**
	 * Refresh the offer with InPost answering the given status.
	 *
	 * @param int    $offer_id Offer id.
	 * @param string $status   Status InPost reports.
	 */
	private function refresh_to( int $offer_id, string $status ): void {
		$this->api->queue_json(
			200,
			array(
				'offer' => array(
					'id'     => 'off-restock-' . $offer_id,
					'status' => $status,
				),
			)
		);
		$this->api->install();

		self::assertTrue( ApiStackFactory::offer_refresher()->refresh( $offer_id ) );
		self::assertSame( $status, $this->offers->find( $offer_id )['status'] );
	}

	/**
	 * Sweep the offer event stream with one event for the offer, InPost answering the refresh with a status.
	 *
	 * @param int                  $offer_id Offer id.
	 * @param string               $type     Event type.
	 * @param string               $status   Status InPost reports on the refresh the event triggers.
	 * @param array<string, mixed> $settings Settings changed for the sweep.
	 */
	private function sweep_event( int $offer_id, string $type, string $status, array $settings = array() ): void {
		$this->api->queue_json(
			200,
			array(
				'data' => array(
					array(
						'id'             => 'evt-restock-' . $offer_id,
						'offerEventType' => $type,
						'occurredAt'     => '2026-11-18T10:00:00Z',
						'offer'          => array( 'id' => 'off-restock-' . $offer_id ),
					),
				),
			)
		);
		$this->api->queue_json(
			200,
			array(
				'offer' => array(
					'id'     => 'off-restock-' . $offer_id,
					'status' => $status,
				),
			)
		);
		$this->api->install();

		$container = Plugin::instance()->container();
		$container->get( Settings::class )->flush();

		if ( array() !== $settings ) {
			$container->get( Settings::class )->update( $settings );
		}

		self::assertSame( 1, $container->get( EventSyncService::class )->run()['events'] );
		self::assertSame( $status, $this->offers->find( $offer_id )['status'] );
	}
}
