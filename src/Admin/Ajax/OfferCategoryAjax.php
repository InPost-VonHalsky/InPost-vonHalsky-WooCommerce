<?php
/**
 * Offer category change preview endpoint (GOKINT-1136).
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Admin\Ajax;

use Inpost\VonHalsky\Offer\OfferCategoryChangeService;
use Inpost\VonHalsky\Support\Security;

defined( 'ABSPATH' ) || exit;

/**
 * Tells the offer form what moving an offer to another category would do to its attributes.
 *
 * Read-only: the change itself is saved with the form. Category search uses MappingAjax's endpoint.
 */
final class OfferCategoryAjax {

	/**
	 * Constructor.
	 *
	 * @param OfferCategoryChangeService $changes Category change.
	 */
	public function __construct( private OfferCategoryChangeService $changes ) {}

	/**
	 * Register the endpoint.
	 */
	public function register(): void {
		add_action( 'wp_ajax_inpost_vh_offer_category_preview', array( $this, 'preview' ) );
	}

	/**
	 * Preview a category change.
	 */
	public function preview(): void {
		Security::verify_ajax_nonce();
		Security::require_cap();

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- nonce verified above.
		$offer_id = isset( $_REQUEST['offer'] ) ? absint( wp_unslash( $_REQUEST['offer'] ) ) : 0;
		$category = isset( $_REQUEST['category'] ) ? sanitize_text_field( wp_unslash( (string) $_REQUEST['category'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$preview = $this->changes->preview( $offer_id, $category );

		if ( empty( $preview['ok'] ) ) {
			wp_send_json_error( array( 'message' => (string) ( $preview['message'] ?? '' ) ) );
		}

		wp_send_json_success( $preview );
	}
}
