<?php
/**
 * Event polling (F12).
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Events;

use Inpost\VonHalsky\Api\ApiResponse;
use Inpost\VonHalsky\Api\OffersService;
use Inpost\VonHalsky\Config\Settings;
use Inpost\VonHalsky\Log\Logger;
use Inpost\VonHalsky\Offer\OfferRefresher;
use Inpost\VonHalsky\Scheduler\Scheduler;

defined( 'ABSPATH' ) || exit;

/**
 * Walks the event streams backwards and applies what it finds.
 *
 * There are no webhooks, so this is how the plugin learns anything. The walk is newest-first with `untilId`, and
 * it stops when it recognises the previous cursor. CursorAdvance decides whether that counts as caught up.
 *
 * Two rules shape everything here:
 *
 *   1. **Events are triggers, not truth.** An offer event causes a re-fetch of that offer rather than a status
 *      write from the event payload. Both source modules converged on this independently: applying payloads
 *      directly means every duplicated or out-of-order event is a chance to write a status that was already
 *      superseded, and events arrive out of order routinely.
 *
 *   2. **The cursor only moves when the gap is closed.** See CursorAdvance — this is the rule both source modules
 *      get wrong, and getting it wrong loses events with no error anywhere.
 *
 * Stream handlers are registered rather than hard-coded, so the order stream attaches itself once order support
 * exists without this class growing a second copy of the walk.
 */
final class EventSyncService {

	/**
	 * Events per page. The API caps this at 100.
	 */
	public const PAGE_SIZE = 100;

	/**
	 * Pages per run.
	 *
	 * The cap exists so one run cannot spend an unbounded amount of time walking a backlog. Hitting it is not a
	 * failure: the cursor stays put and the next run resumes, which is the behaviour CursorAdvance enforces.
	 */
	public const MAX_PAGES = 10;

	/**
	 * Stream handlers, keyed by stream.
	 *
	 * @var array<string, array{fetch:callable, process:callable, seen:callable}>
	 */
	private array $streams = array();

	/**
	 * Constructor.
	 *
	 * @param Settings       $settings  Settings.
	 * @param OffersService  $offers    Offers API.
	 * @param EventCursor    $cursors   Cursor storage.
	 * @param EventStore     $store     Event storage.
	 * @param OfferRefresher $refresher Offer refresher.
	 * @param Scheduler      $scheduler Scheduler.
	 * @param Logger         $logger    Logger.
	 */
	public function __construct(
		private Settings $settings,
		private OffersService $offers,
		private EventCursor $cursors,
		private EventStore $store,
		private OfferRefresher $refresher,
		private Scheduler $scheduler,
		private Logger $logger
	) {
		$this->register_offer_stream();
	}

	/**
	 * Register the handlers.
	 */
	public function register(): void {
		// run() returns a summary for the CLI and for tests; an action callback must return nothing.
		$that = $this;
		add_action(
			'inpost_vh_sync_events',
			static function ( $stream = EventCursor::STREAM_OFFER ) use ( $that ): void {
				$that->run( is_string( $stream ) && '' !== $stream ? $stream : EventCursor::STREAM_OFFER );
			},
			10,
			1
		);
	}

	/**
	 * Attach a stream handler.
	 *
	 * @param string   $stream  Stream key.
	 * @param callable $fetch   fn(?string $until_id, int $limit): ApiResponse.
	 * @param callable $process fn(array $event): bool — true when handled.
	 * @param callable $seen    fn(string $event_id): bool — whether we already have it.
	 */
	public function add_stream( string $stream, callable $fetch, callable $process, callable $seen ): void {
		$this->streams[ $stream ] = array(
			'fetch'   => $fetch,
			'process' => $process,
			'seen'    => $seen,
		);
	}

	/**
	 * Sweep one stream.
	 *
	 * @param string $stream Stream key; defaults to the offer stream.
	 *
	 * @return array{swept:bool, events:int, pages:int, reason:string}
	 */
	public function run( string $stream = EventCursor::STREAM_OFFER ): array {
		$idle = array(
			'swept'  => false,
			'events' => 0,
			'pages'  => 0,
			'reason' => '',
		);

		if ( ! isset( $this->streams[ $stream ] ) ) {
			$this->logger->warning( 'Event sweep requested for an unknown stream.', array( 'stream' => $stream ) );

			return $idle;
		}

		if ( ! $this->settings->is_configured() || $this->settings->is_disabled() ) {
			return $idle;
		}

		if ( ! $this->scheduler->is_enabled( Scheduler::JOB_SYNC_EVENTS ) ) {
			return $idle;
		}

		$organization_id = $this->settings->organization_id();
		$language        = $this->settings->api_language();

		// The lease is the mutual exclusion: two concurrent sweeps of one stream would each treat the other's
		// events as already-seen and both conclude they had reached the cursor.
		if ( ! $this->cursors->acquire( $stream, $organization_id, $language ) ) {
			$this->logger->debug( 'Event sweep skipped: another worker holds the stream.', array( 'stream' => $stream ) );

			return $idle;
		}

		try {
			return $this->sweep( $stream, $organization_id, $language );
		} catch ( \Throwable $e ) {
			$this->cursors->fail( $stream, $organization_id, $language, $e->getMessage() );

			$this->logger->error(
				'Event sweep failed.',
				array(
					'stream' => $stream,
					'error'  => $e->getMessage(),
				)
			);

			return $idle;
		}
	}

	/**
	 * Walk the stream.
	 *
	 * @param string $stream          Stream key.
	 * @param string $organization_id Organization id.
	 * @param string $language        Language.
	 *
	 * @return array{swept:bool, events:int, pages:int, reason:string}
	 */
	private function sweep( string $stream, string $organization_id, string $language ): array {
		$handler = $this->streams[ $stream ];
		$cursor  = $this->cursors->get( $stream, $organization_id, $language );

		$previous_cursor = $cursor['last_event_id'];

		// A pending resume point means the last run was cut short; continue from there rather than from the top,
		// which would re-walk pages we already processed before reaching the gap again.
		$until_id = CursorAdvance::start_from( $cursor['resume_until_id'] );

		// The newest id seen on THIS sweep chain's first run, carried across resumes — see EventCursor's class
		// docblock. A resumed run starts below the top of the stream, so only the first run's value is usable
		// as the eventual commit id.
		$sweep_newest_id = $cursor['pending_newest_id'];

		$newest_id      = null;
		$oldest_id      = null;
		$reached_cursor = false;
		$stream_ended   = false;
		$pages          = 0;
		$processed      = 0;

		while ( $pages < self::MAX_PAGES ) {
			$response = ( $handler['fetch'] )( $until_id, self::PAGE_SIZE );

			if ( ! $response instanceof ApiResponse || ! $response->success ) {
				$message = $response instanceof ApiResponse ? (string) $response->error : 'unknown error';

				// Stop without committing. Whatever was processed stays processed — the unique index guarantees
				// that is idempotent — but the cursor does not move past a page we could not read.
				$this->cursors->fail( $stream, $organization_id, $language, $message );

				$this->logger->warning(
					'Event page fetch failed; cursor left in place.',
					array(
						'stream' => $stream,
						'page'   => $pages + 1,
						'error'  => $message,
					)
				);

				return array(
					'swept'  => false,
					'events' => $processed,
					'pages'  => $pages,
					'reason' => 'fetch_failed',
				);
			}

			++$pages;

			$events = EventNormalizer::normalize_list( $response->data );
			$count  = count( $events );

			if ( 0 === $count ) {
				$stream_ended = true;
				break;
			}

			foreach ( $events as $event ) {
				if ( null === $newest_id ) {
					// The API returns newest first, so the first event of the first page is the newest overall.
					$newest_id = $event['event_id'];
				}

				$oldest_id = $event['event_id'];

				// Recognising the previous cursor closes the gap. Checked before processing, because the cursor
				// event itself was already handled on the run that committed it.
				if ( null !== $previous_cursor && $event['event_id'] === $previous_cursor ) {
					$reached_cursor = true;
					break 2;
				}

				if ( ( $handler['process'] )( $event ) ) {
					++$processed;
				}
			}

			if ( CursorAdvance::is_last_page( $count, self::PAGE_SIZE ) ) {
				$stream_ended = true;
				break;
			}

			// Walk further back from the oldest event on this page.
			$until_id = $oldest_id;
		}

		$decision = CursorAdvance::decide(
			$previous_cursor,
			$newest_id,
			$oldest_id,
			$reached_cursor,
			$stream_ended,
			$pages,
			self::MAX_PAGES
		);

		// Only the sweep's first run has no stashed value yet; every later resumed run keeps using it.
		if ( null === $sweep_newest_id ) {
			$sweep_newest_id = $newest_id;
		}

		$this->cursors->apply( $stream, $organization_id, $language, $decision, $pages, $processed, $sweep_newest_id );

		$this->logger->info(
			'Event sweep finished.',
			array(
				'stream'    => $stream,
				'action'    => $decision['action'],
				'reason'    => $decision['reason'],
				'pages'     => $pages,
				'processed' => $processed,
				'complete'  => $decision['complete'],
			)
		);

		// An incomplete sweep is queued to continue rather than left for the next scheduled run: events have a
		// limited retention window, so a backlog is worth draining promptly.
		if ( ! $decision['complete'] && CursorAdvance::RESUME === $decision['action'] ) {
			$this->scheduler->enqueue_async( 'inpost_vh_sync_events', array( $stream ), false );
		}

		return array(
			'swept'  => true,
			'events' => $processed,
			'pages'  => $pages,
			'reason' => (string) $decision['reason'],
		);
	}

	/**
	 * Wire the offer stream.
	 */
	private function register_offer_stream(): void {
		$this->add_stream(
			EventCursor::STREAM_OFFER,
			fn( ?string $until_id, int $limit ): ApiResponse => $this->offers->list_events( $until_id, $limit ),
			fn( array $event ): bool => $this->process_offer_event( $event ),
			fn( string $event_id ): bool => $this->store->has_offer_event( $event_id )
		);
	}

	/**
	 * Handle one offer event.
	 *
	 * @param array<string, mixed> $event Normalised event.
	 *
	 * @return bool Whether this call handled it.
	 */
	private function process_offer_event( array $event ): bool {
		$language = $this->settings->api_language();

		// record() is the claim: false means another worker already has it.
		if ( ! $this->store->record_offer_event( $event, $language ) ) {
			return false;
		}

		$inpost_offer_id = (string) ( $event['entity_id'] ?? '' );

		if ( '' === $inpost_offer_id ) {
			$this->logger->debug(
				'Offer event carries no offer id; recorded but not acted on.',
				array( 'event_id' => $event['event_id'] )
			);

			return true;
		}

		// The event is a trigger; the API is asked what is actually true now.
		$refreshed = $this->refresher->refresh_by_inpost_id( $inpost_offer_id );

		if ( ! $refreshed ) {
			// Not an error worth failing the sweep over: the offer may belong to another integration, or the
			// refresh may have hit a transient problem that the staleness sweep will pick up.
			$this->logger->debug(
				'Offer event could not be applied to a local offer.',
				array(
					'event_id'        => $event['event_id'],
					'inpost_offer_id' => $inpost_offer_id,
					'type'            => $event['type'],
				)
			);
		}

		/**
		 * Fires after an offer event has been recorded and applied.
		 *
		 * @param array $event Normalised event.
		 */
		do_action( 'inpost_vh_offer_event_processed', $event );

		return true;
	}
}
