<?php
/**
 * Order synchronisation (F13) and the order event stream.
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Orders;

use Inpost\VonHalsky\Api\ApiResponse;
use Inpost\VonHalsky\Api\OrdersService;
use Inpost\VonHalsky\Config\Settings;
use Inpost\VonHalsky\Events\EventCursor;
use Inpost\VonHalsky\Events\EventStore;
use Inpost\VonHalsky\Events\EventSyncService;
use Inpost\VonHalsky\Log\Logger;
use Inpost\VonHalsky\Scheduler\Scheduler;

defined( 'ABSPATH' ) || exit;

/**
 * Fetches marketplace orders, and handles the order event stream.
 *
 * Two entry points that do different jobs:
 *
 *   sync()            paginates the orders endpoint and stores what it finds
 *   process_event()   reacts to an order event, registered with EventSyncService
 *
 * Both end in the same place: a stored marketplace order that OrderImporter can convert. The event stream is the
 * timely path (a status changed a moment ago) and the periodic sync is the safety net (an event we never saw,
 * because retention discarded it or a sweep failed).
 *
 * The PrestaShop port has neither half working: its order event job passes a hard-coded null cursor, paginates
 * nothing, persists nothing and deduplicates nothing, so it reprocesses the same window forever. Registering this
 * stream through EventSyncService means it inherits the cursor, the lease and the deduplication that the offer
 * stream already has, rather than reimplementing them badly.
 */
final class OrderSyncService {

	/**
	 * Batches per run.
	 *
	 * At 30 orders a page this covers 300 orders in one pass, and the next run continues from a fresh offset.
	 */
	public const MAX_BATCHES = 10;

	/**
	 * Constructor.
	 *
	 * @param Settings        $settings  Settings.
	 * @param OrdersService   $api       Orders API.
	 * @param OrderRepository $orders    Order repository.
	 * @param OrderImporter   $importer  Importer.
	 * @param EventStore      $events    Event store.
	 * @param Scheduler       $scheduler Scheduler.
	 * @param Logger          $logger    Logger.
	 */
	public function __construct(
		private Settings $settings,
		private OrdersService $api,
		private OrderRepository $orders,
		private OrderImporter $importer,
		private EventStore $events,
		private Scheduler $scheduler,
		private Logger $logger
	) {}

	/**
	 * Register the handlers.
	 *
	 * @param EventSyncService $sync Event sync, so the order stream can attach.
	 */
	public function register( EventSyncService $sync ): void {
		$that = $this;

		// Wrapped rather than hooked directly: sync() returns a result array for the CLI and for tests, and a
		// WordPress action callback must not return anything.
		add_action(
			'inpost_vh_sync_orders',
			static function () use ( $that ): void {
				$that->sync();
			}
		);

		$sync->add_stream(
			EventCursor::STREAM_ORDER,
			fn( ?string $until_id, int $limit ): ApiResponse => $this->api->list_events( $until_id, $limit ),
			fn( array $event ): bool => $this->process_event( $event ),
			fn( string $event_id ): bool => $this->events->has_order_event( $event_id )
		);
	}

	/**
	 * Fetch and store marketplace orders.
	 *
	 * @return array{fetched:int, stored:int, imported:int, batches:int, failed_to_store:int}
	 */
	public function sync(): array {
		$empty = array(
			'fetched'         => 0,
			'stored'          => 0,
			'imported'        => 0,
			'batches'         => 0,
			'failed_to_store' => 0,
		);

		if ( ! $this->settings->is_configured() || $this->settings->is_disabled() ) {
			return $empty;
		}

		if ( ! $this->scheduler->is_enabled( Scheduler::JOB_SYNC_ORDERS ) ) {
			return $empty;
		}

		$organization_id = $this->settings->organization_id();
		$language        = $this->settings->api_language();

		$fetched         = 0;
		$stored          = 0;
		$failed_to_store = 0;
		$pages           = $this->pages();

		foreach ( $pages as $orders ) {
			$fetched += count( $orders );

			foreach ( $orders as $order ) {
				$saved = $this->orders->save( $order, $organization_id, $language );

				if ( false === $saved ) {
					++$failed_to_store;
					$this->logger->error(
						'Order sync could not store an API order.',
						array( 'inpost_order_id' => $order['inpost_order_id'] )
					);

					continue;
				}

				if ( $saved > 0 ) {
					++$stored;
				}
			}
		}

		$batches = (int) $pages->getReturn();

		// Do not convert stale rows in this pass when any fresh API snapshot failed to persist.
		$import = 0 === $failed_to_store
			? $this->importer->import_pending( max( 1, (int) $this->settings->get( Settings::ORDERS_PAGE_SIZE, 20 ) ) )
			: array(
				'imported' => 0,
				'failed'   => 0,
				'skipped'  => 0,
			);

		$result = array(
			'fetched'         => $fetched,
			'stored'          => $stored,
			'imported'        => (int) $import['imported'],
			'batches'         => $batches,
			'failed_to_store' => $failed_to_store,
		);

		if ( $fetched > 0 || $import['imported'] > 0 || $import['failed'] > 0 || $failed_to_store > 0 ) {
			$this->logger->info( 'Order sync finished.', $result + array( 'failed' => $import['failed'] ) );
		}
		return $result;
	}

	/**
	 * Report what sync() would do, without storing or importing anything.
	 *
	 * @return array{fetched:int, batches:int, new:int, already_imported:int, would_import:int, not_importable:int, job_disabled:bool}
	 */
	public function preview(): array {
		$result = array(
			'fetched'          => 0,
			'batches'          => 0,
			'new'              => 0,
			'already_imported' => 0,
			'would_import'     => 0,
			'not_importable'   => 0,
			'job_disabled'     => false,
		);

		if ( ! $this->settings->is_configured() || $this->settings->is_disabled() ) {
			return $result;
		}

		// sync() does nothing while the job is switched off, so neither does the preview of it.
		if ( ! $this->scheduler->is_enabled( Scheduler::JOB_SYNC_ORDERS ) ) {
			$result['job_disabled'] = true;

			return $result;
		}

		$pages = $this->pages();

		foreach ( $pages as $orders ) {
			$result['fetched'] += count( $orders );

			foreach ( $orders as $order ) {
				$stored = $this->orders->find( (string) $order['inpost_order_id'] );
				$status = (string) ( $order['status'] ?? '' );

				if ( null === $stored ) {
					++$result['new'];
				} elseif ( null !== $stored['wc_order_id'] ) {
					++$result['already_imported'];
					continue;
				}

				// CREATED is not counted separately: it waits for payment, and InPost accepts paid orders itself.
				if ( OrderNormalizer::is_importable( $status ) ) {
					++$result['would_import'];
				} else {
					++$result['not_importable'];
				}
			}
		}

		$result['batches'] = (int) $pages->getReturn();

		return $result;
	}

	/**
	 * Page through the orders endpoint, yielding each page's normalised orders.
	 *
	 * @return \Generator<int, array<int, array<string, mixed>>, mixed, int> Returns the number of pages fetched.
	 */
	private function pages(): \Generator {
		$page_size = min(
			max( 1, (int) $this->settings->get( Settings::ORDERS_PAGE_SIZE, OrdersService::MAX_PAGE_SIZE ) ),
			OrdersService::MAX_PAGE_SIZE
		);

		// The configured cap wins over the constant, which is only the fallback.
		$max_batches = max( 1, (int) $this->settings->get( Settings::ORDERS_MAX_PAGES, self::MAX_BATCHES ) );
		$batches     = 0;
		$offset      = 0;

		while ( $batches < $max_batches ) {
			$response = $this->api->list_orders( null, $page_size, $offset );

			if ( ! $response->success ) {
				$this->logger->warning(
					'Order page fetch failed.',
					array(
						'offset' => $offset,
						'error'  => $response->error,
					)
				);

				break;
			}

			++$batches;

			$orders = OrderNormalizer::normalize_list( $response->data );

			if ( array() === $orders ) {
				break;
			}

			yield $orders;

			// A short page means there is nothing after it.
			if ( count( $orders ) < $page_size ) {
				break;
			}

			$offset += $page_size;
		}

		return $batches;
	}

	/**
	 * React to one order event.
	 *
	 * @param array<string, mixed> $event Normalised event.
	 *
	 * @return bool Whether this call claimed the event.
	 */
	public function process_event( array $event ): bool {
		$language        = $this->settings->api_language();
		$inpost_order_id = trim( (string) ( $event['entity_id'] ?? '' ) );

		$existing = '' !== $inpost_order_id ? $this->orders->find( $inpost_order_id ) : null;

		// Recorded with the WooCommerce order id when we already have one, so the event trail is joined up without
		// a later backfill.
		if ( ! $this->events->record_order_event( $event, $language, $existing['wc_order_id'] ?? null ) ) {
			return false;
		}

		if ( '' === $inpost_order_id ) {
			return true;
		}

		// The event says something changed; the API is asked what it now is. Same rule as offer events, and for
		// the same reason: event payloads arrive out of order.
		$response = $this->api->get_order( $inpost_order_id );

		if ( ! $response->success ) {
			$this->logger->info(
				'Order event could not be resolved against the API.',
				array(
					'inpost_order_id' => $inpost_order_id,
					'status'          => $response->status_code,
				)
			);

			return true;
		}

		$order = OrderNormalizer::normalize( $response->data );

		if ( array() === $order ) {
			return true;
		}

		if ( false === $this->orders->save( $order, $this->settings->organization_id(), $language ) ) {
			$this->logger->error( 'Order event could not store the fetched order.', array( 'inpost_order_id' => $inpost_order_id ) );

			return true;
		}

		$status = (string) ( $order['status'] ?? '' );

		// Import as soon as an order becomes ours to fulfil, rather than waiting for the periodic sync.
		if ( OrderNormalizer::is_importable( $status ) ) {
			$result = $this->importer->import( $inpost_order_id );

			if ( $result['ok'] && $result['wc_order_id'] > 0 ) {
				$this->events->link_order_events( $inpost_order_id, $result['wc_order_id'] );
			}
		} elseif ( null !== $existing && null !== $existing['wc_order_id'] ) {
			// Already converted, and the marketplace status moved on — mirror it onto the WooCommerce order.
			$this->mirror_status( (int) $existing['wc_order_id'], $status, $inpost_order_id );
		}

		/**
		 * Fires after an order event has been recorded and applied.
		 *
		 * @param array $event Normalised event.
		 * @param array $order Normalised order.
		 */
		do_action( 'inpost_vh_order_event_processed', $event, $order );

		return true;
	}

	/**
	 * Mirror a marketplace status change onto the WooCommerce order.
	 *
	 * @param int    $wc_order_id     WooCommerce order id.
	 * @param string $status          InPost status.
	 * @param string $inpost_order_id InPost order id, for the note.
	 */
	private function mirror_status( int $wc_order_id, string $status, string $inpost_order_id ): void {
		$order = wc_get_order( $wc_order_id );

		if ( ! $order instanceof \WC_Order ) {
			return;
		}

		$target = OrderNormalizer::to_wc_status( $status );

		$order->update_meta_data( OrderImporter::META_STATUS, strtoupper( $status ) );

		if ( $order->get_status() === $target ) {
			$order->save();

			return;
		}

		// A completed order is not walked backwards on a late-arriving event. Events can arrive out of order, and
		// re-opening a shipped order would send the merchant chasing a problem that does not exist.
		if ( 'completed' === $order->get_status() && 'processing' === $target ) {
			$order->save();

			return;
		}

		$order->set_status(
			$target,
			sprintf(
				/* translators: 1: InPost status, 2: InPost order id */
				__( 'Status zmieniony na podstawie zdarzenia InPost (%1$s, zamówienie %2$s).', 'inpost-vonhalsky' ),
				strtoupper( $status ),
				$inpost_order_id
			),
			false
		);

		$order->save();
	}
}
