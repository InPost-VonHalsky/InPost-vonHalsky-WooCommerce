<?php
/**
 * Events screen (F12).
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Admin\Screen;

use Inpost\VonHalsky\Admin\Menu;
use Inpost\VonHalsky\Admin\Table\EventTable;
use Inpost\VonHalsky\Events\EventCursor;
use Inpost\VonHalsky\Events\EventStore;
use Inpost\VonHalsky\Support\Security;

defined( 'ABSPATH' ) || exit;

/**
 * Shows the raw offer/order event streams EventStore already records.
 *
 * The sync engine (cursor, lease, deduplication) has worked and been tested since F12 shipped; this screen closes
 * the one gap the client-facing brief named explicitly — that a merchant had no way to see, from the admin, why
 * an offer was rejected or an order changed state, even though the answer was sitting in the event tables the
 * whole time.
 *
 * Two tabs, one table class: offer events and order events share the same filter/paginate/link shape, and only
 * the entity link and type vocabulary differ — see EventTable.
 */
final class EventsScreen {

	/**
	 * Constructor.
	 *
	 * @param EventStore $events Event store, for the stream counts shown in the tab labels.
	 */
	public function __construct( private EventStore $events ) {}

	/**
	 * Register the screen.
	 */
	public function register(): void {
		add_filter( 'inpost_vh_admin_pages', array( $this, 'declare_page' ) );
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
			'slug'       => Menu::PAGE_EVENTS,
			'title'      => __( 'Zdarzenia InPost', 'inpost-vonhalsky' ),
			'menu_title' => __( 'Zdarzenia', 'inpost-vonhalsky' ),
			'capability' => Security::CAP,
			'callback'   => array( $this, 'render' ),
			'order'      => 50,
		);

		return $pages;
	}

	/**
	 * Render.
	 */
	public function render(): void {
		Security::require_cap();

		$stream = $this->current_stream();
		$counts = $this->events->counts();

		echo '<div class="wrap inpost-vh-events">';
		echo '<h1>' . esc_html__( 'Zdarzenia InPost', 'inpost-vonhalsky' ) . '</h1>';
		echo '<p class="description">'
			. esc_html__( 'Surowe zdarzenia pobrane z InPost dla ofert i zamówień — pomagają ustalić, dlaczego oferta została odrzucona lub zamówienie zmieniło status.', 'inpost-vonhalsky' )
			. '</p>';

		$this->render_tabs( $stream, $counts );

		$table = new EventTable( $stream );
		$table->prepare_items();

		echo '<form method="get">';
		printf( '<input type="hidden" name="page" value="%s">', esc_attr( Menu::PAGE_EVENTS ) );
		printf( '<input type="hidden" name="stream" value="%s">', esc_attr( $stream ) );
		$table->display();
		echo '</form>';

		echo '</div>';
	}

	/**
	 * The offer/order tab switcher.
	 *
	 * @param string                      $current Active stream.
	 * @param array{offer:int, order:int} $counts  Row counts per stream.
	 */
	private function render_tabs( string $current, array $counts ): void {
		echo '<h2 class="nav-tab-wrapper">';

		foreach (
			array(
				EventCursor::STREAM_OFFER => array( __( 'Oferty', 'inpost-vonhalsky' ), $counts['offer'] ?? 0 ),
				EventCursor::STREAM_ORDER => array( __( 'Zamówienia', 'inpost-vonhalsky' ), $counts['order'] ?? 0 ),
			) as $stream => $spec
		) {
			printf(
				'<a href="%s" class="nav-tab%s">%s <span class="count">(%s)</span></a>',
				esc_url( Menu::url( Menu::PAGE_EVENTS, array( 'stream' => $stream ) ) ),
				$current === $stream ? ' nav-tab-active' : '',
				esc_html( $spec[0] ),
				esc_html( number_format_i18n( (int) $spec[1] ) )
			);
		}

		echo '</h2>';
	}

	/**
	 * The active stream, defaulting to offers.
	 */
	private function current_stream(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only tab state.
		$stream = isset( $_REQUEST['stream'] ) ? sanitize_key( wp_unslash( (string) $_REQUEST['stream'] ) ) : EventCursor::STREAM_OFFER;

		return EventCursor::STREAM_ORDER === $stream ? EventCursor::STREAM_ORDER : EventCursor::STREAM_OFFER;
	}
}
