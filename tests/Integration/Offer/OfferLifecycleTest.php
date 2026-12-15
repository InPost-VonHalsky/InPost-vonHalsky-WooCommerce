<?php
/**
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Tests\Integration\Offer;

use Inpost\VonHalsky\Config\Settings;
use Inpost\VonHalsky\Db\Transaction;
use Inpost\VonHalsky\Log\Logger;
use Inpost\VonHalsky\Offer\OfferLifecycle;
use Inpost\VonHalsky\Offer\OfferRepository;
use Inpost\VonHalsky\Offer\OfferStatus;
use Inpost\VonHalsky\Tests\Integration\Support\MockInpostApi;
use Inpost\VonHalsky\Tests\Support\ApiStackFactory;

/**
 * The unit suite's OfferLifecycleTest deliberately stops at the guard/early-return paths, because
 * OffersService is a `final` class backed by a real Guzzle/SDK/auth chain that cannot be mocked. Here that
 * chain runs for real — SDK request building, auth, retry, error classification — against a Guzzle
 * MockHandler standing in only for the actual network socket. This is also the regression test for the SDK
 * method-name fix in OffersService: it would have caught the previous closeOffer()/reopenOffer() mismatch
 * immediately, since those calls would have thrown instead of reaching the mock.
 */
final class OfferLifecycleTest extends \WP_UnitTestCase {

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

	private function seed_offer( string $status, string $inpost_offer_id ): int {
		$offer_id = $this->offers->create( array( 'product_id' => 1 ) );
		$this->offers->save_remote(
			$offer_id,
			array( 'status' => $status, 'inpost_offer_id' => $inpost_offer_id, 'is_draft' => 0 )
		);
		$this->offers->save_local( $offer_id, array( 'is_draft' => 0 ) );

		return $offer_id;
	}

	private function lifecycle(): OfferLifecycle {
		return new OfferLifecycle(
			$this->offers,
			ApiStackFactory::offers_service(),
			ApiStackFactory::offer_refresher(),
			new Logger( new Settings() )
		);
	}

	public function test_close_succeeds_against_a_real_mocked_http_response(): void {
		$offer_id = $this->seed_offer( OfferStatus::PUBLISHED, 'off-real-1' );

		$this->api->queue_json( 202, array( 'commandId' => 'cmd-1', 'status' => 'PENDING' ) );
		// getOffersByIdV1 (called by the refresh() that follows a successful close) wraps the offer's own
		// fields inside an {"offer": {...}, "metadata": {...}} envelope, not at the top level.
		$this->api->queue_json( 200, array( 'offer' => array( 'id' => 'off-real-1', 'status' => 'CLOSED' ), 'metadata' => array() ) );
		$this->api->install();

		$result = $this->lifecycle()->close( $offer_id );

		self::assertTrue( $result['ok'], $result['message'] );

		$requests = $this->api->requests();
		self::assertCount( 2, $requests, 'close_offer() plus the refresh() that follows a successful close.' );
		self::assertStringContainsString( 'off-real-1', (string) $requests[0]->getUri() );

		// The refresh wrote back what the mocked GET reported, proving the whole
		// close -> real HTTP -> refresh -> repository write path actually ran end to end.
		self::assertSame( OfferStatus::CLOSED, $this->offers->find( $offer_id )['status'] );
	}

	public function test_close_reports_the_api_failure_when_inpost_refuses_it(): void {
		$offer_id = $this->seed_offer( OfferStatus::PUBLISHED, 'off-real-2' );

		$this->api->queue_json( 409, array( 'message' => 'Offer already closed at InPost' ) );
		$this->api->install();

		$result = $this->lifecycle()->close( $offer_id );

		self::assertFalse( $result['ok'] );
		self::assertStringContainsString( 'already closed', $result['message'] );

		// A failed close must not trigger a refresh -- only one request should have gone out.
		self::assertCount( 1, $this->api->requests() );
	}

	public function test_reopen_succeeds_against_a_real_mocked_http_response(): void {
		$offer_id = $this->seed_offer( OfferStatus::CLOSED, 'off-real-3' );

		$this->api->queue_json( 202, array( 'commandId' => 'cmd-2', 'status' => 'PENDING' ) );
		$this->api->queue_json( 200, array( 'offer' => array( 'id' => 'off-real-3', 'status' => 'PUBLISHED' ), 'metadata' => array() ) );
		$this->api->install();

		$result = $this->lifecycle()->reopen( $offer_id );

		self::assertTrue( $result['ok'], $result['message'] );
		self::assertSame( OfferStatus::PUBLISHED, $this->offers->find( $offer_id )['status'] );
	}

	public function test_patch_sends_the_payload_as_a_merge_patch_json_body(): void {
		// The SDK only JSON-encodes bodies whose Content-Type contains "application/json"; the offer PATCH
		// uses application/merge-patch+json, so an array payload would reach Guzzle unencoded and throw.
		$payload = array(
			'product' => array( 'name' => 'TEST-VH patch' ),
			'price'   => array( 'amount' => '19.99', 'currency' => 'PLN' ),
		);

		$this->api->queue_json( 202, array( 'commandId' => 'cmd-9', 'status' => 'PENDING' ) );
		$this->api->install();

		$response = ApiStackFactory::offers_service()->patch_offer( 'off-real-9', $payload );

		self::assertTrue( $response->success, (string) $response->error );

		$requests = $this->api->requests();
		self::assertCount( 1, $requests );
		self::assertSame( 'PATCH', $requests[0]->getMethod() );
		self::assertStringContainsString( 'off-real-9', (string) $requests[0]->getUri() );
		self::assertSame( 'application/merge-patch+json', $requests[0]->getHeaderLine( 'Content-Type' ) );
		self::assertSame( $payload, json_decode( (string) $requests[0]->getBody(), true ) );
	}
}
