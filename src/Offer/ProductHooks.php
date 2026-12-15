<?php
/**
 * Product change tracking (F09).
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Offer;

use Inpost\VonHalsky\Config\Settings;
use Inpost\VonHalsky\Db\Schema;
use Inpost\VonHalsky\Log\Logger;

defined( 'ABSPATH' ) || exit;

/**
 * Notices when a WooCommerce product changes and flags its offers for resend.
 *
 * Magento's equivalent observer flags every offer of a product on every save, unconditionally. That is correct
 * in Magento, where a product save is an admin action. It is actively dangerous in WooCommerce, where
 * `woocommerce_update_product` also fires:
 *
 *   - once per row during a CSV import (thousands of times in a minute)
 *   - on every stock decrement, i.e. on every order placed
 *   - repeatedly during bulk edit, and from any plugin that touches a product programmatically
 *
 * Flagging is cheap, but each flagged offer becomes an API call later, so an unguarded implementation turns a
 * 5,000-row import into 5,000 marketplace updates. Three defences:
 *
 *   1. **Comparison.** Price, stock, tax rate and the product's image list are the only changes worth a
 *      resend, and they are compared against the last stored snapshot rather than assumed to have changed.
 *   2. **Deferral.** Flagging happens once per request at `shutdown`, so a product touched forty times in one
 *      request is evaluated once.
 *   3. **Import suppression.** While WooCommerce reports an import in progress, flagging is skipped entirely
 *      and a single reconciliation pass is queued instead.
 *
 * The stored price and stock are also updated here, so the offer row keeps reflecting the shop even when a
 * resend is not warranted.
 */
final class ProductHooks {

	/**
	 * Product ids touched during this request.
	 *
	 * @var array<int, true>
	 */
	private array $touched = array();

	/**
	 * Whether the shutdown handler is attached.
	 *
	 * @var bool
	 */
	private bool $deferred = false;

	/**
	 * Product meta holding the image fingerprint last evaluated for that product.
	 */
	private const IMAGE_FINGERPRINT_META = '_inpost_vh_image_fingerprint';

	/**
	 * InPost price.
	 *
	 * @var OfferPriceResolver
	 */
	private OfferPriceResolver $prices;

	/**
	 * Constructor.
	 *
	 * @param Settings                $settings Settings.
	 * @param OfferRepository         $offers   Offer repository.
	 * @param Logger                  $logger   Logger.
	 * @param ImageCollector          $images   Image collector.
	 * @param OfferPriceResolver|null $prices InPost price; built from the settings when omitted.
	 */
	public function __construct(
		private Settings $settings,
		private OfferRepository $offers,
		private Logger $logger,
		private ImageCollector $images,
		?OfferPriceResolver $prices = null
	) {
		$this->prices = $prices ?? new OfferPriceResolver( $settings );
	}

	/**
	 * Register the hooks.
	 */
	public function register(): void {
		add_action( 'woocommerce_update_product', array( $this, 'touch' ), 10, 1 );
		add_action( 'woocommerce_new_product', array( $this, 'touch' ), 10, 1 );
		// A variation saves through its own hooks, never through woocommerce_update_product.
		add_action( 'woocommerce_update_product_variation', array( $this, 'touch' ), 10, 1 );
		add_action( 'woocommerce_new_product_variation', array( $this, 'touch' ), 10, 1 );

		// Stock changes do not always come through update_product.
		add_action( 'woocommerce_product_set_stock', array( $this, 'touch_product_object' ), 10, 1 );
		add_action( 'woocommerce_variation_set_stock', array( $this, 'touch_product_object' ), 10, 1 );

		// Gallery edits change the image URLs that ride in the payload.
		add_action( 'delete_attachment', array( $this, 'touch_attachment_parent' ), 10, 1 );
		add_action( 'inpost_vh_draft_offer_created', array( $this, 'on_draft_offer_created' ), 10, 2 );

		// A trashed, deleted or unpublished product must stop being offered; published again, it may be offered
		// again (GOKINT-1146). Trashing also transitions the status, which on_status_transition() leaves to
		// wp_trash_post. Restoring from the trash comes back as a transition too.
		add_action( 'wp_trash_post', array( $this, 'on_product_removed' ), 10, 1 );
		add_action( 'before_delete_post', array( $this, 'on_product_removed' ), 10, 1 );
		add_action( 'transition_post_status', array( $this, 'on_status_transition' ), 10, 3 );

		// InPost counts the offered quantity down on its own; see restock_sold_out().
		add_action( 'inpost_vh_offer_refreshed', array( $this, 'on_offer_refreshed' ), 10, 3 );
		add_action( 'inpost_vh_offer_event_processed', array( $this, 'on_offer_event' ), 10, 1 );
	}

	/**
	 * Note that a product changed.
	 *
	 * @param int|mixed $product_id Product id.
	 */
	public function touch( $product_id ): void {
		$product_id = (int) $product_id;

		if ( $product_id <= 0 ) {
			return;
		}

		if ( ! (bool) $this->settings->get( Settings::AUTO_SYNC, true ) ) {
			return;
		}

		if ( $this->import_in_progress() ) {
			// A CSV import fires this per row. Evaluating each one would flag the whole catalogue; one
			// reconciliation pass after the import is both cheaper and more accurate.
			$this->queue_reconciliation();

			return;
		}

		$this->touched[ $product_id ] = true;

		if ( ! $this->deferred ) {
			$this->deferred = true;

			// Deferred to shutdown so a product saved several times in one request is evaluated once, after
			// every plugin has finished writing to it.
			add_action( 'shutdown', array( $this, 'flush' ), 5 );
		}
	}

	/**
	 * Note a change from a WC_Product object.
	 *
	 * @param mixed $product Product object.
	 */
	public function touch_product_object( $product ): void {
		if ( $product instanceof \WC_Product ) {
			$this->touch( $product->get_id() );
		}
	}

	/**
	 * Note a change when a product image is deleted.
	 *
	 * @param int|mixed $attachment_id Attachment id.
	 */
	public function touch_attachment_parent( $attachment_id ): void {
		$parent = (int) wp_get_post_parent_id( (int) $attachment_id );

		if ( $parent > 0 && 'product' === get_post_type( $parent ) ) {
			$this->touch( $parent );
		}
	}

	/**
	 * Seed a product snapshot when its draft offer is first created.
	 *
	 * This keeps a newly created offer's baseline independent of the moment it is made live, while legacy
	 * offers without this meta still follow the normal catch-up resend path.
	 *
	 * @param int $offer_id   Offer id.
	 * @param int $product_id Product id.
	 */
	public function on_draft_offer_created( int $offer_id, int $product_id ): void {
		unset( $offer_id );
		$this->evaluate( $product_id );
	}

	/**
	 * Evaluate every product touched during this request.
	 */
	public function flush(): void {
		$product_ids   = $this->with_variations( array_keys( $this->touched ) );
		$this->touched = array();

		if ( array() === $product_ids ) {
			return;
		}

		$flagged = 0;

		foreach ( $product_ids as $product_id ) {
			$flagged += $this->evaluate( $product_id );
		}

		if ( $flagged > 0 ) {
			$this->logger->debug(
				'Flagged offers for resend after product changes.',
				array(
					'products' => count( $product_ids ),
					'offers'   => $flagged,
				)
			);
		}
	}

	/**
	 * Touched ids plus the variations of any variable product among them.
	 *
	 * Offers are keyed by variation id, and a variation that manages stock or its tax class at parent level
	 * changes when its parent is saved.
	 *
	 * @param int[] $product_ids Touched ids.
	 *
	 * @return int[]
	 */
	private function with_variations( array $product_ids ): array {
		$all = array();

		foreach ( $product_ids as $product_id ) {
			$all[ (int) $product_id ] = (int) $product_id;
			$product                  = wc_get_product( (int) $product_id );

			if ( $product instanceof \WC_Product && $product->is_type( 'variable' ) ) {
				foreach ( $product->get_children() as $child ) {
					$all[ (int) $child ] = (int) $child;
				}
			}
		}

		return array_values( $all );
	}

	/**
	 * Decide whether a product's offers need resending, and update the stored snapshot.
	 *
	 * @param int $product_id Product id.
	 *
	 * @return int Offers flagged.
	 */
	public function evaluate( int $product_id ): int {
		$offers = $this->offers->find_by_product( $product_id );

		if ( array() === $offers ) {
			return 0;
		}

		$product = wc_get_product( $product_id );

		if ( ! $product instanceof \WC_Product ) {
			return 0;
		}

		$quantity = $this->current_stock( $product );
		$tax_rate = TaxRateInfo::for_product( $product, $this->settings );

		// Images ride in the payload but have no column of their own, so they are compared by fingerprint. A
		// product evaluated before this existed has no stored value, which reads as '' and therefore as a change:
		// one catch-up resend per live offer, the same rule as a missing price or stock snapshot.
		$image_fingerprint = $this->images->fingerprint( $product );
		$images_changed    = (string) get_post_meta( $product->get_id(), self::IMAGE_FINGERPRINT_META, true ) !== $image_fingerprint;

		$flagged = 0;

		foreach ( $offers as $offer ) {
			$offer_id = (int) $offer['entity_id'];

			// Its product left the shop: the offer is being closed and its zero stock must stay.
			if ( ! empty( $offer['product_removed'] ) ) {
				continue;
			}

			// Per offer: the InPost price depends on the offer's own price mode (GOKINT-1139).
			$stored = $this->offers->price_row( $offer_id );
			$price  = $this->prices->resolve( $product, $stored ?? array() );

			// Drafts are not on the marketplace, so there is nothing to keep in step.
			if ( ! empty( $offer['is_draft'] ) ) {
				$this->write_snapshot( $offer_id, $price, $quantity, $tax_rate );

				continue;
			}

			$changed = $this->snapshot_differs( $offer_id, $stored, $price['amount'], $quantity, $tax_rate ) || $images_changed;

			$this->write_snapshot( $offer_id, $price, $quantity, $tax_rate );

			if ( ! $changed ) {
				continue;
			}

			$this->offers->flag_for_sync( array( $offer_id ) );
			++$flagged;
		}

		update_post_meta( $product->get_id(), self::IMAGE_FINGERPRINT_META, $image_fingerprint );

		return $flagged;
	}

	/**
	 * Restock an offer whose refresh moved it into SOLDOUT.
	 *
	 * Only the transition counts, so an offer InPost keeps sold out is not resent on every later refresh. This
	 * catches sell-outs the staleness sweep finds; the SOLDOUT event, handled in on_offer_event(), is the
	 * primary trigger.
	 *
	 * @param int|mixed    $offer_id Local offer id.
	 * @param string|mixed $status   Status after the refresh.
	 * @param string|mixed $previous Status before the refresh.
	 */
	public function on_offer_refreshed( $offer_id, $status, $previous = '' ): void {
		// An offer whose product left the shop while it was not closable yet (a create in flight, under review)
		// is closed as soon as a refresh shows it selling.
		if ( ProductWithdrawal::is_selling( (string) $status ) ) {
			$offer = $this->offers->find( (int) $offer_id );

			if ( null !== $offer && ! empty( $offer['product_removed'] ) ) {
				$this->request_close( (int) $offer_id );

				return;
			}
		}

		if ( OfferStatus::SOLDOUT !== strtoupper( (string) $status ) || OfferStatus::SOLDOUT === strtoupper( (string) $previous ) ) {
			return;
		}

		$offer = $this->offers->find( (int) $offer_id );

		if ( null !== $offer ) {
			$this->restock_sold_out( $offer );
		}
	}

	/**
	 * Restock an offer InPost reports sold out through its event stream.
	 *
	 * A restock resend does not change the local status, which stays SOLDOUT until a later refresh. A second
	 * sale in that window leaves the status SOLDOUT on both sides of the refresh, so the transition in
	 * on_offer_refreshed() never fires and the offer stayed sold out for good. Every sell-out has its own event,
	 * and the event store hands each event over once, so each one restocks exactly once. A resend with a
	 * quantity of at least one does not sell the offer out, so this cannot loop.
	 *
	 * @param array<string, mixed>|mixed $event Normalised offer event, already applied by a refresh.
	 */
	public function on_offer_event( $event ): void {
		if ( ! is_array( $event ) || OfferStatus::SOLDOUT !== strtoupper( (string) ( $event['type'] ?? '' ) ) ) {
			return;
		}

		$offer = $this->offers->find_by_inpost_id( (string) ( $event['entity_id'] ?? '' ) );

		if ( null !== $offer ) {
			$this->restock_sold_out( $offer );
		}
	}

	/**
	 * Restock a sold-out offer while the shop still sells the product without counting stock.
	 *
	 * A product that does not manage stock is offered with a nominal quantity. InPost counts that quantity
	 * down with every sale and marks the offer SOLDOUT, while the shop keeps the product in stock and its
	 * snapshot never changes, so nothing would ever resend it. InPost's guideline for SOLDOUT is to replenish
	 * the stock, which a resend does.
	 *
	 * A product that manages stock is left alone: its quantity follows the shop, which the order import
	 * reduces, and replenishing from a count the import has not reduced yet would sell stock the shop no longer
	 * has. The offer must still be SOLDOUT, so a late event for an offer since restocked or closed sends nothing.
	 *
	 * @param array<string, mixed> $offer Offer row.
	 */
	private function restock_sold_out( array $offer ): void {
		if ( OfferStatus::SOLDOUT !== strtoupper( (string) ( $offer['status'] ?? '' ) ) || ! empty( $offer['is_draft'] ) || ! empty( $offer['product_removed'] ) ) {
			return;
		}

		if ( ! (bool) $this->settings->get( Settings::AUTO_SYNC, true ) ) {
			return;
		}

		$product = wc_get_product( (int) ( $offer['product_id'] ?? 0 ) );

		if ( ! $product instanceof \WC_Product || $product->managing_stock() || ! $product->is_in_stock() ) {
			return;
		}

		$offer_id = (int) $offer['entity_id'];

		// The resend carries the stored snapshot, which is not kept current while automatic sync is off; a stale
		// zero would resend the offer still sold out.
		$this->write_snapshot(
			$offer_id,
			$this->prices->resolve( $product, $this->offers->price_row( $offer_id ) ?? array() ),
			$this->current_stock( $product ),
			TaxRateInfo::for_product( $product, $this->settings )
		);

		// A sell-out seen both as a refresh transition and as an event is restocked by one resend.
		if ( ! empty( $offer['require_api_sync'] ) ) {
			return;
		}

		$this->offers->flag_for_sync( array( $offer_id ) );

		$this->logger->info(
			'InPost sold out an offer for a product without stock management; flagged it to restock.',
			array(
				'offer_id'   => $offer_id,
				'product_id' => $product->get_id(),
			)
		);
	}

	/**
	 * Withdraw the offers of a product that was trashed or deleted.
	 *
	 * The offer is not deleted: it may still be live at InPost, and losing the record would leave it selling
	 * untracked. It is closed at InPost instead (see withdraw()).
	 *
	 * @param int|mixed $post_id Post id.
	 */
	public function on_product_removed( $post_id ): void {
		$post_id = (int) $post_id;
		$type    = $post_id > 0 ? get_post_type( $post_id ) : false;

		if ( 'product' !== $type && 'product_variation' !== $type ) {
			return;
		}

		$this->withdraw( $this->with_children( $post_id, (string) $type ), 'removed' );
	}

	/**
	 * Follow a product's publication: withdraw its offers when it is unpublished, allow them again when it is
	 * published.
	 *
	 * Trashing is left to wp_trash_post, and a brand-new product has no offers. A disabled variation is saved
	 * as "private", so this also covers switching off one variation.
	 *
	 * @param string|mixed $new_status New post status.
	 * @param string|mixed $old_status Old post status.
	 * @param mixed        $post       Post.
	 */
	public function on_status_transition( $new_status, $old_status, $post ): void {
		if ( ! $post instanceof \WP_Post || ! in_array( $post->post_type, array( 'product', 'product_variation' ), true ) ) {
			return;
		}

		$new_status = (string) $new_status;
		$old_status = (string) $old_status;

		if ( $new_status === $old_status || in_array( $new_status, array( 'trash', 'auto-draft', 'inherit' ), true ) ) {
			return;
		}

		$ids = $this->with_children( (int) $post->ID, $post->post_type );

		if ( 'publish' === $new_status ) {
			$this->restore( $ids );

			return;
		}

		if ( 'publish' === $old_status ) {
			$this->withdraw( $ids, 'unpublished' );
		}
	}

	/**
	 * Take the offers of products that can no longer be bought in the shop off InPost.
	 *
	 * Every offer is flagged product_removed (shown on the offers list) and loses any pending resend. An offer
	 * that never reached InPost only becomes a local draft. One that sells at InPost gets a zero stock snapshot
	 * and is closed there by a background job, with retries (OfferJobs::close_withdrawn()). One that is not
	 * closable yet is closed once a refresh shows it selling (on_offer_refreshed()).
	 *
	 * @param int[]  $product_ids Product and variation ids.
	 * @param string $reason      removed|unpublished, for the log.
	 */
	public function withdraw( array $product_ids, string $reason ): void {
		$offers = $this->offers->find_by_products( $product_ids );

		if ( array() === $offers ) {
			return;
		}

		$closing = 0;

		foreach ( $offers as $offer ) {
			$offer_id = (int) $offer['entity_id'];
			$decision = ProductWithdrawal::decide( $offer );
			$local    = array( 'product_removed' => 1 );

			if ( ProductWithdrawal::LOCAL === $decision ) {
				$local['is_draft'] = 1;
			}

			$saved = $this->offers->save_local( $offer_id, $local )
				&& $this->offers->save_remote( $offer_id, array( 'require_api_sync' => 0 ) );

			if ( ProductWithdrawal::CLOSE === $decision || ProductWithdrawal::WAIT === $decision ) {
				// If the close fails for good, the offer at least does not sell stock the shop no longer has
				// once it is sent again.
				$saved = $this->offers->save_satellite(
					$offer_id,
					'stock',
					array(
						'quantity' => 0,
						'unit'     => $this->settings->get_string( Settings::DEFAULT_STOCK_UNIT, 'UNIT' ),
					)
				) && $saved;
			}

			if ( ! $saved ) {
				$this->logger->error( 'The offer of a removed product could not be updated.', array( 'offer_id' => $offer_id ) );
			}

			if ( ProductWithdrawal::CLOSE === $decision ) {
				$this->request_close( $offer_id );
				++$closing;
			}
		}

		$this->logger->warning(
			'Products left the shop; their InPost offers are being withdrawn.',
			array(
				'reason'   => $reason,
				'products' => $product_ids,
				'offers'   => count( $offers ),
				'closing'  => $closing,
			)
		);
	}

	/**
	 * Allow the offers of products published again.
	 *
	 * Offers are not reopened at InPost on their own: the merchant reopens them from the offers list once the
	 * product is ready. Their stock and price are evaluated again so the snapshot follows the product.
	 *
	 * @param int[] $product_ids Product and variation ids.
	 */
	public function restore( array $product_ids ): void {
		$restored = 0;

		foreach ( $this->offers->find_by_products( $product_ids ) as $offer ) {
			if ( empty( $offer['product_removed'] ) ) {
				continue;
			}

			$offer_id = (int) $offer['entity_id'];

			$this->offers->save_local( $offer_id, array( 'product_removed' => 0 ) );

			/**
			 * Fires when an offer's product is back in the shop, so a pending close can be dropped.
			 *
			 * @param int $offer_id Local offer id.
			 */
			do_action( 'inpost_vh_offer_restored', $offer_id );

			++$restored;
		}

		if ( 0 === $restored ) {
			return;
		}

		foreach ( $product_ids as $product_id ) {
			$this->touch( $product_id );
		}

		$this->logger->info(
			'Products are back in the shop; their InPost offers can be reopened.',
			array(
				'products' => $product_ids,
				'offers'   => $restored,
			)
		);
	}

	/**
	 * Ask for an offer to be closed at InPost in the background.
	 *
	 * The scheduling policy lives in OfferJobs, like the import reconciliation.
	 *
	 * @param int $offer_id Local offer id.
	 */
	private function request_close( int $offer_id ): void {
		/**
		 * Fires when an offer must be closed at InPost because its product left the shop.
		 *
		 * @param int $offer_id Local offer id.
		 */
		do_action( 'inpost_vh_offer_withdrawn', $offer_id );
	}

	/**
	 * A product id plus, for a variable product, its variations: a variable product is never an offer itself,
	 * its variations are.
	 *
	 * @param int    $post_id Post id.
	 * @param string $type    Post type.
	 *
	 * @return int[]
	 */
	private function with_children( int $post_id, string $type ): array {
		$product = 'product' === $type ? wc_get_product( $post_id ) : null;

		return $product instanceof \WC_Product && $product->is_type( 'variable' )
			? array_merge( array( $post_id ), array_map( 'intval', $product->get_children() ) )
			: array( $post_id );
	}

	/**
	 * Whether WooCommerce is importing.
	 */
	private function import_in_progress(): bool {
		if ( defined( 'WP_IMPORTING' ) && constant( 'WP_IMPORTING' ) ) {
			return true;
		}

		// The CSV importer runs over AJAX with this action.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only detection of the importer.
		$action = isset( $_REQUEST['action'] ) ? sanitize_key( wp_unslash( (string) $_REQUEST['action'] ) ) : '';

		return in_array( $action, array( 'woocommerce_do_ajax_product_import', 'wc_product_csv_import' ), true );
	}

	/**
	 * Queue one reconciliation pass after an import.
	 *
	 * Idempotent: called once per imported row, but only the first call schedules anything.
	 */
	private function queue_reconciliation(): void {
		if ( false !== get_transient( 'inpost_vh_import_reconcile' ) ) {
			return;
		}

		set_transient( 'inpost_vh_import_reconcile', '1', 15 * MINUTE_IN_SECONDS );

		/**
		 * Fires once when a product import is detected.
		 *
		 * The offers subsystem schedules a single reconciliation pass rather than reacting per row.
		 */
		do_action( 'inpost_vh_products_imported' );

		$this->logger->info( 'Product import detected; queued one reconciliation pass instead of per-row flagging.' );
	}

	/**
	 * The stock quantity to compare.
	 *
	 * @param \WC_Product $product Product.
	 */
	private function current_stock( \WC_Product $product ): int {
		if ( ! $product->managing_stock() ) {
			// Unmanaged stock: in-stock products are offered with a nominal quantity, since InPost requires
			// one. Reporting zero would mark the offer sold out.
			return $product->is_in_stock() ? 1 : 0;
		}

		return (int) $product->get_stock_quantity();
	}

	/**
	 * Whether the stored price, tax rate or stock differs from the product's.
	 *
	 * @param int                       $offer_id Offer id.
	 * @param array<string, mixed>|null $stored   Stored price row, null when there is none.
	 * @param string                    $price    Current InPost price.
	 * @param int                       $quantity Current quantity.
	 * @param string                    $tax_rate Current tax rate label.
	 */
	private function snapshot_differs( int $offer_id, ?array $stored, string $price, int $quantity, string $tax_rate ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to invalidate.
		$stored_stock = $wpdb->get_var(
			$wpdb->prepare( 'SELECT quantity FROM %i WHERE offer_id = %d', Schema::table( Schema::OFFER_STOCK ), $offer_id )
		);

		// No snapshot yet: this is the first evaluation, so a resend is warranted.
		if ( null === $stored || null === $stored_stock ) {
			return true;
		}

		// Compared as fixed-point strings, not floats: 19.90 and 19.9 are the same price, and a float
		// comparison of DECIMAL(12,4) against a formatted value produces spurious differences.
		$price_changed = number_format( (float) $stored['gross_price_amount'], 2, '.', '' ) !== $price;
		$stock_changed = (int) $stored_stock !== $quantity;
		$tax_changed   = (string) ( $stored['tax_rate_info'] ?? '' ) !== $tax_rate;

		return $price_changed || $stock_changed || $tax_changed;
	}

	/**
	 * Update the stored price and stock.
	 *
	 * @param int                                            $offer_id Offer id.
	 * @param array{amount:string, shop:string, mode:string} $price    Resolved InPost price.
	 * @param int                                            $quantity Quantity.
	 * @param string                                         $tax_rate Tax rate label sent as taxRateInfo.
	 * @return bool Whether both snapshots were stored.
	 */
	private function write_snapshot( int $offer_id, array $price, int $quantity, string $tax_rate ): bool {
		$price_saved = $this->offers->save_satellite(
			$offer_id,
			'price',
			array(
				'gross_price_amount'   => $price['amount'],
				'shop_price'           => $price['shop'],
				'gross_price_currency' => get_woocommerce_currency(),
				'tax_rate_info'        => $tax_rate,
			)
		);

		$stock_saved = $this->offers->save_satellite(
			$offer_id,
			'stock',
			array(
				'quantity' => $quantity,
				'unit'     => 'UNIT',
			)
		);

		if ( ! $price_saved || ! $stock_saved ) {
			$this->logger->error( 'Offer product snapshot could not be stored.', array( 'offer_id' => $offer_id ) );

			return false;
		}

		return true;
	}
}
