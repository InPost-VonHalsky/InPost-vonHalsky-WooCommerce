<?php
/**
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Tests\Unit\Orders;

use Inpost\VonHalsky\Orders\OrderInvoiceDetails;
use Inpost\VonHalsky\Orders\OrderRepository;
use Inpost\VonHalsky\Tests\Support\FakeWpdb;
use PHPUnit\Framework\TestCase;

/**
 * The invoice line under the billing address. A sole trader (PERSON with a NIP) was shown a personal invoice,
 * and an order imported before the legal form was stored showed "nie" although the buyer asked for one.
 */
final class OrderInvoiceDetailsTest extends TestCase {

	private FakeWpdb $wpdb;
	private OrderInvoiceDetails $details;

	protected function setUp(): void {
		parent::setUp();

		$this->wpdb      = new FakeWpdb();
		$GLOBALS['wpdb'] = $this->wpdb;
		$this->details   = new OrderInvoiceDetails( new OrderRepository() );
	}

	/**
	 * @return array<string, array{string, string, string}>
	 */
	public static function label_provider(): array {
		return array(
			'company'                    => array( 'COMPANY', 'PL5260250995', 'tak, na firmę' ),
			'company without NIP'        => array( 'COMPANY', '', 'tak, na firmę' ),
			'person'                     => array( 'PERSON', '', 'tak, imienna (osoba prywatna)' ),
			'person with NIP'            => array( 'PERSON', '0000000000', 'tak, na firmę' ),
			'unknown'                    => array( 'UNKNOWN', '', 'tak' ),
			'unknown with NIP'           => array( 'UNKNOWN', '0000000000', 'tak, na firmę' ),
			'none'                       => array( OrderInvoiceDetails::NONE, '', 'nie' ),
			'legacy order with only NIP' => array( '', '0000000000', 'tak, na firmę' ),
			'legacy order without NIP'   => array( '', '', 'nie' ),
		);
	}

	/**
	 * @dataProvider label_provider
	 */
	public function test_invoice_label( string $legal_form, string $tax_id, string $expected ): void {
		self::assertSame( $expected, OrderInvoiceDetails::invoice_label( $legal_form, $tax_id ) );
	}

	public function test_legal_form_marks_an_order_without_invoice_explicitly(): void {
		self::assertSame( OrderInvoiceDetails::NONE, OrderInvoiceDetails::legal_form( array() ) );
		self::assertSame( OrderInvoiceDetails::NONE, OrderInvoiceDetails::legal_form( array( 'requested' => false, 'legal_form' => '' ) ) );
		self::assertSame( 'PERSON', OrderInvoiceDetails::legal_form( array( 'requested' => true, 'legal_form' => 'PERSON' ) ) );
		self::assertSame( 'UNKNOWN', OrderInvoiceDetails::legal_form( array( 'requested' => true, 'legal_form' => '' ) ) );
	}

	public function test_legacy_order_takes_the_legal_form_from_the_stored_inpost_order(): void {
		$raw = self::stage_order();
		unset( $raw['invoice']['taxId'], $raw['invoice']['companyName'] );
		$this->wpdb->next_get_row = array( 'wc_order_id' => '7', 'order_data' => (string) json_encode( $raw ) );

		$legal_form = $this->details->stored_legal_form( 7 );

		self::assertSame( 'PERSON', $legal_form );
		self::assertSame( 'tak, imienna (osoba prywatna)', OrderInvoiceDetails::invoice_label( $legal_form, '' ) );

		[ $sql, $args ] = $this->wpdb->calls_to( 'prepare' )[0]['args'];
		self::assertStringContainsString( 'wc_order_id = %d', $sql );
		self::assertSame( 7, $args[1] );
	}

	public function test_legacy_order_without_invoice_in_the_stored_inpost_order_is_none(): void {
		$raw = self::stage_order();
		unset( $raw['invoice'] );
		$this->wpdb->next_get_row = array( 'wc_order_id' => '7', 'order_data' => (string) json_encode( $raw ) );

		self::assertSame( OrderInvoiceDetails::NONE, $this->details->stored_legal_form( 7 ) );
	}

	public function test_legacy_order_without_a_stored_inpost_order_falls_back_to_the_nip(): void {
		$legal_form = $this->details->stored_legal_form( 7 );

		self::assertSame( '', $legal_form );
		self::assertSame( 'tak, na firmę', OrderInvoiceDetails::invoice_label( $legal_form, '0000000000' ) );
		self::assertSame( 'nie', OrderInvoiceDetails::invoice_label( $legal_form, '' ) );
	}

	/**
	 * @return array<string, mixed> The anonymized stage order as the API sends it.
	 */
	private static function stage_order(): array {
		$fixture = (string) file_get_contents( dirname( __DIR__, 2 ) . '/fixtures/scoped-sdk/orders.json' );

		return json_decode( $fixture, true, 512, JSON_THROW_ON_ERROR )['data'][0];
	}
}
