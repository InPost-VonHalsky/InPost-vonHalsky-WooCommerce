<?php
/**
 * Invoice details of an imported order on the order screen.
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Orders;

defined( 'ABSPATH' ) || exit;

/**
 * Shows under the billing address whether the buyer asked for an invoice, for a company or a person, and the
 * NIP. WooCommerce has no field for either, so without this the merchant had to find them in the order notes.
 */
final class OrderInvoiceDetails {

	/**
	 * Stored legal form of an order whose buyer asked for no invoice.
	 *
	 * Written so an order without an invoice can be told apart from one imported before the legal form was
	 * stored; not an API value (InvoiceDetails.legalForm is PERSON, COMPANY or UNKNOWN).
	 */
	public const NONE = 'NONE';

	/**
	 * Constructor.
	 *
	 * @param OrderRepository $orders Marketplace orders, for the InPost data of orders imported earlier.
	 */
	public function __construct( private OrderRepository $orders ) {}

	/**
	 * Print the invoice details of an InPost order.
	 *
	 * @param mixed $order Order being edited (woocommerce_admin_order_data_after_billing_address).
	 */
	public function render( mixed $order ): void {
		if ( ! $order instanceof \WC_Order || 'yes' !== $order->get_meta( OrderImporter::META_MARKETPLACE ) ) {
			return;
		}

		$legal_form = $order->meta_exists( OrderImporter::META_INVOICE )
			? (string) $order->get_meta( OrderImporter::META_INVOICE )
			: $this->stored_legal_form( $order->get_id() );
		$tax_id     = (string) $order->get_meta( OrderImporter::META_TAX_ID );

		printf(
			'<p class="inpost-vh-invoice"><strong>%s</strong> %s',
			esc_html__( 'Faktura (InPost):', 'inpost-vonhalsky' ),
			esc_html( self::invoice_label( $legal_form, $tax_id ) )
		);

		if ( '' !== $tax_id ) {
			printf( '<br><strong>%s</strong> %s', esc_html__( 'NIP:', 'inpost-vonhalsky' ), esc_html( $tax_id ) );
		}

		echo '</p>';
	}

	/**
	 * Legal form of an order imported before it was stored, read from the InPost order it was made from.
	 *
	 * @param int $wc_order_id WooCommerce order id.
	 *
	 * @return string The legal form, or '' when the InPost order is no longer stored.
	 */
	public function stored_legal_form( int $wc_order_id ): string {
		$stored = $this->orders->find_by_wc_order( $wc_order_id );
		$data   = OrderNormalizer::normalize( $stored['order_data'] ?? array() );

		return array() !== $data ? self::legal_form( $data['invoice'] ) : '';
	}

	/**
	 * Legal form to store for a normalised invoice request (OrderNormalizer's `invoice`).
	 *
	 * @param array<string, mixed> $invoice Normalised invoice request.
	 *
	 * @return string COMPANY, PERSON, UNKNOWN, or NONE when the buyer asked for no invoice.
	 */
	public static function legal_form( array $invoice ): string {
		if ( empty( $invoice['requested'] ) ) {
			return self::NONE;
		}

		// The block's presence alone means the buyer asked for an invoice, even without a legal form.
		$legal_form = (string) ( $invoice['legal_form'] ?? '' );

		return '' !== $legal_form ? $legal_form : 'UNKNOWN';
	}

	/**
	 * What the buyer asked for.
	 *
	 * A NIP means a company invoice whatever the legal form: InPost sends PERSON with a NIP and a company name
	 * for a sole trader. Orders whose legal form could not be found have only the NIP to go by.
	 *
	 * @param string $legal_form COMPANY, PERSON, UNKNOWN, NONE, or '' when unknown.
	 * @param string $tax_id     NIP.
	 */
	public static function invoice_label( string $legal_form, string $tax_id ): string {
		return match ( true ) {
			'' !== $tax_id, 'COMPANY' === $legal_form    => __( 'tak, na firmę', 'inpost-vonhalsky' ),
			'PERSON' === $legal_form                     => __( 'tak, imienna (osoba prywatna)', 'inpost-vonhalsky' ),
			'' === $legal_form, self::NONE === $legal_form => __( 'nie', 'inpost-vonhalsky' ),
			default                                      => __( 'tak', 'inpost-vonhalsky' ),
		};
	}
}
