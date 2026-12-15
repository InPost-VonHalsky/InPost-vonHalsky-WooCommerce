<?php
/**
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Tests\Integration\Offer;

use Inpost\VonHalsky\Config\Settings;
use Inpost\VonHalsky\Db\Transaction;
use Inpost\VonHalsky\Log\Logger;
use Inpost\VonHalsky\Offer\CommandDecision;
use Inpost\VonHalsky\Offer\CommandPoller;
use Inpost\VonHalsky\Offer\OfferRepository;
use Inpost\VonHalsky\Offer\OfferStatus;
use Inpost\VonHalsky\Tests\Integration\Support\MockInpostApi;
use Inpost\VonHalsky\Tests\Support\ApiStackFactory;

/**
 * CommandPoller is "the mechanical half of the state machine" (its own docblock) — CommandDecision decides
 * purely, this performs against a real command_status() call and, on success, a real refresh(). This closes
 * the "ponawianie komend" (command retrying) gap end to end: CommandDecisionTest already covers the pure
 * decision logic; this proves poll_one() drives a real HTTP round trip to the right outcome.
 */
final class CommandPollerTest extends \WP_UnitTestCase {

	private OfferRepository $offers;
	private MockInpostApi $api;

	public function setUp(): void {
		parent::setUp();

		$this->offers = new OfferRepository( new Transaction( new Logger( new Settings() ) ) );
		$this->api     = new MockInpostApi();
	}

	public function tearDown(): void {
		$this->api->uninstall();
		parent::tearDown();
	}

	private function poller(): CommandPoller {
		return new CommandPoller(
			$this->offers,
			ApiStackFactory::offers_service(),
			ApiStackFactory::offer_refresher(),
			ApiStackFactory::send_offer_service(),
			new Logger( new Settings() )
		);
	}

	private function seed_offer( array $overrides = array() ): int {
		$offer_id = $this->offers->create( array( 'product_id' => 0 ) );
		$this->offers->save_local( $offer_id, array( 'is_draft' => 0 ) );
		$this->offers->save_remote(
			$offer_id,
			array_replace(
				array(
					'status'               => OfferStatus::SENT,
					'inpost_offer_id'      => 'off-poll-1',
					'inpost_command_id'    => 'cmd-poll-1',
					'command_status'       => CommandDecision::STATUS_PENDING,
					'command_retry_count'  => 0,
				),
				$overrides
			)
		);

		return $offer_id;
	}

	public function test_a_command_with_no_id_is_abandoned_without_any_http_call(): void {
		$offer_id = $this->seed_offer( array( 'inpost_command_id' => null ) );
		$this->api->install();

		$outcome = $this->poller()->poll_one( $this->offers->find( $offer_id ) );

		self::assertSame( CommandDecision::ABANDON, $outcome );
		self::assertEmpty( $this->api->requests() );
		self::assertNull( $this->offers->find( $offer_id )['command_status'] );
	}

	public function test_a_successful_command_finalises_and_triggers_a_real_refresh(): void {
		$offer_id = $this->seed_offer();

		$this->api->queue_json( 200, array( 'commandId' => 'cmd-poll-1', 'status' => 'SUCCESS' ) );
		$this->api->queue_json( 200, array( 'offer' => array( 'id' => 'off-poll-1', 'status' => 'PUBLISHED' ), 'metadata' => array() ) );
		$this->api->install();

		$outcome = $this->poller()->poll_one( $this->offers->find( $offer_id ) );

		self::assertSame( CommandDecision::FINALISE, $outcome );
		self::assertCount( 2, $this->api->requests(), 'command_status() plus the refresh() that follows finalising.' );

		$offer = $this->offers->find( $offer_id );
		self::assertNull( $offer['inpost_command_id'], 'A finalised command has nothing left to track.' );
		self::assertSame( OfferStatus::PUBLISHED, $offer['status'], 'The refresh is authoritative, not a guessed PUBLISHED.' );
	}

	public function test_a_command_that_exhausts_its_retry_budget_gives_up_and_parks_the_offer(): void {
		$offer_id = $this->seed_offer( array( 'command_retry_count' => CommandDecision::DEFAULT_MAX_RETRIES ) );

		$this->api->queue_json( 200, array( 'commandId' => 'cmd-poll-1', 'status' => 'FAILURE' ) );
		$this->api->install();

		$outcome = $this->poller()->poll_one( $this->offers->find( $offer_id ) );

		self::assertSame( CommandDecision::GIVE_UP, $outcome );
		// Giving up parks the offer and clears the optimistic id, but must not trigger a resubmission.
		self::assertCount( 1, $this->api->requests() );

		$offer = $this->offers->find( $offer_id );
		self::assertSame( OfferStatus::ERROR_NOT_CREATED, $offer['status'] );
		self::assertNull( $offer['inpost_offer_id'] );
	}
}
