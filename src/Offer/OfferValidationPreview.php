<?php
/**
 * Offer validation, without sending (F17 dry-run support).
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Offer;

defined( 'ABSPATH' ) || exit;

/**
 * Answers "would this offer send cleanly right now?" without touching the API.
 *
 * SendOfferService::send() runs the same OfferValidator::validate() call, but always as a prelude to an
 * actual API call and an actual save_validation() write. A dry run needs the check without either of
 * those side effects, so it lives here rather than as a flag threaded through SendOfferService — the CLI
 * is the first caller, but nothing about this is CLI-specific.
 */
final class OfferValidationPreview {

	/**
	 * Constructor.
	 *
	 * @param OfferRepository $offers    Offer repository.
	 * @param OfferValidator  $validator Validator.
	 */
	public function __construct(
		private OfferRepository $offers,
		private OfferValidator $validator
	) {}

	/**
	 * Validate one offer, read-only.
	 *
	 * @param int $offer_id Offer id.
	 *
	 * @return array{
	 *     found:bool,
	 *     offer_id:int,
	 *     product_id:int,
	 *     issues:array<int, array<string, mixed>>,
	 *     blocking:array<int, array<string, mixed>>,
	 *     can_submit:bool
	 * }
	 */
	public function preview( int $offer_id ): array {
		$offer = $this->offers->load_aggregate( $offer_id );

		if ( null === $offer ) {
			return array(
				'found'      => false,
				'offer_id'   => $offer_id,
				'product_id' => 0,
				'issues'     => array(),
				'blocking'   => array(),
				'can_submit' => false,
			);
		}

		$product_id = (int) ( $offer['product_id'] ?? 0 );
		$product    = $product_id > 0 ? wc_get_product( $product_id ) : null;
		$product    = $product instanceof \WC_Product ? $product : null;

		$issues = $this->validator->validate( $offer, $product );

		return array(
			'found'      => true,
			'offer_id'   => $offer_id,
			'product_id' => $product_id,
			'issues'     => $issues,
			'blocking'   => $this->validator->group( $issues )[ OfferValidator::ERROR ],
			'can_submit' => $this->validator->can_submit( $issues ),
		);
	}
}
