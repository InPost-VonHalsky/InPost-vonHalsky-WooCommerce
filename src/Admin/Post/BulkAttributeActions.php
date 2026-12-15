<?php
/**
 * Applies a bulk attribute edit (GOKINT-1137).
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Admin\Post;

use Inpost\VonHalsky\Admin\Menu;
use Inpost\VonHalsky\Admin\Screen\BulkAttributeScreen;
use Inpost\VonHalsky\Offer\BulkAttributeEditService;
use Inpost\VonHalsky\Support\AdminNotices;
use Inpost\VonHalsky\Support\Security;

defined( 'ABSPATH' ) || exit;

/**
 * The "Apply" button of the bulk attribute edit screen.
 */
final class BulkAttributeActions {

	/**
	 * Constructor.
	 *
	 * @param BulkAttributeEditService $service Bulk edit.
	 */
	public function __construct( private BulkAttributeEditService $service ) {}

	/**
	 * Register.
	 */
	public function register(): void {
		add_action( 'admin_post_inpost_vh_bulk_attributes_apply', array( $this, 'apply' ) );
	}

	/**
	 * Apply the previewed changes to the selected offers.
	 */
	public function apply(): void {
		Security::require_cap();
		Security::verify_nonce( 'inpost_vh_bulk_attributes_apply' );
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- nonce verified above.
		$token = isset( $_POST['token'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['token'] ) ) : '';
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- JSON decoded here and sanitized field by field below.
		$changes = isset( $_POST['changes'] ) ? json_decode( wp_unslash( (string) $_POST['changes'] ), true ) : array();
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		$offer_ids = BulkAttributeScreen::selection( $token );

		if ( null === $offer_ids || ! is_array( $changes ) ) {
			AdminNotices::error( __( 'Zaznaczenie wygasło. Zaznacz oferty na liście ofert i wybierz „Edytuj atrybuty” ponownie.', 'inpost-vonhalsky' ) );
			wp_safe_redirect( Menu::url( Menu::PAGE_OFFERS ) );
			exit;
		}

		// The changes come back from the page as JSON: they are cleaned again, like a fresh submission.
		$sanitized = array();

		foreach ( $changes as $change ) {
			if ( is_array( $change ) ) {
				$sanitized[] = array(
					'key'    => sanitize_text_field( (string) ( $change['key'] ?? '' ) ),
					'op'     => sanitize_key( (string) ( $change['op'] ?? '' ) ),
					'values' => array_map( 'sanitize_text_field', array_map( 'strval', (array) ( $change['values'] ?? array() ) ) ),
					'source' => sanitize_text_field( (string) ( $change['source'] ?? '' ) ),
				);
			}
		}

		$result = $this->service->apply( $offer_ids, $sanitized );

		AdminNotices::success(
			sprintf(
				/* translators: 1: changed values, 2: offers, 3: skipped, 4: category mappings, 5: offers queued for InPost */
				__( 'Zmieniono %1$d wartości w %2$d ofertach, pominięto %3$d, zmieniono %4$d mapowań kategorii. Do wysłania do InPost: %5$d ofert (wyśle je zadanie wysyłki zmienionych ofert).', 'inpost-vonhalsky' ),
				$result['changed'],
				$result['offers'],
				$result['skipped'],
				$result['mappings'],
				$result['flagged']
			)
		);

		delete_transient( BulkAttributeScreen::SELECTION_TRANSIENT . get_current_user_id() . '_' . $token );

		wp_safe_redirect( Menu::url( Menu::PAGE_OFFERS ) );
		exit;
	}
}
