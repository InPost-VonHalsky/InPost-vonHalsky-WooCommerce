<?php
/**
 * Offers list screen (F10).
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Admin\Screen;

use Inpost\VonHalsky\Admin\Menu;
use Inpost\VonHalsky\Admin\Post\OfferActions;
use Inpost\VonHalsky\Admin\Table\OfferTable;
use Inpost\VonHalsky\Api\ApiConnectionValidator;
use Inpost\VonHalsky\Scheduler\Scheduler;
use Inpost\VonHalsky\Support\Security;

defined( 'ABSPATH' ) || exit;

/**
 * The offers list.
 *
 * The form posts back to this screen rather than to admin-post.php, because WP_List_Table's bulk selector is
 * named `action` and that is the same parameter admin-post.php routes on. Bulk handling therefore happens here,
 * before anything is rendered, so a redirect is still possible.
 */
final class OffersScreen {

	/**
	 * Constructor.
	 *
	 * @param OfferActions           $actions   Action handlers.
	 * @param ApiConnectionValidator $validator Readiness.
	 * @param Scheduler              $scheduler Scheduler.
	 */
	public function __construct(
		private OfferActions $actions,
		private ApiConnectionValidator $validator,
		private Scheduler $scheduler
	) {}

	/**
	 * Register.
	 */
	public function register(): void {
		add_filter( 'inpost_vh_admin_pages', array( $this, 'declare_page' ) );

		// Bulk operations must be applied before output starts, so they can redirect. admin_init runs early
		// enough and still has the request intact.
		add_action( 'admin_init', array( $this, 'maybe_handle_bulk' ), 20 );
	}

	/**
	 * Declare the page.
	 *
	 * @param array<int, array<string, mixed>> $pages Pages.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function declare_page( array $pages ): array {
		$pages[] = array(
			'slug'       => Menu::PAGE_OFFERS,
			'title'      => __( 'Oferty InPost', 'inpost-vonhalsky' ),
			'menu_title' => __( 'Oferty', 'inpost-vonhalsky' ),
			'capability' => Security::CAP,
			'callback'   => array( $this, 'render' ),
			'order'      => 10,
		);

		return $pages;
	}

	/**
	 * Apply a bulk operation when this screen was posted to.
	 */
	public function maybe_handle_bulk(): void {
		if ( Menu::PAGE_OFFERS !== Menu::current_page() ) {
			return;
		}

		$method = isset( $_SERVER['REQUEST_METHOD'] )
			? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) )
			: '';

		if ( 'POST' !== $method ) {
			return;
		}

		$this->actions->handle_bulk();
	}

	/**
	 * Render.
	 */
	public function render(): void {
		Security::require_cap();

		$table = new OfferTable();
		$table->prepare_items();

		echo '<div class="wrap inpost-vh-offers">';
		echo '<h1 class="wp-heading-inline">' . esc_html__( 'Oferty InPost', 'inpost-vonhalsky' ) . '</h1>';

		printf(
			' <a href="%s" class="page-title-action">%s</a>',
			esc_url( admin_url( 'edit.php?post_type=product' ) ),
			esc_html__( 'Dodaj z listy produktów', 'inpost-vonhalsky' )
		);

		echo '<hr class="wp-header-end">';

		$this->render_notices();

		// The whole list, including the bulk selector, lives in one POST form back to this page.
		echo '<form method="post">';
		printf( '<input type="hidden" name="page" value="%s">', esc_attr( Menu::PAGE_OFFERS ) );

		// Preserve the current view and filters across a bulk submission, so the merchant lands where they were.
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only list state.
		foreach ( array( 'view', 'status', 's', 'paged' ) as $key ) {
			if ( isset( $_REQUEST[ $key ] ) && '' !== $_REQUEST[ $key ] ) {
				printf(
					'<input type="hidden" name="%s" value="%s">',
					esc_attr( $key ),
					esc_attr( sanitize_text_field( wp_unslash( (string) $_REQUEST[ $key ] ) ) )
				);
			}
		}
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$table->views();
		$table->search_box( __( 'Szukaj ofert', 'inpost-vonhalsky' ), 'inpost-vh-offer-search' );
		$table->display();

		echo '</form>';
		echo '</div>';
	}

	/**
	 * Context the merchant needs before acting on the list.
	 */
	private function render_notices(): void {
		$result = $this->actions->latest_result( get_current_user_id() );

		if ( null !== $result ) {
			$this->render_bulk_result( $result );
		}

		if ( ! $this->validator->is_configured() ) {
			printf(
				'<div class="notice notice-warning"><p>%s <a href="%s">%s</a></p></div>',
				esc_html__( 'Integracja nie jest jeszcze skonfigurowana — wysyłka ofert będzie odrzucana.', 'inpost-vonhalsky' ),
				esc_url( Menu::url( Menu::PAGE_SETTINGS ) ),
				esc_html__( 'Przejdź do ustawień', 'inpost-vonhalsky' )
			);
		}

		if ( ! $this->scheduler->available() ) {
			echo '<div class="notice notice-error"><p>'
				. esc_html__( 'Action Scheduler jest niedostępny — operacje masowe i wysyłka w tle nie będą działać.', 'inpost-vonhalsky' )
				. '</p></div>';
		}

		// A queued backlog is worth surfacing: without it, a merchant who queued forty sends sees a list that
		// appears not to have changed and repeats the operation. The command poller is recurring, not a
		// one-time bulk operation, so it must not keep this notice visible.
		$pending = $this->scheduler->is_pending( OfferActions::HOOK_BULK );

		if ( $pending ) {
			printf(
				'<div class="notice notice-info"><p>%s <a href="%s">%s</a></p></div>',
				esc_html__( 'W kolejce są operacje na ofertach — statusy zaktualizują się po ich wykonaniu.', 'inpost-vonhalsky' ),
				esc_url( Menu::url( Menu::PAGE_STATUS ) ),
				esc_html__( 'Zobacz status kolejki', 'inpost-vonhalsky' )
			);
		}
	}

	/**
	 * The outcome of the merchant's last bulk operation, once every queued batch has reported in.
	 *
	 * @param array<string, mixed> $result Report from OfferActions::latest_result().
	 */
	private function render_bulk_result( array $result ): void {
		$failures = (array) ( $result['failures'] ?? array() );
		$ok       = (int) ( $result['ok'] ?? 0 );
		$total    = (int) ( $result['total'] ?? 0 );

		printf(
			'<div class="notice %s"><p>%s</p>',
			esc_attr( array() === $failures ? 'notice-success' : 'notice-warning' ),
			esc_html(
				sprintf(
					/* translators: 1: operation label, 2: number of offers that succeeded, 3: total number of offers */
					__( 'Zakończono operację „%1$s”: %2$d z %3$d ofert powiodło się.', 'inpost-vonhalsky' ),
					(string) ( $result['label'] ?? '' ),
					$ok,
					$total
				)
			)
		);

		if ( array() !== $failures ) {
			echo '<ul style="list-style:disc;margin-left:1.5em;">';

			foreach ( $failures as $failure ) {
				printf(
					'<li>%s</li>',
					esc_html(
						sprintf(
							/* translators: 1: InPost offer id, 2: failure reason */
							__( 'Oferta #%1$d: %2$s', 'inpost-vonhalsky' ),
							(int) ( $failure['offer_id'] ?? 0 ),
							(string) ( $failure['message'] ?? '' )
						)
					)
				);
			}

			echo '</ul>';
		}

		echo '</div>';
	}
}
