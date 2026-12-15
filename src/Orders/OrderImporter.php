<?php
/**
 * WooCommerce order creation from marketplace orders (F14).
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Orders;

use Inpost\VonHalsky\Config\Settings;
use Inpost\VonHalsky\Db\Query;
use Inpost\VonHalsky\Log\Logger;
use Inpost\VonHalsky\Log\Sanitizer;

defined( 'ABSPATH' ) || exit;

/**
 * Turns a marketplace order into a WooCommerce order.
 *
 * Built with `wc_create_order()` and `WC_Order`, never through the cart or checkout. That is not a style
 * preference: the cart is session-scoped, applies the shop's own pricing, coupons, tax and shipping rules, and
 * fires the whole checkout hook chain. A marketplace order is already priced, already paid, and must land in
 * WooCommerce exactly as the marketplace states it — so it is constructed, not checked out.
 *
 * The PrestaShop port went the other way and had to write temporary `SpecificPrice` rows to force marketplace
 * prices past the shop's pricing, then delete them again in both the success and failure paths. That is the cost
 * of using the cart; setting item totals directly avoids it entirely.
 *
 * HPOS-first throughout: `wc_get_order()`, `$order->update_meta_data()`, `$order->save()`. Nothing here touches
 * `$wpdb->posts` or `postmeta`, so the same code works on either storage backend.
 *
 * Idempotency is OrderRepository::claim_for_conversion()'s job — a conditional UPDATE, not an if-statement — so
 * two concurrent workers cannot both create an order. This class assumes it already holds the claim.
 */
final class OrderImporter {

	/**
	 * Meta keys written on every imported order.
	 *
	 * `_inpost_vh_is_marketplace` is the flag EmailControl reads. It exists so "is this an InPost order?" is one
	 * meta read rather than a database join — Magento answers that question with a COUNT(*) against its event
	 * table on every email send, which is a query per email per order.
	 */
	public const META_MARKETPLACE   = '_inpost_vh_is_marketplace';
	public const META_ORDER_ID      = '_inpost_vh_order_id';
	public const META_STATUS        = '_inpost_vh_status';
	public const META_LOCKER        = '_inpost_vh_locker_code';
	public const META_DELIVERY_TYPE = '_inpost_vh_delivery_type';
	public const META_IMPORTED_AT   = '_inpost_vh_imported_at';
	public const META_TAX_ID        = '_inpost_vh_invoice_tax_id';
	public const META_INVOICE       = '_inpost_vh_invoice_legal_form';

	/**
	 * Whether WooCommerce must leave the shop stock alone for this order: 'yes' or 'no'.
	 *
	 * The "Reduce stock on order import" setting as it stood when the order was imported. The decision belongs to
	 * the import, not to whichever later moment WooCommerce looks at stock, so turning the setting on afterwards
	 * does not reduce stock for a sale that was deliberately left uncounted. Orders imported before this meta
	 * existed have none and still follow the live setting.
	 */
	public const META_STOCK_UNTRACKED = '_inpost_vh_stock_untracked';

	/**
	 * Maximum length of a composed order item name.
	 *
	 * WooCommerce keeps the item name on the order item itself, and a marketplace title can be far longer than
	 * anything a shop product carries. The cap exists so the appended offer identifier is never the part that
	 * gets cut — that would defeat the point of appending it — which is why it is applied to the seller's part
	 * of the name only. 255 is the length the offers side already clamps a product name to
	 * (OfferPayloadBuilder::MAX_NAME), so a title that made the round trip reads the same in both directions.
	 */
	private const NAME_MAX = 255;

	/**
	 * Constructor.
	 *
	 * @param Settings        $settings Settings.
	 * @param OrderRepository $orders   Order repository.
	 * @param Logger          $logger   Logger.
	 */
	public function __construct(
		private Settings $settings,
		private OrderRepository $orders,
		private Logger $logger
	) {}

	/**
	 * Register the hooks.
	 */
	public function register(): void {
		add_filter( 'woocommerce_payment_complete_reduce_order_stock', array( $this, 'filter_stock_reduction' ), 10, 2 );
		add_filter( 'woocommerce_can_reduce_order_stock', array( $this, 'filter_can_reduce_stock' ), 10, 2 );
		add_filter( 'woocommerce_prevent_adjust_line_item_product_stock', array( $this, 'filter_prevent_line_item_stock' ), 10, 2 );
	}

	/**
	 * Keep WooCommerce from reducing stock for a marketplace order when the merchant turned that off.
	 *
	 * WooCommerce reduces stock itself when an order reaches processing, completed or on-hold
	 * (`wc_maybe_reduce_stock_levels`), and an imported order is created in one of those statuses. Returning
	 * false here also leaves the order's "stock reduced" flag unset, so cancelling it restores nothing. Other
	 * orders are left to WooCommerce.
	 *
	 * @param bool|mixed $reduce   Whether WooCommerce is about to reduce stock.
	 * @param int|mixed  $order_id Order id.
	 */
	public function filter_stock_reduction( $reduce, $order_id ): bool {
		return (bool) $reduce && ! $this->stock_untracked( wc_get_order( (int) $order_id ) );
	}

	/**
	 * The same decision for anything calling `wc_reduce_stock_levels()` directly, past the status hooks.
	 *
	 * @param bool|mixed $can   Whether stock may be reduced.
	 * @param mixed      $order Order.
	 */
	public function filter_can_reduce_stock( $can, $order ): bool {
		return (bool) $can && ! $this->stock_untracked( $order );
	}

	/**
	 * Keep an order edit from adjusting stock that was never reduced.
	 *
	 * Saving the order screen (`wc_save_order_items()`), and the REST API, reconcile each line's quantity with
	 * the stock it already took (`wc_maybe_adjust_line_item_product_stock`). That check ignores the status
	 * filters above, so with nothing taken it took the full quantity on the first "Update".
	 *
	 * @param bool|mixed $prevent Whether to skip the adjustment.
	 * @param mixed      $item    Order item.
	 */
	public function filter_prevent_line_item_stock( $prevent, $item ): bool {
		return (bool) $prevent || ( $item instanceof \WC_Order_Item && $this->stock_untracked( $item->get_order() ) );
	}

	/**
	 * Whether WooCommerce must leave the shop stock alone for this order.
	 *
	 * Only marketplace orders: the decision stored at import, or for an order imported before it was stored,
	 * the live setting.
	 *
	 * @param mixed $order Order.
	 */
	private function stock_untracked( $order ): bool {
		if ( ! $order instanceof \WC_Order || 'yes' !== (string) $order->get_meta( self::META_MARKETPLACE ) ) {
			return false;
		}

		$untracked = (string) $order->get_meta( self::META_STOCK_UNTRACKED );

		if ( '' === $untracked ) {
			return ! $this->settings->get_bool( Settings::REDUCE_STOCK, true );
		}

		return 'yes' === $untracked;
	}

	/**
	 * Import one marketplace order.
	 *
	 * @param string $inpost_order_id InPost order id.
	 *
	 * @return array{ok:bool, wc_order_id:int, message:string}
	 */
	public function import( string $inpost_order_id ): array {
		$stored = $this->orders->find( $inpost_order_id );

		if ( null === $stored ) {
			return $this->result( false, 0, __( 'Nie znaleziono zamówienia InPost.', 'inpost-vonhalsky' ) );
		}

		if ( null !== $stored['wc_order_id'] ) {
			// Already imported. Not an error — the caller may be a retry.
			return $this->result(
				true,
				(int) $stored['wc_order_id'],
				__( 'Zamówienie zostało już zaimportowane.', 'inpost-vonhalsky' )
			);
		}

		$status = (string) $stored['status'];

		if ( OrderNormalizer::is_terminal_negative( $status ) ) {
			if ( ! $this->orders->mark_skipped( $inpost_order_id, __( 'Zamówienie anulowane lub odrzucone.', 'inpost-vonhalsky' ) ) ) {
				$this->logger->error( 'Terminal marketplace order could not be marked as skipped.', array( 'inpost_order_id' => $inpost_order_id ) );

				return $this->result( false, 0, __( 'Zamówienie jest anulowane lub odrzucone, ale nie udało się zapisać lokalnego statusu. Ponów synchronizację.', 'inpost-vonhalsky' ) );
			}

			return $this->result( false, 0, __( 'Zamówienie anulowane lub odrzucone — nie tworzymy go w sklepie.', 'inpost-vonhalsky' ) );
		}

		if ( ! OrderNormalizer::is_importable( $status ) ) {
			// CREATED means the buyer has not paid yet; InPost accepts the order itself once paid. Left pending
			// rather than skipped, so it converts as soon as InPost reports it ACCEPTED.
			return $this->result(
				false,
				0,
				sprintf(
					/* translators: %s: InPost order status */
					__( 'Zamówienie ma status %s — czekamy na jego opłacenie.', 'inpost-vonhalsky' ),
					$status
				)
			);
		}

		// The atomic gate. Exactly one caller gets past this.
		if ( ! $this->orders->claim_for_conversion( $inpost_order_id ) ) {
			return $this->result(
				false,
				0,
				__( 'Zamówienie jest właśnie importowane przez inny proces.', 'inpost-vonhalsky' )
			);
		}

		try {
			$wc_order_id = $this->build( $stored );
		} catch ( \Throwable $e ) {
			$this->orders->mark_failed( $inpost_order_id, $e->getMessage() );

			$this->logger->error(
				'Marketplace order import failed.',
				array(
					'inpost_order_id' => $inpost_order_id,
					'error'           => $e->getMessage(),
				)
			);

			return $this->result( false, 0, $e->getMessage() );
		}

		$this->orders->mark_converted( $inpost_order_id, $wc_order_id );

		$this->logger->info(
			'Marketplace order imported.',
			array(
				'inpost_order_id' => $inpost_order_id,
				'wc_order_id'     => $wc_order_id,
			)
		);

		/**
		 * Fires after a marketplace order becomes a WooCommerce order.
		 *
		 * @param int    $wc_order_id     WooCommerce order id.
		 * @param string $inpost_order_id InPost order id.
		 * @param array  $stored          The stored marketplace order row.
		 */
		do_action( 'inpost_vh_order_imported', $wc_order_id, $inpost_order_id, $stored );

		return $this->result( true, $wc_order_id, __( 'Zamówienie utworzone w WooCommerce.', 'inpost-vonhalsky' ) );
	}

	/**
	 * Import a batch.
	 *
	 * @param int $limit Batch size.
	 *
	 * @return array{imported:int, failed:int, skipped:int}
	 */
	public function import_pending( int $limit = 20 ): array {
		$imported = 0;
		$failed   = 0;
		$skipped  = 0;

		foreach ( $this->orders->pending_conversion( $limit ) as $order ) {
			$result = $this->import( (string) $order['inpost_order_id'] );

			if ( $result['ok'] ) {
				++$imported;
				continue;
			}

			// A not-yet-paid or terminal order is neither a success nor a failure worth alarming about. Decided
			// on the status, not on the message: the message is translated, and under en_US every waiting order
			// used to be counted as a failed import on each sync.
			if ( ! OrderNormalizer::is_importable( (string) ( $order['status'] ?? '' ) ) ) {
				++$skipped;
				continue;
			}

			++$failed;
		}

		return array(
			'imported' => $imported,
			'failed'   => $failed,
			'skipped'  => $skipped,
		);
	}

	/**
	 * Build the WooCommerce order.
	 *
	 * @param array<string, mixed> $stored Stored marketplace order row.
	 *
	 * @return int New WooCommerce order id.
	 *
	 * @throws \RuntimeException When the order cannot be created.
	 */
	private function build( array $stored ): int {
		$payload = OrderNormalizer::normalize( $stored['order_data'] );

		if ( array() === $payload ) {
			throw new \RuntimeException(
				__( 'Zapisany payload zamówienia jest nieczytelny.', 'inpost-vonhalsky' )
			);
		}

		$order = wc_create_order(
			array(
				'status'      => 'pending',
				'created_via' => 'inpost-vonhalsky',
				'customer_id' => $this->resolve_customer_id( $payload ),
			)
		);

		if ( is_wp_error( $order ) ) {
			throw new \RuntimeException( $order->get_error_message() );
		}

		if ( ! $order instanceof \WC_Order ) {
			throw new \RuntimeException( __( 'WooCommerce nie utworzył zamówienia.', 'inpost-vonhalsky' ) );
		}

		// wc_create_order() stamps the request's IP and user agent, which for an import is the cron runner's,
		// and dates the order now. The buyer never reached this shop, and the order was placed on the
		// marketplace earlier — Analytics and the order list should show that moment, not the sync's.
		$order->set_customer_ip_address( '' );
		$order->set_customer_user_agent( '' );
		$placed = self::timestamp( (string) ( $payload['created_at'] ?? '' ) );

		if ( null !== $placed ) {
			$order->set_date_created( $placed );
		}

		// The buyer's remark is WooCommerce's "customer provided note": it shows on the order screen, in the
		// packing workflow and in the admin e-mail, where a courier instruction is needed. Stage order E9HAWV2
		// carried one and the shop never showed it.
		$comment = trim( (string) ( $payload['comment'] ?? '' ) );

		if ( '' !== $comment ) {
			$order->set_customer_note( $comment );
		}

		$currency = (string) ( $payload['total_currency'] ?? '' );

		if ( '' !== $currency ) {
			// Set before any item, because WooCommerce formats totals against the order's currency.
			$order->set_currency( $currency );
		}

		$this->add_addresses( $order, $payload );
		$lines = $this->add_items( $order, $payload );
		$this->add_shipping( $order, $payload );
		$this->apply_totals( $order, $payload );
		$this->add_meta( $order, $payload, $stored );
		$this->add_notes( $order, $payload );

		$order->save();

		$wc_order_id = (int) $order->get_id();

		if ( $wc_order_id <= 0 ) {
			throw new \RuntimeException( __( 'Zamówienie WooCommerce nie zostało zapisane.', 'inpost-vonhalsky' ) );
		}

		// Item ids are already resolved by add_items(); the write is kept until after the order save so a line
		// row never outlives an order that failed to persist.
		if ( false === $this->orders->save_lines( (string) $payload['inpost_order_id'], $lines ) ) {
			$this->logger->error(
				'Order was created, but offer links for its line items could not be stored.',
				array(
					'inpost_order_id' => $payload['inpost_order_id'],
					'wc_order_id'     => $wc_order_id,
				)
			);
		}

		// Stock is reduced by WooCommerce on the status transition, subject to filter_stock_reduction().
		$this->finalise_status( $order, $payload );

		return $wc_order_id;
	}

	/**
	 * Which WooCommerce customer, if any, the order belongs to.
	 *
	 * Default is to link an existing account by email and otherwise leave it a guest order. Creating accounts for
	 * marketplace buyers is the wrong default: they never registered with this shop, would receive account
	 * notifications they did not ask for, and the shop ends up with a user list it cannot lawfully treat as
	 * customers who opted in.
	 *
	 * @param array<string, mixed> $payload Normalised order.
	 */
	private function resolve_customer_id( array $payload ): int {
		$mode  = (string) $this->settings->get( Settings::CUSTOMER_MODE, 'link_existing' );
		$email = trim( (string) ( $payload['buyer_email'] ?? '' ) );

		if ( 'guest' === $mode || '' === $email || ! is_email( $email ) ) {
			return 0;
		}

		$user = get_user_by( 'email', $email );

		if ( $user instanceof \WP_User ) {
			return (int) $user->ID;
		}

		if ( 'create' !== $mode ) {
			return 0;
		}

		$user_id = wc_create_new_customer( $email, '', wp_generate_password( 24, true, true ) );

		if ( is_wp_error( $user_id ) ) {
			$this->logger->info(
				'Could not create a customer for a marketplace order; continuing as a guest.',
				array( 'error' => $user_id->get_error_message() )
			);

			return 0;
		}

		return (int) $user_id;
	}

	/**
	 * Billing and shipping addresses.
	 *
	 * @param \WC_Order            $order   Order.
	 * @param array<string, mixed> $payload Normalised order.
	 */
	private function add_addresses( \WC_Order $order, array $payload ): void {
		$shipping = is_array( $payload['shipping'] ?? null ) ? $payload['shipping'] : array();
		$billing  = is_array( $payload['billing'] ?? null ) ? $payload['billing'] : array();

		// Marketplace orders frequently carry only one address; the delivery address is the safer default for
		// both, because getting the parcel to the buyer matters more than the invoice column. A parcel locker is
		// never an invoice address, though.
		if ( array() === $billing ) {
			$billing = array_diff_key( $shipping, array( 'locker' => true ) );
		}

		if ( array() === $shipping ) {
			$shipping = $billing;
		}

		$email = trim( (string) ( $payload['buyer_email'] ?? '' ) );
		$phone = trim( (string) ( $payload['buyer_phone'] ?? '' ) );

		$order->set_address( $this->address_fields( $billing, $payload, $email, $phone ), 'billing' );
		$order->set_address( $this->address_fields( $shipping, $payload, '', '' ), 'shipping' );
	}

	/**
	 * Map a normalised address onto WooCommerce's field names.
	 *
	 * @param array<string, string> $address Normalised address.
	 * @param array<string, mixed>  $payload Order, for the buyer name fallback.
	 * @param string                $email   Email to set, or ''.
	 * @param string                $phone   Phone to set, or ''.
	 *
	 * @return array<string, string>
	 */
	private function address_fields( array $address, array $payload, string $email, string $phone ): array {
		$first = (string) ( $address['first_name'] ?? '' );
		$last  = (string) ( $address['last_name'] ?? '' );

		if ( '' === $first && '' === $last ) {
			// Split the display name rather than leaving both blank: WooCommerce shows "first last" in a dozen
			// places and an empty name reads as a broken order.
			$name  = (string) ( $address['name'] ?? $payload['buyer_name'] ?? '' );
			$parts = preg_split( '/\s+/', trim( $name ), 2 );

			$first = (string) ( $parts[0] ?? '' );
			$last  = (string) ( $parts[1] ?? '' );
		}

		// Street and building number are separate fields at InPost and one line in WooCommerce.
		$street    = trim( (string) ( $address['street'] ?? '' ) );
		$building  = trim( (string) ( $address['building'] ?? '' ) );
		$apartment = trim( (string) ( $address['apartment'] ?? '' ) );

		$line1 = trim( $street . ' ' . $building );

		if ( '' !== $apartment ) {
			$line1 = trim( $line1 . '/' . $apartment );
		}

		$line2  = '';
		$locker = trim( (string) ( $address['locker'] ?? '' ) );

		if ( '' !== $locker ) {
			// The locker code is what the parcel is addressed to; its street, when known, goes underneath.
			$line2 = $line1;
			/* translators: %s: parcel locker code, e.g. KRA010 */
			$line1 = sprintf( __( 'Paczkomat InPost %s', 'inpost-vonhalsky' ), $locker );
		}

		$fields = array(
			'first_name' => $first,
			'last_name'  => $last,
			'company'    => (string) ( $address['company'] ?? '' ),
			'address_1'  => $line1,
			'address_2'  => $line2,
			'city'       => (string) ( $address['city'] ?? '' ),
			'postcode'   => (string) ( $address['postal_code'] ?? '' ),
			'country'    => strtoupper( (string) ( $address['country'] ?? '' ) ),
		);

		if ( '' !== $email ) {
			$fields['email'] = $email;
		}

		if ( '' !== $phone ) {
			$fields['phone'] = $phone;
		} elseif ( '' !== (string) ( $address['phone'] ?? '' ) ) {
			$fields['phone'] = (string) $address['phone'];
		}

		return array_filter( $fields, static fn( string $v ): bool => '' !== $v );
	}

	/**
	 * Add the order lines.
	 *
	 * Prices come from the marketplace and are set on the item directly. `add_product()`'s `subtotal`/`total`
	 * arguments are what make the marketplace price win over the shop's — no temporary price rules, no filters to
	 * unhook afterwards. The same argument list also carries the composed name, so the InPost offer id ends up in
	 * the item name for a matched product exactly as it does for a free-text line.
	 *
	 * Both branches yield a persisted order item id, which is what the returned rows are keyed on. A line whose id
	 * could not be resolved is logged and left out: `order_lines` is UNIQUE on `order_item_id`, so a placeholder
	 * would collapse every such line into a single row.
	 *
	 * @param \WC_Order            $order   Order.
	 * @param array<string, mixed> $payload Normalised order.
	 *
	 * @return array<int, array<string, mixed>> Rows for the order-lines table.
	 */
	private function add_items( \WC_Order $order, array $payload ): array {
		$items = is_array( $payload['items'] ?? null ) ? $payload['items'] : array();
		$lines = array();

		if ( array() === $items ) {
			// An order with no readable lines still gets created, because refusing would lose the record of a
			// paid order entirely. The note added later tells the merchant to reconcile it by hand.
			$this->logger->warning(
				'Marketplace order has no readable line items.',
				array( 'inpost_order_id' => $payload['inpost_order_id'] )
			);

			return $lines;
		}

		foreach ( $items as $item ) {
			$quantity   = max( 1, (int) ( $item['quantity'] ?? 1 ) );
			$unit_price = (string) ( $item['unit_price'] ?? '0' );
			$line_total = self::money( $unit_price, $quantity );
			$offer_id   = trim( (string) ( $item['offer_id'] ?? '' ) );

			$product = $this->resolve_product( $item );

			if ( $product instanceof \WC_Product ) {
				$item_id = (int) $order->add_product(
					$product,
					$quantity,
					array(
						// Overrides add_product()'s default of the bare product title: the shop may have
						// renamed the product since the offer was listed, and the merchant reconciling this
						// order against the marketplace needs the offer id on the line.
						'name'     => self::compose_item_name( (string) $product->get_name(), $offer_id ),
						'subtotal' => $line_total,
						'total'    => $line_total,
						// No tax is calculated here; see apply_totals() for why.
						'taxes'    => array(),
					)
				);
			} else {
				// The product no longer exists, or never did. A free-text line preserves what was sold rather
				// than substituting a placeholder product the merchant would have to decode.
				$line = new \WC_Order_Item_Product();
				$line->set_name( self::compose_item_name( $this->item_name( $item ), $offer_id ) );
				$line->set_quantity( $quantity );
				$line->set_subtotal( $line_total );
				$line->set_total( $line_total );

				/*
				 * Persisted before it is attached, which is what WC_Abstract_Order::add_product() does
				 * internally and the reason that branch can return an id at all: an order item only has an id
				 * once its row exists. The order itself is already saved here — wc_create_order() wrote it —
				 * so the parent id is available.
				 *
				 * The previous code left the id at 0 and relied on a comment promising resolution "after
				 * save()". $order->save() does persist the item, but nothing read the id back off the object,
				 * so the row was discarded for having no id and its inpost_offer_id was lost — the link needed
				 * to answer "which offer was this line?" for exactly the lines whose product could not be
				 * resolved.
				 */
				$line->set_order_id( (int) $order->get_id() );
				$line->save();

				$order->add_item( $line );

				$item_id = (int) $line->get_id();

				$this->logger->info(
					'Marketplace order line has no matching product; added as a free-text line.',
					array(
						'inpost_order_id' => $payload['inpost_order_id'],
						'sku'             => (string) ( $item['sku'] ?? '' ),
						'ean'             => Sanitizer::mask_pii( (string) ( $item['ean'] ?? '' ) ),
					)
				);
			}

			if ( $item_id <= 0 ) {
				// Both branches write the item row, so this means WooCommerce refused to. The line is still on
				// the order; only the offer link is unrecoverable, and that is worth a warning rather than a
				// silently skipped row.
				$this->logger->warning(
					'Order item id is unknown; the line cannot be linked back to its InPost offer.',
					array(
						'inpost_order_id' => $payload['inpost_order_id'],
						'inpost_offer_id' => $offer_id,
					)
				);

				continue;
			}

			$lines[] = array(
				'order_item_id'   => $item_id,
				'inpost_offer_id' => $offer_id,
				'quantity'        => $quantity,
				'price'           => $unit_price,
			);
		}

		return $lines;
	}

	/**
	 * Multiply a marketplace amount by a quantity and return it as a fixed-point string.
	 *
	 * Money stays a string from the API response all the way onto the order item. Two reasons, and PHPStan
	 * pointed at the second one:
	 *
	 *   - WooCommerce's setters declare `string` and run the value through wc_format_decimal(). Handing them a
	 *     float means PHP formats it first, and a float's string form is locale- and precision-dependent —
	 *     19.90 can arrive as "19.9", and a large value as "1.0E+25".
	 *   - OrderNormalizer deliberately keeps amounts as strings for exactly this reason. Casting to float here
	 *     threw that away two steps later, which is the kind of inconsistency that only shows up as a penny
	 *     mismatch against the marketplace.
	 *
	 * bcmath is used when available because it is exact; the float path is a fallback that still formats to a
	 * fixed 2 decimals rather than letting PHP choose.
	 *
	 * @param string $amount   Unit amount as sent by InPost.
	 * @param int    $quantity Quantity.
	 */
	private static function money( string $amount, int $quantity = 1 ): string {
		$amount   = trim( $amount );
		$quantity = max( 1, $quantity );

		if ( '' === $amount || ! is_numeric( $amount ) ) {
			return '0.00';
		}

		if ( function_exists( 'bcmul' ) ) {
			return bcmul( $amount, (string) $quantity, 2 );
		}

		return number_format( (float) $amount * $quantity, 2, '.', '' );
	}

	/**
	 * Find the shop product behind a marketplace line.
	 *
	 * Offer id first: it is the only identifier guaranteed to point at what we listed. SKU and EAN are fallbacks
	 * for lines whose offer we no longer have.
	 *
	 * @param array<string, mixed> $item Normalised line.
	 */
	private function resolve_product( array $item ): ?\WC_Product {
		$offer_id = trim( (string) ( $item['offer_id'] ?? '' ) );

		if ( '' !== $offer_id ) {
			/**
			 * Resolve a product id from an InPost offer id.
			 *
			 * Filtered rather than queried directly so the offers subsystem owns the lookup and this class does
			 * not depend on it.
			 *
			 * @param int    $product_id Resolved product id, 0 when unknown.
			 * @param string $offer_id   InPost offer id.
			 */
			$product_id = (int) apply_filters( 'inpost_vh_product_id_for_offer', 0, $offer_id );

			if ( $product_id > 0 ) {
				$product = wc_get_product( $product_id );

				if ( $product instanceof \WC_Product ) {
					return $product;
				}
			}
		}

		$sku = trim( (string) ( $item['sku'] ?? '' ) );

		if ( '' !== $sku ) {
			$product_id = (int) wc_get_product_id_by_sku( $sku );

			if ( $product_id > 0 ) {
				$product = wc_get_product( $product_id );

				if ( $product instanceof \WC_Product ) {
					return $product;
				}
			}
		}

		return null;
	}

	/**
	 * A readable base name for a line with no product.
	 *
	 * The offer id is not added here: compose_item_name() does that for both branches of add_items(), so a
	 * matched product and a free-text line are labelled the same way.
	 *
	 * @param array<string, mixed> $item Normalised line.
	 */
	private function item_name( array $item ): string {
		$name = trim( (string) ( $item['name'] ?? '' ) );

		if ( '' !== $name ) {
			return $name;
		}

		$sku = trim( (string) ( $item['sku'] ?? '' ) );

		return '' !== $sku
			/* translators: %s: product SKU */
			? sprintf( __( 'Pozycja z InPost (SKU %s)', 'inpost-vonhalsky' ), $sku )
			: __( 'Pozycja z InPost', 'inpost-vonhalsky' );
	}

	/**
	 * Compose the name a WooCommerce order item is stored under.
	 *
	 * The InPost offer id belongs in the item name because an imported order is reconciled against the
	 * marketplace, and the offer id is the only identifier both sides agree on. A product title is not: the shop
	 * can rename a product, and a free-text line carries whatever the marketplace happened to send.
	 *
	 * Rules, in order:
	 *
	 *   - No offer id — a line the marketplace sent without one, or a legacy payload: the name is left alone
	 *     rather than gaining an empty "(oferta InPost: )" on every row.
	 *   - The id is already in the name as a standalone token: left alone, so a seller who puts offer ids in
	 *     their own titles does not get them twice. See mentions_offer_id() for why a token, not a substring.
	 *   - Otherwise the id is appended as one parenthesised, translatable suffix — one shape, so a merchant (or
	 *     a spreadsheet) can find it by eye in the order screen and in emails.
	 *
	 * Static and free of WordPress and database state on purpose: this is the part with the branching, so it is
	 * the part covered by assertions in tests/pure-tests.php.
	 *
	 * @param string $name     Item name as it would read without the identifier.
	 * @param string $offer_id InPost offer id, '' when the line carries none.
	 */
	public static function compose_item_name( string $name, string $offer_id ): string {
		$name     = trim( $name );
		$offer_id = trim( $offer_id );

		if ( '' === $offer_id || self::mentions_offer_id( $name, $offer_id ) ) {
			return mb_substr( $name, 0, self::NAME_MAX );
		}

		/* translators: %s: InPost offer id */
		$suffix = sprintf( __( '(oferta InPost: %s)', 'inpost-vonhalsky' ), $offer_id );

		// The suffix is the part that must survive the cap, so what is left over is the room for the name. One
		// character is reserved for the separating space.
		$room = self::NAME_MAX - mb_strlen( $suffix ) - 1;

		if ( '' === $name || $room < 1 ) {
			return mb_substr( $suffix, 0, self::NAME_MAX );
		}

		return rtrim( mb_substr( $name, 0, $room ) ) . ' ' . $suffix;
	}

	/**
	 * Does this name already carry the offer id as a standalone token?
	 *
	 * A plain substring test would be wrong in a way that is hard to notice: `str_contains( 'Kubek 120 ml', '12' )`
	 * is true, so a short numeric offer id would suppress the suffix on unrelated lines. Letters and digits on
	 * either side therefore disqualify a match, while punctuation, whitespace and the string edges do not.
	 *
	 * @param string $name     Candidate name.
	 * @param string $offer_id InPost offer id; trimmed and non-empty.
	 */
	private static function mentions_offer_id( string $name, string $offer_id ): bool {
		if ( '' === $name ) {
			return false;
		}

		$pattern = '/(?<![\p{L}\p{N}])' . preg_quote( $offer_id, '/' ) . '(?![\p{L}\p{N}])/iu';

		// preg_match() returns false on a name that is not valid UTF-8; appending the id is the safe answer.
		return 1 === preg_match( $pattern, $name );
	}

	/**
	 * Add a shipping line.
	 *
	 * Shipping-method mapping is deferred at the user's request, so the line records what InPost said rather than
	 * resolving a WooCommerce shipping method. The locker code is preserved in meta either way, so a later
	 * migration can map it without re-fetching anything.
	 *
	 * @param \WC_Order            $order   Order.
	 * @param array<string, mixed> $payload Normalised order.
	 */
	private function add_shipping( \WC_Order $order, array $payload ): void {
		$delivery = is_array( $payload['delivery'] ?? null ) ? $payload['delivery'] : array();

		if ( array() === $delivery ) {
			return;
		}

		$type  = (string) ( $delivery['type'] ?? '' );
		$point = (string) ( $delivery['point'] ?? '' );

		$label = match ( $type ) {
			'APM'     => __( 'InPost Paczkomat', 'inpost-vonhalsky' ),
			'COURIER' => __( 'InPost Kurier', 'inpost-vonhalsky' ),
			default   => __( 'InPost — dostawa', 'inpost-vonhalsky' ),
		};

		if ( '' !== $point ) {
			$label .= ' (' . $point . ')';
		}

		$shipping = new \WC_Order_Item_Shipping();
		$shipping->set_method_title( $label );
		// No method_id is set: inventing one would make the order look as though it used a shop shipping method
		// that does not exist, and WooCommerce reporting would attribute revenue to it.
		$amount = self::money( (string) ( $delivery['amount'] ?? '0' ) );
		$shipping->set_total( $amount );

		$order->add_item( $shipping );

		// The order-level figure is what WooCommerce shows in the totals box, e-mails and Analytics; with the
		// line alone the order read "Shipping: 0.00" next to a 9.99 delivery line.
		$order->set_shipping_total( $amount );
		$order->set_shipping_tax( '0' );
	}

	/**
	 * Set the order totals.
	 *
	 * The marketplace total is authoritative. `calculate_totals()` is deliberately not called: it would recompute
	 * from the shop's tax rules and shipping, and any disagreement would silently replace the amount the buyer
	 * actually paid.
	 *
	 * @param \WC_Order            $order   Order.
	 * @param array<string, mixed> $payload Normalised order.
	 */
	private function apply_totals( \WC_Order $order, array $payload ): void {
		$tax_mode = (string) $this->settings->get( Settings::TAX_MODE, 'none' );

		if ( 'shop_rates' === $tax_mode ) {
			// Opt-in only, and only sensible when the shop's tax classes match what the marketplace charged.
			$order->calculate_taxes();
			$order->calculate_totals( false );
		}

		$total = (string) ( $payload['total_amount'] ?? '0' );

		if ( '' !== $total && (float) $total > 0 ) {
			$order->set_total( self::money( $total ) );
		} elseif ( 'shop_rates' !== $tax_mode ) {
			// No usable marketplace total and no recalculation: sum the lines so the order is not shown as 0.00.
			$order->calculate_totals( false );
		}
	}

	/**
	 * Write the meta the rest of the plugin depends on.
	 *
	 * @param \WC_Order            $order   Order.
	 * @param array<string, mixed> $payload Normalised order.
	 * @param array<string, mixed> $stored  Stored row.
	 */
	private function add_meta( \WC_Order $order, array $payload, array $stored ): void {
		$delivery = is_array( $payload['delivery'] ?? null ) ? $payload['delivery'] : array();

		// The flag EmailControl reads. Written before the first save, so it is present for any hook that fires
		// during creation — an email suppressed by a flag written afterwards would already have gone out.
		$order->update_meta_data( self::META_MARKETPLACE, 'yes' );
		$order->update_meta_data( self::META_ORDER_ID, (string) $payload['inpost_order_id'] );
		$order->update_meta_data( self::META_STATUS, (string) ( $payload['status'] ?? '' ) );
		$order->update_meta_data( self::META_IMPORTED_AT, gmdate( 'c' ) );
		$order->update_meta_data( self::META_STOCK_UNTRACKED, $this->settings->get_bool( Settings::REDUCE_STOCK, true ) ? 'no' : 'yes' );

		if ( '' !== (string) ( $delivery['point'] ?? '' ) ) {
			$order->update_meta_data( self::META_LOCKER, (string) $delivery['point'] );
		}

		if ( '' !== (string) ( $delivery['type'] ?? '' ) ) {
			$order->update_meta_data( self::META_DELIVERY_TYPE, (string) $delivery['type'] );
		}

		$tax_id = (string) ( $payload['billing']['tax_id'] ?? '' );

		if ( '' !== $tax_id ) {
			// WooCommerce core has no VAT-number field; the merchant needs it to issue the invoice.
			$order->update_meta_data( self::META_TAX_ID, $tax_id );
		}

		// Stored even when the buyer asked for no invoice, so such an order is not mistaken for an older one.
		$order->update_meta_data(
			self::META_INVOICE,
			OrderInvoiceDetails::legal_form( is_array( $payload['invoice'] ?? null ) ? $payload['invoice'] : array() )
		);

		/**
		 * Filter the meta written on an imported order.
		 *
		 * The extension point for interoperating with an InPost shipping plugin: such plugins read the locker
		 * code from their own meta key, and this is where to add it.
		 *
		 * @param array<string, string> $meta   Additional meta.
		 * @param array<string, mixed>  $payload Normalised order.
		 * @param array<string, mixed>  $stored  Stored row.
		 */
		$extra = (array) apply_filters( 'inpost_vh_order_meta', array(), $payload, $stored );

		foreach ( $extra as $key => $value ) {
			if ( is_string( $key ) && '' !== $key && is_scalar( $value ) ) {
				$order->update_meta_data( $key, (string) $value );
			}
		}
	}

	/**
	 * Add the notes a merchant needs.
	 *
	 * @param \WC_Order            $order   Order.
	 * @param array<string, mixed> $payload Normalised order.
	 */
	private function add_notes( \WC_Order $order, array $payload ): void {
		$delivery = is_array( $payload['delivery'] ?? null ) ? $payload['delivery'] : array();

		$note = sprintf(
			/* translators: 1: InPost order id, 2: InPost status */
			__( 'Zaimportowano z InPost. Identyfikator: %1$s, status: %2$s. Zamówienie zostało opłacone w marketplace.', 'inpost-vonhalsky' ),
			(string) $payload['inpost_order_id'],
			(string) ( $payload['status'] ?? '' )
		);

		if ( '' !== (string) ( $delivery['point'] ?? '' ) ) {
			$note .= ' ' . sprintf(
				/* translators: %s: locker code */
				__( 'Paczkomat: %s.', 'inpost-vonhalsky' ),
				(string) $delivery['point']
			);
		}

		if ( '' !== (string) ( $delivery['courier_note'] ?? '' ) ) {
			$note .= ' ' . sprintf(
				/* translators: %s: buyer's note for the courier */
				__( 'Uwaga dla kuriera: %s', 'inpost-vonhalsky' ),
				(string) $delivery['courier_note']
			);
		}

		$company = (string) ( $payload['billing']['company'] ?? '' );
		$tax_id  = (string) ( $payload['billing']['tax_id'] ?? '' );
		$invoice = is_array( $payload['invoice'] ?? null ) ? $payload['invoice'] : array();

		if ( '' !== $tax_id ) {
			$note .= ' ' . sprintf(
				/* translators: 1: company name, 2: tax identification number (NIP) */
				__( 'Kupujący prosi o fakturę: %1$s, NIP %2$s.', 'inpost-vonhalsky' ),
				'' !== $company ? $company : '—',
				$tax_id
			);
		} elseif ( ! empty( $invoice['requested'] ) ) {
			$note .= ' ' . __( 'Kupujący prosi o fakturę bez NIP.', 'inpost-vonhalsky' );
		}

		// A private note, not a customer note: the buyer already has their marketplace confirmation.
		$order->add_order_note( $note, 0, false );

		if ( array() === ( $payload['items'] ?? array() ) ) {
			$order->add_order_note(
				__( 'Uwaga: InPost nie przekazał czytelnych pozycji zamówienia. Uzupełnij je ręcznie na podstawie zamówienia w panelu InPost.', 'inpost-vonhalsky' ),
				0,
				false
			);
		}
	}

	/**
	 * Set the final status, and mark the order paid.
	 *
	 * Marketplace orders arrive paid, so the order is set paid without a gateway. `set_date_paid()` before the
	 * status transition matters: WooCommerce's "paid" reporting reads that date, and a transition to a paid status
	 * without it leaves the order out of every revenue report.
	 *
	 * @param \WC_Order            $order   Order.
	 * @param array<string, mixed> $payload Normalised order.
	 */
	private function finalise_status( \WC_Order $order, array $payload ): void {
		$order->set_payment_method( MarketplaceGateway::ID );
		$order->set_payment_method_title( MarketplaceGateway::title() );
		$order->set_date_paid(
			self::timestamp( (string) ( $payload['paid_at'] ?? '' ) )
				?? self::timestamp( (string) ( $payload['created_at'] ?? '' ) )
				?? time()
		);
		$order->set_transaction_id( (string) $payload['inpost_order_id'] );

		$status = OrderNormalizer::to_wc_status( (string) ( $payload['status'] ?? '' ) );

		// The transition happens last, in one step, so exactly one set of status hooks fires — and it fires with
		// the marketplace flag and every field already in place.
		$order->set_status( $status, '', false );
		$order->save();
	}

	/**
	 * Unix time of an API date (ISO 8601 with offset), or null when it is missing or unreadable.
	 *
	 * @param string $value API date.
	 */
	private static function timestamp( string $value ): ?int {
		$utc = Query::to_utc( $value );

		return null === $utc ? null : (int) strtotime( $utc . ' UTC' );
	}

	/**
	 * Build a result.
	 *
	 * @param bool   $ok          Success.
	 * @param int    $wc_order_id WooCommerce order id.
	 * @param string $message     Message.
	 *
	 * @return array{ok:bool, wc_order_id:int, message:string}
	 */
	private function result( bool $ok, int $wc_order_id, string $message ): array {
		return array(
			'ok'          => $ok,
			'wc_order_id' => $wc_order_id,
			'message'     => $message,
		);
	}
}
