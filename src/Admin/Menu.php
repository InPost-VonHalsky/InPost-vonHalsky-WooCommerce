<?php
/**
 * Admin menu.
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Admin;

use Inpost\VonHalsky\Support\Security;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the InPost menu and its subpages.
 *
 * Subpages are collected through a filter rather than hardcoded, so each subsystem declares its own
 * screen without this class having to know about it.
 */
final class Menu {

	/**
	 * Top-level menu slug.
	 */
	public const SLUG = 'inpost-vh';

	public const PAGE_SETTINGS          = 'inpost-vh-settings';
	public const PAGE_OFFERS            = 'inpost-vh-offers';
	public const PAGE_OFFER_EDIT        = 'inpost-vh-offer-edit';
	public const PAGE_ORDERS            = 'inpost-vh-orders';
	public const PAGE_EVENTS            = 'inpost-vh-events';
	public const PAGE_CATEGORY_MAPPING  = 'inpost-vh-category-mapping';
	public const PAGE_ATTRIBUTE_MAPPING = 'inpost-vh-attribute-mapping';
	public const PAGE_STATUS            = 'inpost-vh-status';
	public const PAGE_BULK_LIST         = 'inpost-vh-bulk-list';
	public const PAGE_BULK_ATTRIBUTES   = 'inpost-vh-bulk-attributes';

	/**
	 * Register the menu.
	 */
	public function register(): void {
		/*
		 * The parent MUST have a real callback. WordPress only renders a top-level item as
		 * `admin.php?page=<slug>` when get_plugin_page_hook() finds a registered page for that slug; with an
		 * empty callback there is no hook, so _wp_menu_output() falls back to emitting the slug as a relative
		 * href — the link becomes /wp-admin/inpost-vh and the web server answers 404.
		 */
		add_menu_page(
			__( 'InPost', 'inpost-vonhalsky' ),
			__( 'InPost', 'inpost-vonhalsky' ),
			Security::CAP,
			self::SLUG,
			array( $this, 'render_landing' ),
			'dashicons-store',
			56
		);

		/**
		 * Declare an InPost admin subpage.
		 *
		 * Each entry: ['slug' => string, 'title' => string, 'menu_title' => string,
		 *              'capability' => string, 'callback' => callable, 'hidden' => bool, 'order' => int]
		 *
		 * @param array<int, array<string, mixed>> $pages Subpages.
		 */
		$pages = (array) apply_filters( 'inpost_vh_admin_pages', array() );

		usort(
			$pages,
			static fn( array $a, array $b ): int => ( (int) ( $a['order'] ?? 100 ) ) <=> ( (int) ( $b['order'] ?? 100 ) )
		);

		foreach ( $pages as $page ) {
			$slug     = (string) ( $page['slug'] ?? '' );
			$callback = $page['callback'] ?? null;

			if ( '' === $slug || ! is_callable( $callback ) ) {
				continue;
			}

			add_submenu_page(
				! empty( $page['hidden'] ) ? '' : self::SLUG,
				(string) ( $page['title'] ?? '' ),
				(string) ( $page['menu_title'] ?? $page['title'] ?? '' ),
				(string) ( $page['capability'] ?? Security::CAP ),
				$slug,
				$callback
			);
		}

		/*
		 * Now that the parent has a callback, WordPress copies it in as the first submenu entry labelled after
		 * the menu, so the menu would read "InPost > InPost". Relabelled rather than removed: that entry is the
		 * parent, and unsetting index 0 blindly deletes whichever item happens to sit there — which, before the
		 * parent had a callback, was the first real page.
		 */
		global $submenu;

		if ( isset( $submenu[ self::SLUG ][0] ) && self::SLUG === ( $submenu[ self::SLUG ][0][2] ?? '' ) ) {
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Relabels only the entry WordPress auto-copied for our own 'inpost-vh' parent slug, guarded by the slug check above; core exposes no API for renaming that generated entry, and re-registering it with add_submenu_page() would also create a submenu when the page filter yields nothing.
			$submenu[ self::SLUG ][0][0] = __( 'Start', 'inpost-vonhalsky' );
		}
	}

	/**
	 * The landing page behind the top-level menu item.
	 *
	 * Deliberately a real page rather than a redirect to the first subpage: a redirect from an admin page render
	 * happens after output has started, and "InPost" being clickable but empty is the kind of thing that reads as
	 * a broken plugin. The links are built from the registered pages, so this cannot list a screen that does not
	 * exist.
	 */
	public function render_landing(): void {
		Security::require_cap();

		/**
		 * Subpages declared by the other subsystems through the filter.
		 *
		 * @var array<int, array<string, mixed>> $pages
		 */
		$pages = (array) apply_filters( 'inpost_vh_admin_pages', array() );

		usort(
			$pages,
			static fn( array $a, array $b ): int => ( (int) ( $a['order'] ?? 100 ) ) <=> ( (int) ( $b['order'] ?? 100 ) )
		);

		echo '<div class="wrap">';
		echo '<h1>' . esc_html__( 'InPost Buy', 'inpost-vonhalsky' ) . '</h1>';
		echo '<p class="description">'
			. esc_html__( 'Integracja WooCommerce z marketplace InPost. Zacznij od ustawień i połączenia, potem zsynchronizuj kategorie i zmapuj je na kategorie sklepu.', 'inpost-vonhalsky' )
			. '</p>';

		echo '<div class="card" style="max-width:none;padding:1em 1.5em"><ul style="margin:0">';

		foreach ( $pages as $page ) {
			$slug = (string) ( $page['slug'] ?? '' );

			if ( '' === $slug || ! empty( $page['hidden'] ) ) {
				continue;
			}

			if ( ! current_user_can( (string) ( $page['capability'] ?? Security::CAP ) ) ) {
				continue;
			}

			printf(
				'<li style="margin:.35em 0"><a href="%s">%s</a></li>',
				esc_url( self::url( $slug ) ),
				esc_html( (string) ( $page['title'] ?? $page['menu_title'] ?? $slug ) )
			);
		}

		echo '</ul></div>';
		echo '</div>';
	}

	/**
	 * URL of an InPost admin page.
	 *
	 * @param string               $slug Page slug.
	 * @param array<string, mixed> $args Extra query args.
	 */
	public static function url( string $slug, array $args = array() ): string {
		return add_query_arg(
			array_merge( array( 'page' => $slug ), $args ),
			admin_url( 'admin.php' )
		);
	}

	/**
	 * Whether the current admin screen is one of ours.
	 */
	public static function is_inpost_screen(): bool {
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( (string) $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only screen detection.

		return '' !== $page && str_starts_with( $page, 'inpost-vh' );
	}

	/**
	 * The current InPost page slug, or '' when elsewhere.
	 */
	public static function current_page(): string {
		if ( ! self::is_inpost_screen() ) {
			return '';
		}

		return isset( $_GET['page'] ) ? sanitize_key( wp_unslash( (string) $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only screen detection.
	}
}
