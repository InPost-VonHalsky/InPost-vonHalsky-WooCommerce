<?php
/**
 * Marketplace order status labels.
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Orders;

defined( 'ABSPATH' ) || exit;

/**
 * Human labels and explanations for the InPost order statuses.
 *
 * The raw API codes (CREATED, REJECTED, …) say little to a merchant and some mislead: REJECTED is set by InPost
 * itself, mostly for orders left unpaid, not by the seller. The orders list shows these labels and keeps the
 * raw code beside them, so a row can still be matched against the API and the event log.
 *
 * Pure and static: no database. One mapping for the status column and the status filter alike.
 */
final class OrderStatus {

	/**
	 * Labels for every status this plugin knows, the API's own and the older ones the normaliser accepts.
	 *
	 * @return array<string, string> status => label.
	 */
	public static function labels(): array {
		$cancelled_by_buyer = __( 'Anulowane przez kupującego', 'inpost-vonhalsky' );

		return array(
			OrderNormalizer::STATUS_CREATED   => __( 'Oczekuje na płatność', 'inpost-vonhalsky' ),
			OrderNormalizer::STATUS_ACCEPTED  => __( 'Zaakceptowane', 'inpost-vonhalsky' ),
			OrderNormalizer::STATUS_REFUSED   => __( 'Odrzucone przez sprzedawcę', 'inpost-vonhalsky' ),
			OrderNormalizer::STATUS_REJECTED  => __( 'Anulowane przez InPost', 'inpost-vonhalsky' ),
			// CANCELED is the API's spelling; CANCELLED comes from older payloads. Both mean the buyer cancelled.
			OrderNormalizer::STATUS_CANCELED  => $cancelled_by_buyer,
			OrderNormalizer::STATUS_CANCELLED => $cancelled_by_buyer,
			OrderNormalizer::STATUS_PAID      => __( 'Opłacone', 'inpost-vonhalsky' ),
			OrderNormalizer::STATUS_SENT      => __( 'Wysłane', 'inpost-vonhalsky' ),
			OrderNormalizer::STATUS_DELIVERED => __( 'Dostarczone', 'inpost-vonhalsky' ),
			OrderNormalizer::STATUS_COMPLETED => __( 'Zakończone', 'inpost-vonhalsky' ),
			OrderNormalizer::STATUS_REFUNDED  => __( 'Zwrócone', 'inpost-vonhalsky' ),
		);
	}

	/**
	 * A label for one status; an unknown status is returned as its raw code rather than guessed at.
	 *
	 * @param string $status Status, in any case.
	 */
	public static function label( string $status ): string {
		$status = strtoupper( trim( $status ) );

		return self::labels()[ $status ] ?? $status;
	}

	/**
	 * What a status means for the merchant, for a tooltip; empty when the label says it all.
	 *
	 * @param string $status Status, in any case.
	 */
	public static function description( string $status ): string {
		return match ( strtoupper( trim( $status ) ) ) {
			OrderNormalizer::STATUS_CREATED  => __( 'Nowe zamówienie. InPost zaakceptuje je automatycznie po opłaceniu, a nieopłacone po 12 godzinach anuluje.', 'inpost-vonhalsky' ),
			OrderNormalizer::STATUS_ACCEPTED => __( 'Opłacone i zaakceptowane przez InPost — trafia do WooCommerce.', 'inpost-vonhalsky' ),
			OrderNormalizer::STATUS_REJECTED => __( 'Nieopłacone w ciągu 12 godzin albo odrzucone przez InPost z przyczyn technicznych.', 'inpost-vonhalsky' ),
			default                          => '',
		};
	}
}
