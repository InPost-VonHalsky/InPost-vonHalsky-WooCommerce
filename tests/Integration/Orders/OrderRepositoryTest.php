<?php
/**
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Tests\Integration\Orders;

use Inpost\VonHalsky\Orders\OrderRepository;

/**
 * The class docblock names claim_for_conversion() as "the important method": a conditional UPDATE, not an
 * if-statement, so that two concurrent Action Scheduler workers cannot both convert the same marketplace
 * order into a WooCommerce order. The unit suite asserts the WHERE clause it builds; this proves the
 * resulting state machine against real MySQL — every state a second caller could plausibly encounter
 * (already running, already converted, released after a failure) is admitted or refused correctly.
 *
 * A genuinely concurrent, two-connection race is not exercised here: WP_UnitTestCase wraps each test in an
 * uncommitted transaction on $wpdb's own connection, so a second MySQL connection could not see the seeded
 * row at all under REPEATABLE READ — any such test would pass for the wrong reason (row invisibility, not
 * the UPDATE's atomicity) rather than proving anything. The atomicity itself is a MySQL guarantee of a
 * single UPDATE statement, which is what the WHERE-clause tests above exercise.
 */
final class OrderRepositoryTest extends \WP_UnitTestCase {

	private OrderRepository $orders;

	public function setUp(): void {
		parent::setUp();
		$this->orders = new OrderRepository();
	}

	private function seed( string $inpost_order_id ): void {
		$this->orders->save(
			array( 'inpost_order_id' => $inpost_order_id, 'status' => 'ACCEPTED', 'buyer_email' => 'a@b.pl' ),
			'org-1',
			'pl'
		);
	}

	public function test_a_second_claim_attempt_is_refused_once_the_first_succeeded(): void {
		$this->seed( 'ord-claim-1' );

		self::assertTrue( $this->orders->claim_for_conversion( 'ord-claim-1' ) );
		self::assertFalse(
			$this->orders->claim_for_conversion( 'ord-claim-1' ),
			'Once running, a second claim for the same order must be refused, not silently accepted.'
		);
	}

	public function test_claim_is_refused_once_a_wc_order_already_exists(): void {
		$this->seed( 'ord-claim-2' );
		$this->orders->mark_converted( 'ord-claim-2', 555 );

		self::assertFalse( $this->orders->claim_for_conversion( 'ord-claim-2' ) );
	}

	public function test_claim_is_available_again_after_a_failed_attempt_releases_it(): void {
		$this->seed( 'ord-claim-3' );

		self::assertTrue( $this->orders->claim_for_conversion( 'ord-claim-3' ) );
		$this->orders->mark_failed( 'ord-claim-3', 'transient error' );

		self::assertTrue(
			$this->orders->claim_for_conversion( 'ord-claim-3' ),
			'A failed conversion must release the claim so the next pass can retry it.'
		);
	}

	public function test_reclaiming_after_success_is_refused_even_though_the_row_still_matches_the_original_filter(): void {
		// The most likely real-world double-claim: worker A finishes and marks it converted; worker B,
		// already mid-poll of the same batch, tries to claim the same id a moment later.
		$this->seed( 'ord-claim-5' );
		self::assertTrue( $this->orders->claim_for_conversion( 'ord-claim-5' ) );

		$this->orders->mark_converted( 'ord-claim-5', 777 );

		self::assertFalse( $this->orders->claim_for_conversion( 'ord-claim-5' ) );
	}
}
