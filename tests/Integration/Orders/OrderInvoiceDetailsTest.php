<?php
/**
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Tests\Integration\Orders;

use Inpost\VonHalsky\Config\Settings;
use Inpost\VonHalsky\Db\Schema;
use Inpost\VonHalsky\Log\Logger;
use Inpost\VonHalsky\Orders\OrderImporter;
use Inpost\VonHalsky\Orders\OrderInvoiceDetails;
use Inpost\VonHalsky\Orders\OrderRepository;

/**
 * The buyer's invoice request (InvoiceDetails: legalForm, taxId) must be visible on the order screen, under
 * the billing address, not only in an order note.
 */
final class OrderInvoiceDetailsTest extends \WP_UnitTestCase {

	/**
	 * Seed an InPost order row and import it.
	 *
	 * @param string                    $id      InPost order id.
	 * @param array<string, mixed>|null $invoice InvoiceDetails, or null when the buyer asked for none.
	 */
	private function import( string $id, ?array $invoice ): \WC_Order {
		global $wpdb;

		$payload = array(
			'id'       => $id,
			'status'   => 'accepted',
			'buyer'    => array( 'firstName' => 'Anna', 'lastName' => 'Kowalska', 'email' => 'anna@example.com' ),
			'total'    => array( 'grossPrice' => array( 'amount' => '10.00', 'currency' => 'PLN' ) ),
			'items'    => array( array( 'offerId' => 'off-none', 'name' => 'Kubek', 'quantity' => 1, 'price' => array( 'amount' => '10.00', 'currency' => 'PLN' ) ) ),
			'delivery' => array( 'deliveryType' => 'COURIER' ),
		);

		if ( null !== $invoice ) {
			$payload['invoice'] = $invoice;
		}

		$wpdb->insert(
			Schema::table( Schema::ORDER ),
			array(
				'inpost_order_id' => $id,
				'organization_id' => 'org-1',
				'status'          => 'ACCEPTED',
				'language'        => 'pl',
				'order_data'      => (string) wp_json_encode( $payload ),
				'items_count'     => 1,
				'total_amount'    => '10.00',
				'total_currency'  => 'PLN',
				'created_at'      => current_time( 'mysql', true ),
				'updated_at'      => current_time( 'mysql', true ),
				'synced_at'       => current_time( 'mysql', true ),
			)
		);

		$result = ( new OrderImporter( new Settings(), new OrderRepository(), new Logger( new Settings() ) ) )->import( $id );
		self::assertTrue( $result['ok'], $result['message'] );

		$order = wc_get_order( $result['wc_order_id'] );
		self::assertInstanceOf( \WC_Order::class, $order );

		return $order;
	}

	private function rendered( \WC_Order $order ): string {
		ob_start();
		( new OrderInvoiceDetails( new OrderRepository() ) )->render( $order );

		return (string) ob_get_clean();
	}

	public function test_company_invoice_shows_the_nip_under_the_billing_address(): void {
		$order = $this->import(
			'ord-invoice-company',
			array( 'legalForm' => 'COMPANY', 'companyName' => 'ACME sp. z o.o.', 'taxIdPrefix' => 'PL', 'taxId' => '5260250995', 'email' => 'faktury@acme.pl' )
		);

		self::assertSame( 'COMPANY', $order->get_meta( OrderImporter::META_INVOICE ) );
		self::assertSame( 'ACME sp. z o.o.', $order->get_billing_company() );

		$html = $this->rendered( $order );
		self::assertStringContainsString( __( 'tak, na firmę', 'inpost-vonhalsky' ), $html );
		self::assertStringContainsString( 'PL5260250995', $html );
	}

	public function test_personal_invoice_without_nip_is_shown_as_such(): void {
		$order = $this->import( 'ord-invoice-person', array( 'legalForm' => 'PERSON', 'email' => 'anna@example.com' ) );

		$html = $this->rendered( $order );
		self::assertStringContainsString( __( 'tak, imienna (osoba prywatna)', 'inpost-vonhalsky' ), $html );
		self::assertStringNotContainsString( __( 'NIP:', 'inpost-vonhalsky' ), $html );
	}

	public function test_order_without_an_invoice_request_says_no(): void {
		$order = $this->import( 'ord-invoice-none', null );

		self::assertSame( OrderInvoiceDetails::NONE, $order->get_meta( OrderImporter::META_INVOICE ) );
		self::assertStringContainsString( '</strong> ' . __( 'nie', 'inpost-vonhalsky' ) . '</p>', $this->rendered( $order ) );
	}

	public function test_sole_trader_with_nip_is_a_company_invoice(): void {
		$order = $this->import(
			'ord-invoice-sole-trader',
			array( 'legalForm' => 'PERSON', 'companyName' => 'Jan Nowak Usługi', 'taxId' => '5260250995', 'email' => 'jan@example.com' )
		);

		self::assertSame( 'PERSON', $order->get_meta( OrderImporter::META_INVOICE ) );
		self::assertStringContainsString( __( 'tak, na firmę', 'inpost-vonhalsky' ), $this->rendered( $order ) );
	}

	public function test_order_imported_before_the_legal_form_was_stored_reads_it_from_the_inpost_order(): void {
		$order = $this->import( 'ord-invoice-legacy', array( 'legalForm' => 'PERSON', 'email' => 'anna@example.com' ) );
		$order->delete_meta_data( OrderImporter::META_INVOICE );
		$order->save();

		$order = wc_get_order( $order->get_id() );
		self::assertInstanceOf( \WC_Order::class, $order );
		self::assertStringContainsString( __( 'tak, imienna (osoba prywatna)', 'inpost-vonhalsky' ), $this->rendered( $order ) );
	}
}
