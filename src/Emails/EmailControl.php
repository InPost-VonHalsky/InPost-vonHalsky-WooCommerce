<?php
/**
 * Transactional email control (F15).
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Emails;

use Inpost\VonHalsky\Config\Settings;
use Inpost\VonHalsky\Log\Logger;
use Inpost\VonHalsky\Orders\OrderImporter;

defined( 'ABSPATH' ) || exit;

/**
 * Suppresses selected WooCommerce emails for marketplace orders.
 *
 * The buyer already has a confirmation from InPost. A second one from the shop is at best confusing and at worst
 * contradicts the marketplace's own terms, so the merchant chooses which of WooCommerce's emails to hold back.
 *
 * Three things this gets right that the source modules do not:
 *
 *   1. **It is per order, not global.** `woocommerce_email_enabled_{$id}` receives the order object, so suppression
 *      is decided per email per order. Ordinary shop orders are untouched — which is the requirement, and which a
 *      global `add_filter( ..., '__return_false' )` would break.
 *
 *   2. **Detection is one meta read.** OrderImporter writes a flag at creation. Magento answers the same question
 *      with `SELECT COUNT(*) FROM inpost_order_event WHERE magento_order_id = ?` on every send — a query per email
 *      per order, on a hook that can fire many times in one request.
 *
 *   3. **It actually runs.** The PrestaShop port's email hook is `return true;` — wired, never written — so new
 *      orders still email the customer. The one place suppression has to work is order creation, and that is the
 *      one place it does not.
 *
 * Admin emails are deliberately left enabled by default: a shop owner needs to know a sale happened, even when the
 * buyer's confirmation is the marketplace's job.
 */
final class EmailControl {

	/**
	 * WooCommerce emails that go to the admin rather than the customer.
	 *
	 * Offered in the settings, but not suppressed unless explicitly chosen.
	 */
	public const ADMIN_EMAIL_IDS = array( 'new_order', 'cancelled_order', 'failed_order' );

	/**
	 * Emails that must never be suppressed.
	 *
	 * A password reset or a new-account email is account access, not order communication. Blocking either locks a
	 * customer out of the shop, which no marketplace setting should be able to do.
	 */
	public const NEVER_SUPPRESS = array( 'customer_reset_password', 'customer_new_account' );

	/**
	 * Cache of per-order verdicts for this request.
	 *
	 * The filter fires repeatedly for the same order, and this keeps it to one meta read.
	 *
	 * @var array<int, bool>
	 */
	private array $verdicts = array();

	/**
	 * Constructor.
	 *
	 * @param Settings $settings Settings.
	 * @param Logger   $logger   Logger.
	 */
	public function __construct(
		private Settings $settings,
		private Logger $logger
	) {}

	/**
	 * Register the filters.
	 */
	public function register(): void {
		// Registered late so a filter added by a theme or another plugin is not silently overridden, and so the
		// mailer exists by the time the email ids are enumerated.
		add_action( 'woocommerce_init', array( $this, 'attach' ), 20 );

		// A marketplace order's status changes mirror InPost rather than shop activity, so the transition emails
		// belong to the same decision.
		add_filter( 'woocommerce_email_recipient_new_order', array( $this, 'filter_recipient' ), 10, 2 );
	}

	/**
	 * Attach one filter per suppressible email.
	 *
	 * Enumerated from WC_Emails rather than hard-coded, so a third-party email extending WC_Email is covered too.
	 */
	public function attach(): void {
		if ( ! $this->settings->get_bool( Settings::DISABLE_EMAILS ) ) {
			return;
		}

		foreach ( $this->suppressible_ids() as $email_id ) {
			add_filter(
				'woocommerce_email_enabled_' . $email_id,
				function ( $enabled, $order = null ) use ( $email_id ) {
					return $this->should_send( (bool) $enabled, $order, $email_id );
				},
				10,
				2
			);
		}
	}

	/**
	 * Decide whether one email may go out.
	 *
	 * @param bool   $enabled  WooCommerce's own verdict.
	 * @param mixed  $order    The order, when the email has one.
	 * @param string $email_id Email id.
	 */
	public function should_send( bool $enabled, mixed $order, string $email_id ): bool {
		// Never re-enable something WooCommerce or another plugin already disabled.
		if ( ! $enabled ) {
			return false;
		}

		if ( in_array( $email_id, self::NEVER_SUPPRESS, true ) ) {
			return true;
		}

		if ( ! in_array( $email_id, $this->settings->disabled_email_ids(), true ) ) {
			return true;
		}

		if ( ! $this->is_marketplace_order( $order ) ) {
			// An ordinary shop order. Untouched, which is the whole point of doing this per order.
			return true;
		}

		if ( $this->settings->get_bool( Settings::LOG_SUPPRESSED ) ) {
			$this->logger->info(
				'Suppressed a WooCommerce email for a marketplace order.',
				array(
					'email_id' => $email_id,
					'order_id' => $order instanceof \WC_Order ? $order->get_id() : null,
				)
			);
		}

		return false;
	}

	/**
	 * Blank the admin recipient when the new-order email is suppressed.
	 *
	 * WooCommerce checks `is_enabled()` before sending, so this is belt-and-braces for code paths that trigger the
	 * email object directly and skip that check.
	 *
	 * @param string $recipient Recipient list.
	 * @param mixed  $order     Order.
	 */
	public function filter_recipient( $recipient, $order = null ): string {
		$recipient = (string) $recipient;

		if ( ! $this->settings->get_bool( Settings::DISABLE_EMAILS ) ) {
			return $recipient;
		}

		if ( ! in_array( 'new_order', $this->settings->disabled_email_ids(), true ) ) {
			return $recipient;
		}

		return $this->is_marketplace_order( $order ) ? '' : $recipient;
	}

	/**
	 * Whether an order came from the marketplace.
	 *
	 * One meta read, cached per request.
	 *
	 * @param mixed $order Order, id, or anything else.
	 */
	public function is_marketplace_order( mixed $order ): bool {
		$wc_order = $this->resolve_order( $order );

		if ( ! $wc_order instanceof \WC_Order ) {
			// No order means an email that is not order-specific; those are left alone.
			return false;
		}

		$order_id = (int) $wc_order->get_id();

		if ( isset( $this->verdicts[ $order_id ] ) ) {
			return $this->verdicts[ $order_id ];
		}

		$verdict = 'yes' === (string) $wc_order->get_meta( OrderImporter::META_MARKETPLACE );

		// A fallback for orders imported before the flag existed, or restored from a backup that lost meta. Kept
		// second because it is a second read, and the flag answers the question for everything imported since.
		if ( ! $verdict ) {
			$verdict = '' !== (string) $wc_order->get_meta( OrderImporter::META_ORDER_ID );
		}

		$this->verdicts[ $order_id ] = $verdict;

		return $verdict;
	}

	/**
	 * The email ids a merchant may choose to suppress.
	 *
	 * @return string[]
	 */
	public function suppressible_ids(): array {
		$ids = array();

		if ( ! function_exists( 'WC' ) || ! is_callable( array( WC(), 'mailer' ) ) ) {
			return $ids;
		}

		$mailer = WC()->mailer();

		if ( ! is_object( $mailer ) || ! method_exists( $mailer, 'get_emails' ) ) {
			return $ids;
		}

		foreach ( (array) $mailer->get_emails() as $email ) {
			if ( ! $email instanceof \WC_Email || '' === (string) $email->id ) {
				continue;
			}

			$id = (string) $email->id;

			if ( in_array( $id, self::NEVER_SUPPRESS, true ) ) {
				continue;
			}

			$ids[] = $id;
		}

		return $ids;
	}

	/**
	 * Coerce whatever the filter passed into an order.
	 *
	 * WooCommerce passes a WC_Order for most emails, but some pass an id and a few pass nothing at all.
	 *
	 * @param mixed $order Candidate.
	 */
	private function resolve_order( mixed $order ): ?\WC_Order {
		if ( $order instanceof \WC_Order ) {
			return $order;
		}

		if ( is_numeric( $order ) && (int) $order > 0 ) {
			$resolved = wc_get_order( (int) $order );

			return $resolved instanceof \WC_Order ? $resolved : null;
		}

		// A refund or another order type carries its parent; the parent is what the flag lives on.
		if ( is_object( $order ) && method_exists( $order, 'get_parent_id' ) ) {
			$parent_id = (int) $order->get_parent_id();

			if ( $parent_id > 0 ) {
				$resolved = wc_get_order( $parent_id );

				return $resolved instanceof \WC_Order ? $resolved : null;
			}
		}

		return null;
	}
}
