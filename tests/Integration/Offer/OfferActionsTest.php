<?php
/** @package Inpost\VonHalsky */
declare( strict_types=1 );
namespace Inpost\VonHalsky\Tests\Integration\Offer;
use Inpost\VonHalsky\Admin\Post\OfferActions;
use Inpost\VonHalsky\Config\Settings;
use Inpost\VonHalsky\Db\Transaction;
use Inpost\VonHalsky\Log\Logger;
use Inpost\VonHalsky\Offer\OfferLifecycle;
use Inpost\VonHalsky\Offer\OfferRepository;
use Inpost\VonHalsky\Offer\OfferStatus;
use Inpost\VonHalsky\Scheduler\Scheduler;
use Inpost\VonHalsky\Tests\Integration\Support\MockInpostApi;
use Inpost\VonHalsky\Tests\Support\ApiStackFactory;
final class OfferActionsTest extends \WP_UnitTestCase {
 private OfferRepository $offers;
 private MockInpostApi $api;
 public function setUp(): void { parent::setUp(); $this->offers = new OfferRepository( new Transaction( new Logger( new Settings() ) ) ); $this->api = new MockInpostApi(); }
 public function tearDown(): void { $this->api->uninstall(); parent::tearDown(); }
 private function seed( string $id ): int { $id_local = $this->offers->create( array( 'product_id' => 1 ) ); $this->offers->save_remote( $id_local, array( 'status' => OfferStatus::CLOSED, 'inpost_offer_id' => $id, 'is_draft' => 0 ) ); return $id_local; }
 public function test_bulk_reopen_queues_followup_without_logged_in_user(): void {
  $first = $this->seed( 'bulk-follow-1' ); $second = $this->seed( 'bulk-follow-2' );
  foreach ( array( 'bulk-follow-1', 'bulk-follow-2' ) as $id ) { $this->api->queue_json( 202, array( 'commandId' => $id, 'status' => 'PENDING' ) ); $this->api->queue_json( 200, array( 'offer' => array( 'id' => $id, 'status' => OfferStatus::CLOSED ), 'metadata' => array() ) ); }
  $this->api->install(); $logger = new Logger( new Settings() );
  $actions = new OfferActions( ApiStackFactory::send_offer_service(), new OfferLifecycle( $this->offers, ApiStackFactory::offers_service(), ApiStackFactory::offer_refresher(), $logger ), ApiStackFactory::offer_refresher(), new Scheduler( new Settings(), $logger ), $logger );
  $actions->register(); self::assertNotFalse( has_action( OfferActions::HOOK_FOLLOWUP_REOPEN, array( $actions, 'run_reopen_followup' ) ) ); wp_set_current_user( 0 ); $actions->run_batch( 'reopen', array( $first, $second ), 0 );
  self::assertCount( 1, as_get_scheduled_actions( array( 'hook' => OfferActions::HOOK_FOLLOWUP_REOPEN, 'args' => array( $first, 0 ), 'group' => Scheduler::GROUP, 'per_page' => 10 ) ) );
 }
}
