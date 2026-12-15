<?php
/**
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Tests\Integration\Offer;

use Inpost\VonHalsky\Config\Settings;
use Inpost\VonHalsky\Db\Transaction;
use Inpost\VonHalsky\Log\Logger;
use Inpost\VonHalsky\Mapping\AttributeMappingRepository;
use Inpost\VonHalsky\Mapping\ShopAttributeProvider;
use Inpost\VonHalsky\Offer\CommandDecision;
use Inpost\VonHalsky\Offer\ImageCollector;
use Inpost\VonHalsky\Offer\OfferPayloadBuilder;
use Inpost\VonHalsky\Offer\OfferRepository;
use Inpost\VonHalsky\Offer\OfferValidator;
use Inpost\VonHalsky\Offer\SendOfferService;
use Inpost\VonHalsky\Tests\Integration\Support\MockInpostApi;
use Inpost\VonHalsky\Tests\Support\ApiStackFactory;

/**
 * Covers create()'s real HTTP round trip: a fresh offer (no InPost id yet) goes out as postOffersV1, and
 * the returned {"offerId", "commandId"} pair is what CommandPoller later tracks via CommandDecision. This
 * is the create-half of the same SDK method-name/response-shape bugs OfferLifecycleTest guards against for
 * close/reopen.
 */
final class SendOfferServiceTest extends \WP_UnitTestCase {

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

	private function service(): SendOfferService {
		$settings = new Settings();

		return new SendOfferService(
			$this->offers,
			new OfferValidator( $settings, new AttributeMappingRepository( new ShopAttributeProvider() ), new ImageCollector( $settings, new Logger( $settings ) ) ),
			new OfferPayloadBuilder( $settings, new AttributeMappingRepository( new ShopAttributeProvider() ), new ImageCollector( $settings, new Logger( $settings ) ) ),
			ApiStackFactory::offers_service(),
			new Logger( $settings )
		);
	}

	private function seed_offer(): int {
		$offer_id = $this->offers->create( array( 'product_id' => 0 ) );
		$this->offers->save_local( $offer_id, array( 'is_draft' => 0 ) );

		return $offer_id;
	}

	public function test_create_succeeds_and_stores_the_offer_and_command_id(): void {
		$offer_id = $this->seed_offer();
		$this->offers->save_remote( $offer_id, array( 'last_api_error' => 'Stale failure' ) );

		$this->api->queue_json( 200, array( 'offerId' => 'off-created-1', 'commandId' => 'cmd-created-1' ) );
		$this->api->install();

		$result = $this->service()->send( $offer_id, true );

		self::assertTrue( $result['sent'], $result['message'] );
		self::assertSame( 'created', $result['action'] );

		$offer = $this->offers->find( $offer_id );
		self::assertSame( 'off-created-1', $offer['inpost_offer_id'] );
		self::assertSame( 'cmd-created-1', $offer['inpost_command_id'] );
		self::assertSame( CommandDecision::STATUS_PENDING, $offer['command_status'] );
		self::assertSame( '', $offer['last_api_error'] );
		self::assertFalse( $offer['require_api_sync'] );
	}

	public function test_an_explicit_send_publishes_a_draft_and_clears_its_draft_flag(): void {
		// Left as created: a draft, as every new offer is.
		$offer_id = $this->offers->create( array( 'product_id' => 0 ) );

		$this->api->queue_json( 200, array( 'offerId' => 'off-draft-1', 'commandId' => 'cmd-draft-1' ) );
		$this->api->install();

		$result = $this->service()->send( $offer_id, true, publish: true );

		self::assertTrue( $result['sent'], $result['message'] );
		self::assertSame( 'created', $result['action'] );

		$offer = $this->offers->find( $offer_id );
		self::assertFalse( $offer['is_draft'], 'A sent offer must no longer be a draft, or sync would skip it from now on.' );
		self::assertSame( 'off-draft-1', $offer['inpost_offer_id'] );
	}

	public function test_create_treats_a_missing_offer_id_as_a_failure_not_a_success(): void {
		$offer_id = $this->seed_offer();

		// InPost accepted the request (2xx) but returned nothing we can track. send() must not report
		// success in that case, or the offer would be untrackable and re-sendable into a duplicate.
		$this->api->queue_json( 200, array( 'commandId' => 'cmd-orphan' ) );
		$this->api->install();

		$result = $this->service()->send( $offer_id, true );

		self::assertFalse( $result['sent'] );
		self::assertSame( 'no_offer_id', $result['action'] );
		self::assertNull( $this->offers->find( $offer_id )['inpost_offer_id'] );
	}

	public function test_create_records_the_real_error_when_inpost_rejects_the_payload(): void {
		$offer_id = $this->seed_offer();

		$this->api->queue_json(
			400,
			array(
				'message' => 'Validation failed',
				'errors'  => array( array( 'field' => 'product.ean', 'message' => 'is required' ) ),
			)
		);
		$this->api->install();

		$result = $this->service()->send( $offer_id, true );

		self::assertFalse( $result['sent'] );
		self::assertSame( 'create_failed', $result['action'] );
		self::assertStringContainsString( 'Validation failed', $result['message'] );

		$offer = $this->offers->find( $offer_id );
		self::assertStringStartsWith( 'Validation failed', $offer['last_api_error'] );
		self::assertStringContainsString( 'is required', $offer['last_api_error'], 'The reason InPost gave must reach the offer list, not only the log.' );
		self::assertFalse( $offer['require_api_sync'], 'A 400 is not retryable; the resync flag must not be set.' );
	}

	/**
	 * The error body stage actually returned for a malformed payload: the cause is only in details[].detail.
	 */
	public function test_stage_shaped_rejection_detail_is_stored_on_the_offer(): void {
		$offer_id = $this->seed_offer();

		$this->api->queue_json(
			400,
			array(
				'errorCode'    => 'BAD_REQUEST',
				'errorMessage' => 'Failed to read HTTP message',
				'details'      => array( array( 'detail' => 'JSON decoding error: Cannot construct instance of ShippingTime from Number value (2)' ) ),
			)
		);
		$this->api->install();

		$this->service()->send( $offer_id, true );

		self::assertStringContainsString( 'Cannot construct instance of ShippingTime', $this->offers->find( $offer_id )['last_api_error'] );
	}
}
