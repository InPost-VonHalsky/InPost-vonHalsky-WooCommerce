<?php
/**
 * Admin assets.
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Admin;

use Inpost\VonHalsky\Support\Security;

defined( 'ABSPATH' ) || exit;

/**
 * Enqueues admin CSS and JS, only on our own screens.
 *
 * Loading on every admin page is how plugins break unrelated screens; every enqueue here is gated on the
 * current page slug.
 */
final class Assets {

	/**
	 * Enqueue for the current screen.
	 *
	 * @param string $hook_suffix Current admin page hook.
	 */
	public function enqueue( string $hook_suffix ): void {
		$page = Menu::current_page();

		if ( '' === $page ) {
			// The product list and product editor get a small integration script, added by the offers
			// subsystem; nothing global.
			return;
		}

		wp_enqueue_style(
			'inpost-vh-admin',
			INPOST_VH_URL . 'assets/admin/css/admin.css',
			array(),
			INPOST_VH_VERSION
		);

		if ( Menu::PAGE_SETTINGS === $page ) {
			wp_enqueue_script(
				'inpost-vh-settings',
				INPOST_VH_URL . 'assets/admin/js/settings.js',
				array( 'jquery', 'wp-a11y' ),
				INPOST_VH_VERSION,
				true
			);

			wp_localize_script(
				'inpost-vh-settings',
				'inpostVhSettings',
				array(
					'ajaxUrl'     => admin_url( 'admin-ajax.php' ),
					'nonce'       => Security::ajax_nonce(),
					'adminOrigin' => $this->admin_origin(),
					'i18n'        => array(
						'testing'        => __( 'Sprawdzam…', 'inpost-vonhalsky' ),
						'testConnection' => __( 'Testuj połączenie', 'inpost-vonhalsky' ),
						'testApi'        => __( 'Testuj API', 'inpost-vonhalsky' ),
						'popupBlocked'   => __( 'Przeglądarka zablokowała okno logowania. Zezwól na wyskakujące okna dla tej strony i spróbuj ponownie.', 'inpost-vonhalsky' ),
						'connected'      => __( 'Połączono z InPost. Odświeżam stronę…', 'inpost-vonhalsky' ),
						'failed'         => __( 'Autoryzacja nie została zakończona.', 'inpost-vonhalsky' ),
						'unknownError'   => __( 'Nieoczekiwany błąd. Sprawdź logi WooCommerce.', 'inpost-vonhalsky' ),
					),
				)
			);
		}

		if ( Menu::PAGE_OFFER_EDIT === $page ) {
			wp_enqueue_script(
				'inpost-vh-manuals',
				INPOST_VH_URL . 'assets/admin/js/manuals.js',
				array(),
				INPOST_VH_VERSION,
				true
			);

			wp_enqueue_script(
				'inpost-vh-offer-hint',
				INPOST_VH_URL . 'assets/admin/js/offer-hint.js',
				array(),
				INPOST_VH_VERSION,
				true
			);

			wp_localize_script(
				'inpost-vh-offer-hint',
				'inpostVhOfferHint',
				array(
					'ajaxUrl' => admin_url( 'admin-ajax.php' ),
					'nonce'   => Security::ajax_nonce(),
					// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only id of the offer being edited.
					'offerId' => isset( $_GET['offer'] ) ? absint( wp_unslash( $_GET['offer'] ) ) : 0,
					'i18n'    => array(
						'searching'  => __( 'Szukam w katalogu InPost…', 'inpost-vonhalsky' ),
						'applying'   => __( 'Uzupełniam ofertę…', 'inpost-vonhalsky' ),
						'error'      => __( 'Nie udało się pobrać danych. Spróbuj ponownie.', 'inpost-vonhalsky' ),
						/* translators: %d: number of candidates */
						'found'      => __( 'Znaleziono: %d. Wybierz produkt z katalogu InPost.', 'inpost-vonhalsky' ),
						'cached'     => __( '(z pamięci podpowiedzi)', 'inpost-vonhalsky' ),
						/* translators: %d: number of attributes */
						'attributes' => __( 'atrybuty: %d', 'inpost-vonhalsky' ),
						'pick'       => __( 'Wybierz produkt z listy.', 'inpost-vonhalsky' ),
					),
				)
			);

			wp_enqueue_script(
				'inpost-vh-offer-category',
				INPOST_VH_URL . 'assets/admin/js/offer-category.js',
				array(),
				INPOST_VH_VERSION,
				true
			);

			wp_localize_script(
				'inpost-vh-offer-category',
				'inpostVhOfferCategory',
				array(
					'ajaxUrl' => admin_url( 'admin-ajax.php' ),
					'nonce'   => Security::ajax_nonce(),
					// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only id of the offer being edited.
					'offerId' => isset( $_GET['offer'] ) ? absint( wp_unslash( $_GET['offer'] ) ) : 0,
					'i18n'    => array(
						'minChars'     => __( 'Wpisz co najmniej 2 znaki.', 'inpost-vonhalsky' ),
						'searching'    => __( 'Szukam…', 'inpost-vonhalsky' ),
						'loading'      => __( 'Sprawdzam wpływ na atrybuty…', 'inpost-vonhalsky' ),
						'error'        => __( 'Nie udało się pobrać danych. Spróbuj ponownie.', 'inpost-vonhalsky' ),
						/* translators: %s: category path */
						'selected'     => __( 'Nowa kategoria: %s', 'inpost-vonhalsky' ),
						'noAttributes' => __( 'Nie udało się pobrać atrybutów tej kategorii z InPost; sprawdź walidację po zapisaniu.', 'inpost-vonhalsky' ),
						'kept'         => __( 'Atrybuty zachowane:', 'inpost-vonhalsky' ),
						'removed'      => __( 'Atrybuty usuwane (brak ich w nowej kategorii):', 'inpost-vonhalsky' ),
						'added'        => __( 'Nowe atrybuty (* wymagany):', 'inpost-vonhalsky' ),
						'fromProduct'  => __( 'uzupełniony z produktu', 'inpost-vonhalsky' ),
						/* translators: %s: attribute names */
						'missing'      => __( 'Do uzupełnienia przed wysłaniem: %s', 'inpost-vonhalsky' ),
						'saveToApply'  => __( 'Zmiana zostanie zapisana po kliknięciu „Zapisz” albo „Zapisz i wyślij do InPost”.', 'inpost-vonhalsky' ),
						/* translators: %d: number of offers */
						'siblings'     => __( 'Zastosuj też do pozostałych wariantów tego produktu (%d ofert)', 'inpost-vonhalsky' ),
					),
				)
			);
		}

		/**
		 * Enqueue assets for an InPost admin screen.
		 *
		 * @param string $page        Current InPost page slug.
		 * @param string $hook_suffix WordPress hook suffix.
		 */
		do_action( 'inpost_vh_admin_assets', $page, $hook_suffix );
	}

	/**
	 * The admin origin, for validating postMessage in the browser.
	 */
	private function admin_origin(): string {
		$parts = wp_parse_url( admin_url() );

		if ( ! is_array( $parts ) || ! isset( $parts['host'] ) ) {
			return '';
		}

		$origin = ( $parts['scheme'] ?? 'https' ) . '://' . $parts['host'];
		if ( isset( $parts['port'] ) ) {
			$origin .= ':' . $parts['port'];
		}

		return $origin;
	}
}
