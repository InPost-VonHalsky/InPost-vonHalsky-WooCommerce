<?php
/**
 * Background offer jobs (F09/F16).
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Offer;

use Inpost\VonHalsky\Config\Settings;
use Inpost\VonHalsky\Db\Schema;
use Inpost\VonHalsky\Log\Logger;
use Inpost\VonHalsky\Scheduler\Scheduler;

defined( 'ABSPATH' ) || exit;

/**
 * The recurring jobs that keep offers in step with InPost.
 *
 * Three of them, each bounded by a configured limit so a backlog drains across passes instead of one pass
 * running until the worker is killed:
 *
 *   poll_commands   finish or retry in-flight creates              (every ~3 min)
 *   resync_offers   send offers whose product data changed         (every ~5 min)
 *   refresh_stale   re-read the offers we have heard least about   (every ~5 min)
 *
 * The third one replaces Magento's retention fallback, which re-reads EVERY published offer on every events
 * run — one API call per offer every fifteen minutes, and the largest scaling hazard in that module. Ordering
 * by staleness and taking a fixed slice gives the same eventual coverage at a cost that does not grow with the
 * catalogue.
 */
final class OfferJobs {

	public const HOOK_IMPORT_RECONCILE = 'inpost_vh_reconcile_after_import';

	/**
	 * Closes at InPost an offer whose product left the shop (GOKINT-1146).
	 */
	public const HOOK_CLOSE_WITHDRAWN = 'inpost_vh_close_withdrawn_offer';

	/**
	 * Recalculates InPost prices in batches after the price settings change (GOKINT-1139).
	 */
	public const HOOK_RECALCULATE_PRICES = 'inpost_vh_recalculate_prices';

	/**
	 * Settings that change the InPost price of automatic offers.
	 */
	private const PRICE_SETTINGS = array( Settings::PRICE_SOURCE, Settings::PRICE_PERCENT, Settings::PRICE_ROUNDING );

	/**
	 * Price recalculation.
	 *
	 * @var OfferPriceRecalculator
	 */
	private OfferPriceRecalculator $recalculator;

	/**
	 * Minutes to wait before each retry of a failed close; one retry per entry.
	 */
	private const CLOSE_RETRY_MINUTES = array( 1, 5, 15 );

	/**
	 * Offers evaluated per reconciliation batch after a product import.
	 */
	private const RECONCILE_BATCH = 100;

	/**
	 * Constructor.
	 *
	 * @param Settings                    $settings  Settings.
	 * @param OfferRepository             $offers    Offer repository.
	 * @param CommandPoller               $poller    Command poller.
	 * @param SendOfferService            $sender    Sender.
	 * @param OfferRefresher              $refresher Refresher.
	 * @param ProductHooks                $products  Product change evaluation.
	 * @param Scheduler                   $scheduler Scheduler.
	 * @param Logger                      $logger    Logger.
	 * @param OfferLifecycle              $lifecycle Close / reopen.
	 * @param OfferPriceRecalculator|null $recalculator Price recalculation; built from the others when omitted.
	 */
	public function __construct(
		private Settings $settings,
		private OfferRepository $offers,
		private CommandPoller $poller,
		private SendOfferService $sender,
		private OfferRefresher $refresher,
		private ProductHooks $products,
		private Scheduler $scheduler,
		private Logger $logger,
		private OfferLifecycle $lifecycle,
		?OfferPriceRecalculator $recalculator = null
	) {
		$this->recalculator = $recalculator ?? new OfferPriceRecalculator( $offers, new OfferPriceResolver( $settings ), $logger );
	}

	/**
	 * Register the handlers.
	 */
	public function register(): void {
		add_action( 'inpost_vh_poll_commands', array( $this, 'poll_commands' ) );
		add_action( 'inpost_vh_sync_updated_offers', array( $this, 'resync_offers' ) );
		add_action( 'inpost_vh_refresh_stale_offers', array( $this, 'refresh_stale' ) );

		add_action( self::HOOK_IMPORT_RECONCILE, array( $this, 'reconcile_after_import' ), 10, 1 );

		// ProductHooks announces an import rather than scheduling work itself, so the scheduling policy lives
		// here with the other jobs.
		add_action( 'inpost_vh_products_imported', array( $this, 'schedule_reconciliation' ) );

		// ProductHooks announces offers whose product left the shop; they are closed here, off the request.
		add_action( 'inpost_vh_offer_withdrawn', array( $this, 'schedule_close' ), 10, 1 );
		add_action( 'inpost_vh_offer_restored', array( $this, 'cancel_close' ), 10, 1 );
		add_action( self::HOOK_CLOSE_WITHDRAWN, array( $this, 'close_withdrawn' ), 10, 1 );

		// A price settings change reprices the automatic offers: the first batch right away, the rest here.
		add_action( 'update_option_' . Settings::OPTION, array( $this, 'on_settings_updated' ), 10, 2 );
		add_action( self::HOOK_RECALCULATE_PRICES, array( $this, 'recalculate_prices' ), 10, 1 );
	}

	/**
	 * Finish or retry in-flight creates.
	 */
	public function poll_commands(): void {
		if ( ! $this->ready( Scheduler::JOB_POLL_COMMANDS ) ) {
			return;
		}

		$this->poller->run( $this->limit( Settings::POLL_LIMIT, 50 ) );
	}

	/**
	 * Send offers whose product data changed.
	 */
	public function resync_offers(): void {
		if ( ! $this->ready( Scheduler::JOB_RESYNC_OFFERS ) ) {
			return;
		}

		$limit  = $this->limit( Settings::RESYNC_LIMIT, 50 );
		$offers = $this->offers->pending_resync( $limit );

		if ( array() === $offers ) {
			return;
		}

		$sent   = 0;
		$failed = 0;

		foreach ( $offers as $offer ) {
			$result = $this->sender->send( (int) $offer['entity_id'] );

			if ( $result['sent'] ) {
				++$sent;
				continue;
			}

			++$failed;

			// A validation failure will keep failing until the merchant fixes it, so it must not sit in the
			// queue being retried every five minutes. SendOfferService already cleared require_api_sync for
			// permanent failures; this covers the validation branch, which never reaches the API at all.
			if ( 'invalid' === $result['action'] ) {
				$this->offers->save_remote( (int) $offer['entity_id'], array( 'require_api_sync' => 0 ) );
			}
		}

		$this->logger->info(
			'Resynced changed offers.',
			array(
				'batch'  => count( $offers ),
				'sent'   => $sent,
				'failed' => $failed,
			)
		);
	}

	/**
	 * Re-read the offers we have heard least about.
	 */
	public function refresh_stale(): void {
		if ( ! $this->ready( Scheduler::JOB_REFRESH_STALE ) ) {
			return;
		}

		$limit  = $this->limit( Settings::BATCH_SIZE, 20 );
		$offers = $this->offers->stalest_published( $limit );

		if ( array() === $offers ) {
			return;
		}

		$result = $this->refresher->refresh_many(
			array_map( static fn( array $o ): int => (int) $o['entity_id'], $offers )
		);

		$this->logger->debug( 'Refreshed the stalest offers.', $result + array( 'batch' => count( $offers ) ) );
	}

	/**
	 * Queue reconciliation after a product import.
	 *
	 * One chained batch series, scheduled a few minutes out so it starts after the import finishes rather
	 * than competing with it for the same workers.
	 */
	public function schedule_reconciliation(): void {
		if ( ! $this->scheduler->available() ) {
			return;
		}

		if ( $this->scheduler->is_pending( self::HOOK_IMPORT_RECONCILE ) ) {
			return;
		}

		$this->scheduler->schedule_single(
			time() + 5 * MINUTE_IN_SECONDS,
			self::HOOK_IMPORT_RECONCILE,
			array( 0 )
		);

		$this->logger->info( 'Scheduled offer reconciliation after a product import.' );
	}

	/**
	 * Re-evaluate offers in batches after an import.
	 *
	 * Walks the offer table by id rather than re-reading the imported rows: the import may have touched
	 * products with no offers at all, and what matters is which offers now disagree with their product.
	 *
	 * @param int $after_id Continue after this offer id.
	 */
	public function reconcile_after_import( int $after_id = 0 ): void {
		global $wpdb;

		$table = Schema::table( Schema::OFFER );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to invalidate.
		$product_ids = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT DISTINCT product_id FROM %i
				  WHERE entity_id > %d AND product_id > 0
			   ORDER BY entity_id ASC
				  LIMIT %d',
				$table,
				max( 0, $after_id ),
				self::RECONCILE_BATCH
			)
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to invalidate.
		$last_id = (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT MAX(entity_id) FROM (
				    SELECT entity_id FROM %i WHERE entity_id > %d ORDER BY entity_id ASC LIMIT %d
				 ) AS batch',
				$table,
				max( 0, $after_id ),
				self::RECONCILE_BATCH
			)
		);

		$flagged = 0;

		foreach ( (array) $product_ids as $product_id ) {
			$flagged += $this->products->evaluate( (int) $product_id );
		}

		if ( $flagged > 0 ) {
			$this->logger->info(
				'Reconciliation flagged offers after an import.',
				array(
					'after_id' => $after_id,
					'flagged'  => $flagged,
				)
			);
		}

		// Continue while the batch was full; stop when it was short or empty.
		if ( $last_id > $after_id && count( (array) $product_ids ) > 0 ) {
			$this->scheduler->enqueue_async( self::HOOK_IMPORT_RECONCILE, array( $last_id ) );

			return;
		}

		delete_transient( 'inpost_vh_import_reconcile' );
	}

	/**
	 * Start a price recalculation when a price setting changed.
	 *
	 * @param mixed $old_value Settings before the save.
	 * @param mixed $new_value Settings after the save.
	 */
	public function on_settings_updated( $old_value, $new_value ): void {
		$old_value = is_array( $old_value ) ? $old_value : array();
		$new_value = is_array( $new_value ) ? $new_value : array();
		$defaults  = Settings::defaults();

		foreach ( self::PRICE_SETTINGS as $key ) {
			if ( (string) ( $old_value[ $key ] ?? $defaults[ $key ] ) !== (string) ( $new_value[ $key ] ?? $defaults[ $key ] ) ) {
				// A new pass starts from the first offer, so a pass still running for the previous values ends.
				$this->scheduler->unschedule( self::HOOK_RECALCULATE_PRICES );
				$this->recalculate_prices( 0 );

				return;
			}
		}
	}

	/**
	 * Recalculate one batch of InPost prices and queue the next.
	 *
	 * The settings in memory are re-read first: during the save that started the pass, the Settings object may
	 * still hold the values from before it.
	 *
	 * @param int|mixed $after_id Continue after this offer id.
	 */
	public function recalculate_prices( $after_id = 0 ): void {
		$this->settings->flush();

		$result = $this->recalculator->run( (int) $after_id );

		if ( ! $result['done'] ) {
			$this->scheduler->enqueue_async( self::HOOK_RECALCULATE_PRICES, array( $result['last_id'] ) );
		}
	}

	/**
	 * Queue the close of an offer whose product left the shop.
	 *
	 * @param int|mixed $offer_id Local offer id.
	 */
	public function schedule_close( $offer_id ): void {
		$offer_id = (int) $offer_id;

		if ( $offer_id <= 0 ) {
			return;
		}

		delete_transient( self::close_attempts_key( $offer_id ) );

		if ( 0 === $this->scheduler->enqueue_async( self::HOOK_CLOSE_WITHDRAWN, array( $offer_id ) )
			&& ! $this->scheduler->is_pending( self::HOOK_CLOSE_WITHDRAWN, array( $offer_id ) ) ) {
			// No Action Scheduler: closing inline is slower for this request, but leaving the offer selling is
			// worse.
			$this->close_withdrawn( $offer_id );
		}
	}

	/**
	 * Drop a pending close: the product is back in the shop.
	 *
	 * @param int|mixed $offer_id Local offer id.
	 */
	public function cancel_close( $offer_id ): void {
		$offer_id = (int) $offer_id;

		$this->scheduler->unschedule( self::HOOK_CLOSE_WITHDRAWN, array( $offer_id ) );
		delete_transient( self::close_attempts_key( $offer_id ) );
	}

	/**
	 * Close an offer whose product left the shop, retrying failures.
	 *
	 * Re-checks everything, because the product may be back or the offer closed by hand since the job was
	 * queued. An offer not selling yet (under review) is left to ProductHooks::on_offer_refreshed().
	 *
	 * @param int|mixed $offer_id Local offer id.
	 */
	public function close_withdrawn( $offer_id ): void {
		$offer_id = (int) $offer_id;
		$offer    = $this->offers->find( $offer_id );

		if ( null === $offer || empty( $offer['product_removed'] ) || ProductWithdrawal::CLOSE !== ProductWithdrawal::decide( $offer ) ) {
			delete_transient( self::close_attempts_key( $offer_id ) );

			return;
		}

		$result = $this->lifecycle->close( $offer_id );

		if ( $result['ok'] ) {
			delete_transient( self::close_attempts_key( $offer_id ) );
			$this->logger->info( 'Closed the InPost offer of a product that left the shop.', array( 'offer_id' => $offer_id ) );

			return;
		}

		$attempt = (int) get_transient( self::close_attempts_key( $offer_id ) );

		if ( $attempt < count( self::CLOSE_RETRY_MINUTES ) ) {
			set_transient( self::close_attempts_key( $offer_id ), $attempt + 1, DAY_IN_SECONDS );
			$this->scheduler->schedule_single(
				time() + self::CLOSE_RETRY_MINUTES[ $attempt ] * MINUTE_IN_SECONDS,
				self::HOOK_CLOSE_WITHDRAWN,
				array( $offer_id )
			);

			return;
		}

		delete_transient( self::close_attempts_key( $offer_id ) );
		$this->offers->save_remote( $offer_id, array( 'last_api_error' => $result['message'] ) );
		$this->logger->error(
			'Could not close the InPost offer of a product that left the shop; close it by hand.',
			array(
				'offer_id' => $offer_id,
				'error'    => $result['message'],
			)
		);
	}

	/**
	 * Transient counting the failed closes of one offer.
	 *
	 * @param int $offer_id Local offer id.
	 */
	private static function close_attempts_key( int $offer_id ): string {
		return 'inpost_vh_close_attempts_' . $offer_id;
	}

	/**
	 * Whether a job should do anything.
	 *
	 * @param string $job Job key.
	 */
	private function ready( string $job ): bool {
		if ( ! $this->settings->is_configured() || $this->settings->is_disabled() ) {
			return false;
		}

		return $this->scheduler->is_enabled( $job );
	}

	/**
	 * A job's batch limit, read from its dedicated setting.
	 *
	 * Deliberately keyed on real Settings constants rather than a composed "cron_{job}_limit" string. A
	 * composed key that happens not to exist silently falls back to the default, which is exactly the class
	 * of defect that makes Magento's email toggle inert — the UI appears to control something it does not.
	 *
	 * @param string $setting_key Settings key.
	 * @param int    $fallback    Default.
	 */
	private function limit( string $setting_key, int $fallback ): int {
		$value = (int) $this->settings->get( $setting_key, $fallback );

		return $value > 0 ? $value : $fallback;
	}
}
