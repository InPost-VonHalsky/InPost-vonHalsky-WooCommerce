<?php
/**
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Tests\Unit\Offer;

use Inpost\VonHalsky\Offer\CommandDecision;
use Inpost\VonHalsky\Offer\OfferStatus;
use Inpost\VonHalsky\Offer\ProductWithdrawal;
use PHPUnit\Framework\TestCase;

/**
 * GOKINT-1146: what happens to an offer when its product leaves the shop.
 */
final class ProductWithdrawalTest extends TestCase {

	public function test_offer_that_never_reached_inpost_only_becomes_a_local_draft(): void {
		self::assertSame( ProductWithdrawal::LOCAL, ProductWithdrawal::decide( array( 'status' => OfferStatus::DRAFT ) ) );
		self::assertSame( ProductWithdrawal::LOCAL, ProductWithdrawal::decide( array( 'status' => OfferStatus::ERROR_NOT_CREATED, 'inpost_offer_id' => '  ' ) ) );
	}

	/**
	 * Parking it as a draft would stop the command poller, and the offer InPost creates would sell untracked.
	 */
	public function test_create_in_flight_waits_instead_of_becoming_a_draft(): void {
		$offer = array(
			'status'         => OfferStatus::SENT,
			'command_status' => CommandDecision::STATUS_PENDING,
		);

		self::assertSame( ProductWithdrawal::WAIT, ProductWithdrawal::decide( $offer ) );
	}

	/**
	 * @dataProvider selling_statuses
	 */
	public function test_selling_offer_is_closed( string $status ): void {
		self::assertSame( ProductWithdrawal::CLOSE, ProductWithdrawal::decide( array( 'status' => $status, 'inpost_offer_id' => 'off-1' ) ) );
	}

	/**
	 * @return array<string, array{string}>
	 */
	public static function selling_statuses(): array {
		return array(
			'published' => array( OfferStatus::PUBLISHED ),
			'active'    => array( OfferStatus::ACTIVE ),
			'updated'   => array( OfferStatus::UPDATED ),
			'reopened'  => array( OfferStatus::REOPENED ),
			'sold out'  => array( OfferStatus::SOLDOUT ),
			'lowercase' => array( 'published' ),
		);
	}

	public function test_offer_under_review_waits_for_a_refresh(): void {
		self::assertSame( ProductWithdrawal::WAIT, ProductWithdrawal::decide( array( 'status' => OfferStatus::PENDING, 'inpost_offer_id' => 'off-1' ) ) );
	}

	public function test_closed_or_expired_offer_needs_nothing(): void {
		self::assertSame( ProductWithdrawal::NONE, ProductWithdrawal::decide( array( 'status' => OfferStatus::CLOSED, 'inpost_offer_id' => 'off-1' ) ) );
		self::assertSame( ProductWithdrawal::NONE, ProductWithdrawal::decide( array( 'status' => OfferStatus::EXPIRED, 'inpost_offer_id' => 'off-1' ) ) );
	}
}
