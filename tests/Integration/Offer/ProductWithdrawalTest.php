<?php
/**
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Tests\Integration\Offer;

use Inpost\VonHalsky\Config\Settings;
use Inpost\VonHalsky\Db\Transaction;
use Inpost\VonHalsky\Log\Logger;
use Inpost\VonHalsky\Offer\CommandPoller;
use Inpost\VonHalsky\Offer\OfferJobs;
use Inpost\VonHalsky\Offer\OfferLifecycle;
use Inpost\VonHalsky\Offer\OfferRefresher;
use Inpost\VonHalsky\Offer\OfferRepository;
use Inpost\VonHalsky\Offer\OfferStatus;
use Inpost\VonHalsky\Offer\ProductHooks;
use Inpost\VonHalsky\Offer\SendOfferService;
use Inpost\VonHalsky\Plugin;
use Inpost\VonHalsky\Scheduler\Scheduler;
use Inpost\VonHalsky\Tests\Integration\Support\MockInpostApi;
use Inpost\VonHalsky\Tests\Support\ApiStackFactory;

/**
 * GOKINT-1146: trashing, deleting or unpublishing a product only parked its offers as local drafts, so they
 * stayed live at InPost and could be bought. Now they are flagged, their stock is zeroed and they are closed.
 */
final class ProductWithdrawalTest extends \WP_UnitTestCase {

	private OfferRepository $offers;
	private MockInpostApi $api;
	private ProductHooks $hooks;
	private OfferJobs $jobs;

	public function setUp(): void {
		parent::setUp();

		$this->offers = new OfferRepository( new Transaction( new Logger( new Settings() ) ) );
		$this->api    = new MockInpostApi();
		$this->hooks  = $this->get( ProductHooks::class );
		$this->jobs   = new OfferJobs(
			new Settings(),
			$this->offers,
			$this->get( CommandPoller::class ),
			$this->get( SendOfferService::class ),
			$this->get( OfferRefresher::class ),
			$this->hooks,
			$this->get( Scheduler::class ),
			new Logger( new Settings() ),
			new OfferLifecycle( $this->offers, ApiStackFactory::offers_service(), ApiStackFactory::offer_refresher(), new Logger( new Settings() ) )
		);

		// Only the hooks under test, wired to this test's job instance.
		remove_all_actions( 'inpost_vh_offer_withdrawn' );
		remove_all_actions( 'inpost_vh_offer_restored' );
		$this->hooks->register();
		$this->jobs->register();
		as_unschedule_all_actions( OfferJobs::HOOK_CLOSE_WITHDRAWN, array(), Scheduler::GROUP );
	}

	public function tearDown(): void {
		$this->api->uninstall();
		as_unschedule_all_actions( OfferJobs::HOOK_CLOSE_WITHDRAWN, array(), Scheduler::GROUP );
		parent::tearDown();
	}

	public function test_trashed_product_flags_its_live_offer_zeroes_stock_and_queues_the_close(): void {
		$product  = $this->product();
		$offer_id = $this->offer( $product->get_id(), OfferStatus::PUBLISHED );
		$this->offers->flag_for_sync( array( $offer_id ) );

		wp_trash_post( $product->get_id() );

		$offer = $this->offers->find( $offer_id );
		self::assertTrue( $offer['product_removed'] );
		self::assertFalse( $offer['require_api_sync'], 'A pending resend would publish the removed product again.' );
		self::assertFalse( $offer['is_draft'], 'A draft is skipped by the jobs that watch the offer.' );
		self::assertSame( 0, (int) $this->offers->load_aggregate( $offer_id )['stock']['quantity'] );
		self::assertTrue( $this->close_pending( $offer_id ) );
	}

	public function test_close_job_closes_the_offer_at_inpost(): void {
		$product  = $this->product();
		$offer_id = $this->offer( $product->get_id(), OfferStatus::PUBLISHED );
		wp_trash_post( $product->get_id() );

		$this->api->queue_json( 202, array( 'commandId' => 'cmd-close', 'status' => 'PENDING' ) );
		$this->api->queue_json( 200, array( 'offer' => array( 'id' => 'off-wd-' . $offer_id, 'status' => OfferStatus::CLOSED ) ) );
		$this->api->install();

		$this->jobs->close_withdrawn( $offer_id );

		self::assertSame( OfferStatus::CLOSED, $this->offers->find( $offer_id )['status'] );
		self::assertStringContainsString( 'off-wd-' . $offer_id, (string) $this->api->requests()[0]->getUri() );
	}

	public function test_failed_close_is_retried(): void {
		$product  = $this->product();
		$offer_id = $this->offer( $product->get_id(), OfferStatus::PUBLISHED );
		wp_trash_post( $product->get_id() );
		as_unschedule_all_actions( OfferJobs::HOOK_CLOSE_WITHDRAWN, array(), Scheduler::GROUP );

		$this->api->queue_json( 400, array( 'message' => 'nope' ) );
		$this->api->install();

		$this->jobs->close_withdrawn( $offer_id );

		self::assertTrue( $this->close_pending( $offer_id ) );
		self::assertSame( OfferStatus::PUBLISHED, $this->offers->find( $offer_id )['status'] );
	}

	public function test_offer_that_never_reached_inpost_becomes_a_local_draft(): void {
		$product  = $this->product();
		$offer_id = $this->offers->create(
			array(
				'product_id' => $product->get_id(),
				'is_draft'   => 0,
			)
		);

		wp_delete_post( $product->get_id(), true );

		$offer = $this->offers->find( $offer_id );
		self::assertTrue( $offer['product_removed'] );
		self::assertTrue( $offer['is_draft'] );
		self::assertFalse( $this->close_pending( $offer_id ) );
	}

	public function test_deleting_one_variation_closes_only_its_offer(): void {
		$parent = new \WC_Product_Variable();
		$parent->set_name( 'Koszulka' );
		$parent->save();

		$ids = array();
		foreach ( array( 'S', 'M' ) as $size ) {
			$variation = new \WC_Product_Variation();
			$variation->set_parent_id( $parent->get_id() );
			$variation->set_regular_price( '20' );
			$variation->set_attributes( array( 'size' => $size ) );
			$variation->save();
			$ids[ $size ] = $this->offer( $variation->get_id(), OfferStatus::PUBLISHED );
		}

		wc_get_product( (int) $this->offers->find( $ids['S'] )['product_id'] )->delete( true );

		self::assertTrue( $this->offers->find( $ids['S'] )['product_removed'] );
		self::assertTrue( $this->close_pending( $ids['S'] ) );
		self::assertFalse( $this->offers->find( $ids['M'] )['product_removed'] );
		self::assertFalse( $this->close_pending( $ids['M'] ) );
	}

	public function test_unpublishing_withdraws_and_publishing_again_restores(): void {
		$product  = $this->product();
		$offer_id = $this->offer( $product->get_id(), OfferStatus::PUBLISHED );

		wp_update_post(
			array(
				'ID'          => $product->get_id(),
				'post_status' => 'draft',
			)
		);

		self::assertTrue( $this->offers->find( $offer_id )['product_removed'] );
		self::assertTrue( $this->close_pending( $offer_id ) );

		wp_update_post(
			array(
				'ID'          => $product->get_id(),
				'post_status' => 'publish',
			)
		);

		self::assertFalse( $this->offers->find( $offer_id )['product_removed'] );
		self::assertFalse( $this->close_pending( $offer_id ), 'The product is back, so the close is dropped.' );
	}

	public function test_offer_under_review_is_closed_once_a_refresh_shows_it_selling(): void {
		$product  = $this->product();
		$offer_id = $this->offer( $product->get_id(), OfferStatus::PENDING );

		wp_trash_post( $product->get_id() );
		self::assertFalse( $this->close_pending( $offer_id ) );

		do_action( 'inpost_vh_offer_refreshed', $offer_id, OfferStatus::PUBLISHED, OfferStatus::PENDING );

		self::assertTrue( $this->close_pending( $offer_id ) );
	}

	public function test_offer_of_a_removed_product_is_not_sent(): void {
		$product  = $this->product();
		$offer_id = $this->offer( $product->get_id(), OfferStatus::CLOSED );
		wp_trash_post( $product->get_id() );

		$result = ApiStackFactory::send_offer_service()->send( $offer_id, true );

		self::assertFalse( $result['sent'] );
		self::assertSame( 'product_removed', $result['action'] );
	}

	public function test_sold_out_offer_of_a_removed_product_is_not_restocked(): void {
		$product  = $this->product();
		$offer_id = $this->offer( $product->get_id(), OfferStatus::SOLDOUT );
		wp_trash_post( $product->get_id() );
		$this->offers->save_remote( $offer_id, array( 'require_api_sync' => 0 ) );

		do_action( 'inpost_vh_offer_event_processed', array( 'type' => OfferStatus::SOLDOUT, 'entity_id' => 'off-wd-' . $offer_id ) );

		self::assertFalse( $this->offers->find( $offer_id )['require_api_sync'] );
	}

	/**
	 * A published simple product without stock management.
	 */
	private function product(): \WC_Product_Simple {
		$product = new \WC_Product_Simple();
		$product->set_name( 'Lampka nocna' );
		$product->set_regular_price( '49.99' );
		$product->save();

		return $product;
	}

	/**
	 * An offer at InPost with a stock snapshot of 5.
	 *
	 * @param int    $product_id Product id.
	 * @param string $status     Status at InPost.
	 */
	private function offer( int $product_id, string $status ): int {
		$offer_id = $this->offers->create(
			array(
				'product_id' => $product_id,
				'is_draft'   => 0,
			)
		);
		$this->offers->save_remote(
			$offer_id,
			array(
				'status'          => $status,
				'inpost_offer_id' => 'off-wd-' . $offer_id,
			)
		);
		$this->offers->save_satellite(
			$offer_id,
			'stock',
			array(
				'quantity' => 5,
				'unit'     => 'UNIT',
			)
		);

		return $offer_id;
	}

	/**
	 * Whether a close of the offer is queued.
	 *
	 * @param int $offer_id Offer id.
	 */
	private function close_pending( int $offer_id ): bool {
		return as_has_scheduled_action( OfferJobs::HOOK_CLOSE_WITHDRAWN, array( $offer_id ), Scheduler::GROUP );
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
