<?php
/**
 * Marketplace orders list screen.
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Admin\Screen;

use Inpost\VonHalsky\Admin\Menu;
use Inpost\VonHalsky\Orders\OrderNormalizer;
use Inpost\VonHalsky\Orders\OrderRepository;
use Inpost\VonHalsky\Orders\OrderStatus;
use Inpost\VonHalsky\Support\Security;

defined( 'ABSPATH' ) || exit;

/**
 * List marketplace orders. Nothing here acts on InPost: it accepts paid orders itself.
 */
final class OrdersScreen {

	/**
	 * Constructor.
	 *
	 * @param OrderRepository $orders Local order storage.
	 */
	public function __construct( private OrderRepository $orders ) {}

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
			'slug'       => Menu::PAGE_ORDERS,
			'title'      => __( 'Zamówienia InPost', 'inpost-vonhalsky' ),
			'menu_title' => __( 'Zamówienia', 'inpost-vonhalsky' ),
			'capability' => Security::CAP,
			'callback'   => array( $this, 'render' ),
			'order'      => 20,
		);

		return $pages;
	}

	/**
	 * Render the order list.
	 */
	public function render(): void {
		Security::require_cap();

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only filter state.
		$status = isset( $_GET['status'] ) ? strtoupper( sanitize_text_field( wp_unslash( (string) $_GET['status'] ) ) ) : '';
		$search = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['s'] ) ) : '';
		$page   = isset( $_GET['paged'] ) ? max( 1, absint( wp_unslash( $_GET['paged'] ) ) ) : 1;
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$statuses = OrderNormalizer::API_STATUSES;

		if ( ! in_array( $status, $statuses, true ) ) {
			$status = '';
		}

		$per_page = 20;
		$result   = $this->orders->paginate(
			array(
				'status'   => $status,
				'search'   => $search,
				'page'     => $page,
				'per_page' => $per_page,
			)
		);
		$stats    = $this->orders->stats();
		$pages    = max( 1, (int) ceil( (int) $result['total'] / $per_page ) );

		echo '<div class="wrap inpost-vh-orders">';
		echo '<h1>' . esc_html__( 'Zamówienia InPost', 'inpost-vonhalsky' ) . '</h1>';
		echo '<p class="description">';
		printf(
			esc_html__( 'Wszystkie: %1$s · Oczekujące: %2$s · Zaimportowane do WooCommerce: %3$s · Błędy importu: %4$s', 'inpost-vonhalsky' ),
			esc_html( number_format_i18n( $stats['total'] ) ),
			esc_html( number_format_i18n( $stats['pending'] ) ),
			esc_html( number_format_i18n( $stats['converted'] ) ),
			esc_html( number_format_i18n( $stats['failed'] ) )
		);
		echo '</p><hr class="wp-header-end">';

		echo '<form method="get">';
		printf( '<input type="hidden" name="page" value="%s">', esc_attr( Menu::PAGE_ORDERS ) );
		echo '<div class="tablenav top"><div class="alignleft actions">';
		echo '<label class="screen-reader-text" for="inpost-order-status">' . esc_html__( 'Filtruj według statusu', 'inpost-vonhalsky' ) . '</label>';
		echo '<select name="status" id="inpost-order-status"><option value="">' . esc_html__( 'Wszystkie statusy', 'inpost-vonhalsky' ) . '</option>';
		foreach ( $statuses as $candidate ) {
			printf(
				'<option value="%1$s"%2$s>%3$s</option>',
				esc_attr( $candidate ),
				selected( $status, $candidate, false ),
				esc_html( OrderStatus::label( $candidate ) )
			);
		}
		echo '</select> <button type="submit" class="button">' . esc_html__( 'Filtruj', 'inpost-vonhalsky' ) . '</button>';
		echo '</div><p class="search-box">';
		printf( '<label class="screen-reader-text" for="inpost-order-search">%s</label>', esc_html__( 'Szukaj zamówień', 'inpost-vonhalsky' ) );
		printf( '<input type="search" id="inpost-order-search" name="s" value="%s">', esc_attr( $search ) );
		echo '<button type="submit" class="button">' . esc_html__( 'Szukaj zamówień', 'inpost-vonhalsky' ) . '</button></p></div>';
		echo '</form>';

		echo '<table class="wp-list-table widefat fixed striped"><thead><tr>';
		foreach (
			array(
				__( 'ID InPost', 'inpost-vonhalsky' ),
				__( 'Status', 'inpost-vonhalsky' ),
				__( 'Kupujący', 'inpost-vonhalsky' ),
				__( 'E-mail', 'inpost-vonhalsky' ),
				__( 'Pozycje', 'inpost-vonhalsky' ),
				__( 'Wartość', 'inpost-vonhalsky' ),
				__( 'Utworzono', 'inpost-vonhalsky' ),
			) as $heading
		) {
			printf( '<th scope="col">%s</th>', esc_html( $heading ) );
		}
		echo '</tr></thead><tbody>';

		if ( array() === $result['rows'] ) {
			echo '<tr><td colspan="7">' . esc_html__( 'Nie znaleziono zamówień.', 'inpost-vonhalsky' ) . '</td></tr>';
		} else {
			foreach ( $result['rows'] as $order ) {
				$this->render_row( $order );
			}
		}

		echo '</tbody></table>';
		$this->render_pagination( $page, $pages, (int) $result['total'], $status, $search );
		echo '</div>';
	}

	/**
	 * Render one order.
	 *
	 * @param array<string, mixed> $order Order row.
	 */
	private function render_row( array $order ): void {
		$order_id = (string) ( $order['inpost_order_id'] ?? '' );
		$status   = strtoupper( (string) ( $order['status'] ?? '' ) );
		$buyer    = (string) ( $order['buyer_name'] ?? '' );
		$email    = (string) ( $order['buyer_email'] ?? '' );
		$amount   = (string) ( $order['total_amount'] ?? '' );
		$currency = (string) ( $order['total_currency'] ?? '' );

		echo '<tr>';
		printf( '<td><code>%s</code></td>', esc_html( $order_id ) );
		$this->render_status_cell( $status );
		if ( '' === $buyer && '' === $email ) {
			// InPost leaves the customer object empty until the order is paid and accepted, so blank cells here
			// are expected, not a sync fault — say so instead of showing nothing.
			printf(
				'<td colspan="2"><span class="description">%s</span></td>',
				esc_html(
					OrderNormalizer::STATUS_CREATED === $status
						? __( 'Dane kupującego pojawią się po opłaceniu zamówienia.', 'inpost-vonhalsky' )
						: __( 'InPost przekazuje dane kupującego dopiero po opłaceniu i akceptacji zamówienia.', 'inpost-vonhalsky' )
				)
			);
		} else {
			printf( '<td>%s</td>', esc_html( $buyer ) );
			printf( '<td>%s</td>', esc_html( $email ) );
		}
		printf( '<td>%s</td>', esc_html( number_format_i18n( (int) ( $order['items_count'] ?? 0 ) ) ) );
		printf( '<td>%s</td>', esc_html( trim( $amount . ' ' . $currency ) ) );
		printf( '<td>%s</td>', esc_html( (string) ( $order['created_at'] ?? '' ) ) );
		echo '</tr>';
	}

	/**
	 * Render the status as a label, keeping the raw API code underneath so the row can be matched against the
	 * API and the event log.
	 *
	 * @param string $status InPost status code.
	 */
	private function render_status_cell( string $status ): void {
		$label       = OrderStatus::label( $status );
		$description = OrderStatus::description( $status );

		printf( '<td%s>', '' !== $description ? ' title="' . esc_attr( $description ) . '"' : '' );

		if ( $label === $status ) {
			// Unknown or empty: the raw code is all there is to show.
			printf( '<code>%s</code>', esc_html( $status ) );
		} else {
			printf( '%s<br><small><code>%s</code></small>', esc_html( $label ), esc_html( $status ) );
		}

		echo '</td>';
	}

	/**
	 * Render paging links while retaining active filters.
	 *
	 * @param int    $page Current page.
	 * @param int    $pages Total pages.
	 * @param int    $total Total matching rows.
	 * @param string $status Current status filter.
	 * @param string $search Current search.
	 */
	private function render_pagination( int $page, int $pages, int $total, string $status, string $search ): void {
		if ( $total <= 0 ) {
			return;
		}

		$args = array( 's' => $search );
		if ( '' !== $status ) {
			$args['status'] = $status;
		}

		echo '<div class="tablenav bottom"><div class="tablenav-pages">';
		printf( '<span class="displaying-num">%s</span> ', esc_html( sprintf( _n( '%s zamówienie', '%s zamówień', $total, 'inpost-vonhalsky' ), number_format_i18n( $total ) ) ) );
		if ( $page > 1 ) {
			printf( '<a class="button" href="%s">%s</a> ', esc_url( Menu::url( Menu::PAGE_ORDERS, array_merge( $args, array( 'paged' => $page - 1 ) ) ) ), esc_html__( 'Poprzednia', 'inpost-vonhalsky' ) );
		}
		printf( '<span class="paging-input">%1$s / %2$s</span> ', esc_html( number_format_i18n( $page ) ), esc_html( number_format_i18n( $pages ) ) );
		if ( $page < $pages ) {
			printf( '<a class="button" href="%s">%s</a>', esc_url( Menu::url( Menu::PAGE_ORDERS, array_merge( $args, array( 'paged' => $page + 1 ) ) ) ), esc_html__( 'Następna', 'inpost-vonhalsky' ) );
		}
		echo '</div></div>';
	}
}
