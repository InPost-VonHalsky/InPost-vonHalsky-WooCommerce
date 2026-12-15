<?php
/**
 * What to do with an offer whose product left the shop (GOKINT-1146).
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Offer;

defined( 'ABSPATH' ) || exit;

/**
 * Decides how an offer follows its product out of the shop.
 *
 * A product that is trashed, deleted or unpublished can no longer be bought in the shop, so its offer must
 * stop selling at InPost too. Before this, the offer was only marked as a local draft, which also stopped the
 * jobs that watch it: the offer stayed live at InPost and could be bought.
 *
 * Kept free of WordPress and of the database so every case can be unit-tested:
 *
 *   LOCAL  never reached InPost: nothing to close, it only becomes a local draft
 *   CLOSE  selling at InPost (live or sold out): close it there
 *   WAIT   at InPost but not closable yet (a create in flight, under review): flag it, and close it once a
 *          refresh shows it selling
 *   NONE   already closed or expired at InPost
 */
final class ProductWithdrawal {

	public const LOCAL = 'local';
	public const CLOSE = 'close';
	public const WAIT  = 'wait';
	public const NONE  = 'none';

	/**
	 * Statuses an offer can no longer sell from.
	 */
	private const ENDED = array( OfferStatus::CLOSED, OfferStatus::EXPIRED );

	/**
	 * Decide for one offer.
	 *
	 * @param array<string, mixed> $offer Offer row (status, inpost_offer_id, command_status).
	 */
	public static function decide( array $offer ): string {
		$status          = strtoupper( (string) ( $offer['status'] ?? '' ) );
		$inpost_offer_id = trim( (string) ( $offer['inpost_offer_id'] ?? '' ) );
		$in_flight       = CommandDecision::STATUS_PENDING === (string) ( $offer['command_status'] ?? '' );

		if ( '' === $inpost_offer_id ) {
			// A create still in flight becomes an offer at InPost moments later; leaving it a draft would stop
			// the command poller and lose it there, selling.
			return $in_flight ? self::WAIT : self::LOCAL;
		}

		if ( in_array( $status, self::ENDED, true ) ) {
			return self::NONE;
		}

		return self::is_selling( $status ) ? self::CLOSE : self::WAIT;
	}

	/**
	 * Whether InPost may sell the offer in this status, which is when closing it is both needed and accepted.
	 *
	 * @param string $status Offer status.
	 */
	public static function is_selling( string $status ): bool {
		return OfferStatus::is_live( $status ) || OfferStatus::SOLDOUT === strtoupper( $status );
	}
}
