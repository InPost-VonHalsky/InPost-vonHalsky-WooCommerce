<?php
/**
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Tests\Integration\Orders;

use Inpost\VonHalsky\Config\Settings;
use Inpost\VonHalsky\Events\EventStore;
use Inpost\VonHalsky\Log\Logger;
use Inpost\VonHalsky\Orders\OrderImporter;
use Inpost\VonHalsky\Orders\OrderNormalizer;
use Inpost\VonHalsky\Orders\OrderRepository;
use Inpost\VonHalsky\Orders\OrderSyncService;
use Inpost\VonHalsky\Scheduler\Scheduler;
use Inpost\VonHalsky\Tests\Integration\Support\MockInpostApi;
use Inpost\VonHalsky\Tests\Support\ApiStackFactory;

final class OrderSyncServiceTest extends \WP_UnitTestCase {

	private OrderRepository $orders;

	private MockInpostApi $api;

	public function setUp(): void {
		parent::setUp();

		$this->orders = new OrderRepository();
		$this->api    = new MockInpostApi();
	}

	public function tearDown(): void {
		$this->api->uninstall();
		parent::tearDown();
	}

	/**
	 * InPost accepts paid orders itself and rejects accept commands for CREATED ones, so a sync only stores a
	 * CREATED order and waits for InPost to report it ACCEPTED.
	 */
	public function test_sync_leaves_a_created_order_pending_without_writing_to_inpost(): void {
		$created = $this->order_payload( OrderNormalizer::STATUS_CREATED );

		$this->api->queue_json( 200, $this->list_payload( $created ) );
		$this->api->install();

		$this->service()->sync();

		$pending = $this->orders->find( (string) $created['id'] );
		self::assertSame( OrderNormalizer::STATUS_CREATED, $pending['status'] );
		self::assertNull( $pending['wc_order_id'] );
		self::assertSame(
			array(),
			array_values( array_filter( $this->api->requests(), static fn( $request ): bool => 'GET' !== $request->getMethod() ) )
		);
	}

	public function test_preview_counts_what_a_sync_would_do_without_writing_anything(): void {
		$accepted       = $this->order_payload( OrderNormalizer::STATUS_ACCEPTED );
		$created        = $this->order_payload( OrderNormalizer::STATUS_CREATED );
		$created['id'] .= '-created';

		$this->api->queue_json(
			200,
			array(
				'page' => array(
					'limit'  => 30,
					'offset' => 0,
					'total'  => 2,
				),
				'data' => array( $accepted, $created ),
			)
		);
		$this->api->install();

		$preview = $this->service()->preview();

		self::assertSame( 2, $preview['fetched'] );
		self::assertSame( 2, $preview['new'] );
		self::assertSame( 1, $preview['would_import'] );
		self::assertSame( 1, $preview['not_importable'], 'CREATED waits for payment; nothing in a sync converts it.' );
		self::assertNull( $this->orders->find( (string) $accepted['id'] ) );
		self::assertNull( $this->orders->find( (string) $created['id'] ) );
		self::assertSame(
			array(),
			array_values( array_filter( $this->api->requests(), static fn( $request ): bool => 'GET' !== $request->getMethod() ) ),
			'A dry run must not call any write endpoint.'
		);
	}

	public function test_order_list_request_sends_page_size_and_offset_in_their_own_query_parameters(): void {
		$this->api->queue_json( 200, $this->list_payload( $this->order_payload( OrderNormalizer::STATUS_ACCEPTED ) ) );
		$this->api->install();

		ApiStackFactory::orders_service()->list_orders( OrderNormalizer::STATUS_ACCEPTED, 30, 60 );

		$requests = $this->api->requests();
		self::assertCount( 1, $requests );
		parse_str( $requests[0]->getUri()->getQuery(), $query );
		self::assertSame( OrderNormalizer::STATUS_ACCEPTED, $query['orderStatus'] ?? null );
		self::assertSame( '30', $query['limit'] ?? null );
		self::assertSame( '60', $query['offset'] ?? null );
		self::assertArrayNotHasKey( 'paymentStatus', $query, 'The page size must not land in the payment-status filter.' );
	}

	public function test_courier_note_from_the_api_reaches_the_imported_order(): void {
		$order                            = $this->order_payload( OrderNormalizer::STATUS_ACCEPTED );
		$order['delivery']['deliveryType'] = 'COURIER';
		$order['delivery']['courierNote']  = 'Nie rzucaj paczkami';

		$this->api->queue_json( 200, $this->list_payload( $order ) );
		$this->api->install();

		$this->service()->sync();

		$stored = $this->orders->find( (string) $order['id'] );
		self::assertGreaterThan( 0, (int) $stored['wc_order_id'] );

		$notes = array_map(
			static fn( $note ): string => (string) $note->content,
			wc_get_order_notes( array( 'order_id' => (int) $stored['wc_order_id'] ) )
		);
		self::assertNotEmpty(
			array_filter( $notes, static fn( string $note ): bool => str_contains( $note, 'Nie rzucaj paczkami' ) ),
			'The courier note must reach the order note, not be dropped by an SDK model.'
		);
	}

	public function test_an_order_outside_the_published_schema_still_imports(): void {
		// A stage order carried a `flat` longer than the 1.7 spec's maxLength 10; the generated model's setter
		// threw on it and the whole page of orders was lost.
		$order                        = $this->order_payload( OrderNormalizer::STATUS_ACCEPTED );
		$order['delivery']['address'] = array(
			'street'      => 'Wiśniowa',
			'building'    => '4811',
			'flat'        => 'lokal 50 / II p.',
			'city'        => 'Warszawa',
			'postCode'    => '02-520',
			'countryCode' => 'PL',
		);

		$this->api->queue_json( 200, $this->list_payload( $order ) );
		$this->api->install();

		$this->service()->sync();

		$stored = $this->orders->find( (string) $order['id'] );
		self::assertNotNull( $stored, 'The order list must not be lost to one out-of-schema value.' );
		self::assertGreaterThan( 0, (int) $stored['wc_order_id'] );
	}

	private function service(): OrderSyncService {
		$settings = new Settings();
		$logger   = new Logger( $settings );

		return new OrderSyncService(
			$settings,
			ApiStackFactory::orders_service(),
			$this->orders,
			new OrderImporter( $settings, $this->orders, $logger ),
			new EventStore(),
			new Scheduler( $settings, $logger ),
			$logger
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	private function order_payload( string $status ): array {
		$path = dirname( __DIR__, 2 ) . '/fixtures/scoped-sdk/orders.json';
		$data = json_decode( (string) file_get_contents( $path ), true );

		if ( ! is_array( $data ) || ! isset( $data['data'][0] ) || ! is_array( $data['data'][0] ) ) {
			throw new \RuntimeException( 'The sanitized order fixture is not readable.' );
		}

		$order           = $data['data'][0];
		$order['id']     = 'order-sync-integration-1';
		$order['status'] = $status;

		return $order;
	}

	/**
	 * @param array<string, mixed> $order Normalized marketplace order.
	 *
	 * @return array<string, mixed>
	 */
	private function list_payload( array $order ): array {
		return array(
			'page' => array(
				'limit'  => 30,
				'offset' => 0,
				'total'  => 1,
			),
			'data' => array( $order ),
		);
	}
}
