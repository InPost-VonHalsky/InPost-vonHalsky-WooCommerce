<?php
/**
 * Offer list table (F10).
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Admin\Table;

use Inpost\VonHalsky\Admin\Menu;
use Inpost\VonHalsky\Db\Query;
use Inpost\VonHalsky\Db\Schema;
use Inpost\VonHalsky\Offer\CommandDecision;
use Inpost\VonHalsky\Offer\OfferPriceResolver;
use Inpost\VonHalsky\Offer\OfferStatus;
use Inpost\VonHalsky\Support\Security;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( '\\WP_List_Table' ) && defined( 'ABSPATH' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

/**
 * The offers list, with the filters a merchant actually needs.
 *
 * Three filters rather than one, because "what is wrong with my offers?" has three different answers that
 * need different fixes:
 *
 *   status            where the offer stands at InPost
 *   validation        whether our own checks would block it
 *   command           whether a create is still in flight or has failed permanently
 *
 * Bulk actions dispatch to Action Scheduler rather than running inline. Sending forty offers means forty API
 * calls, and doing that in the request that handled the button click times out and leaves the merchant with no
 * idea which ones went through.
 *
 * The query is assembled here rather than in the repository because it is presentation state — filters,
 * sorting, paging — and threading a dozen optional arguments through the repository would make it worse, not
 * better.
 */
final class OfferTable extends \WP_List_Table {

	/**
	 * Constructor.
	 */
	public function __construct() {
		parent::__construct(
			array(
				'singular' => 'inpost_offer',
				'plural'   => 'inpost_offers',
				'ajax'     => false,
			)
		);
	}

	/**
	 * Columns.
	 *
	 * @return array<string, string>
	 */
	public function get_columns(): array {
		return array(
			'cb'         => '<input type="checkbox">',
			'product'    => __( 'Produkt', 'inpost-vonhalsky' ),
			'sku'        => __( 'SKU / EAN', 'inpost-vonhalsky' ),
			'status'     => __( 'Status', 'inpost-vonhalsky' ),
			'validation' => __( 'Walidacja', 'inpost-vonhalsky' ),
			'command'    => __( 'Komenda', 'inpost-vonhalsky' ),
			'api_error'  => __( 'Wysyłka', 'inpost-vonhalsky' ),
			'price'      => __( 'Cena', 'inpost-vonhalsky' ),
			'stock'      => __( 'Stan', 'inpost-vonhalsky' ),
			'synced'     => __( 'Synchronizacja', 'inpost-vonhalsky' ),
		);
	}

	/**
	 * Sortable columns.
	 *
	 * @return array<string, array<int, mixed>>
	 */
	protected function get_sortable_columns(): array {
		return array(
			'status'  => array( 'status', false ),
			'synced'  => array( 'synced', false ),
			'product' => array( 'product', false ),
		);
	}

	/**
	 * Bulk actions.
	 *
	 * @return array<string, string>
	 */
	protected function get_bulk_actions(): array {
		return array(
			'send'            => __( 'Wyślij do InPost', 'inpost-vonhalsky' ),
			'close'           => __( 'Zamknij', 'inpost-vonhalsky' ),
			'reopen'          => __( 'Wznów', 'inpost-vonhalsky' ),
			'unmark_draft'    => __( 'Oznacz jako gotowe', 'inpost-vonhalsky' ),
			'mark_draft'      => __( 'Oznacz jako robocze', 'inpost-vonhalsky' ),
			'refresh'         => __( 'Odśwież z InPost', 'inpost-vonhalsky' ),
			'edit_attributes' => __( 'Edytuj atrybuty', 'inpost-vonhalsky' ),
			'delete'          => __( 'Usuń lokalnie', 'inpost-vonhalsky' ),
		);
	}

	/**
	 * Status filter links above the table.
	 *
	 * @return array<string, string>
	 */
	protected function get_views(): array {
		global $wpdb;

		$table = Schema::table( Schema::OFFER );

		// One grouped query for every count, rather than one per view link.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to invalidate.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT
				    COUNT(*) AS total,
				    SUM(is_draft = 1) AS drafts,
				    SUM(inpost_validation_status = %s) AS invalid,
				    SUM(command_status = %s) AS in_flight,
				    SUM(status = %s) AS failed,
				    SUM(require_api_sync = 1) AS dirty,
				    SUM(product_removed = 1) AS removed
				 FROM %i',
				'errors',
				'PENDING',
				OfferStatus::ERROR_NOT_CREATED,
				$table
			),
			ARRAY_A
		);

		$counts = is_array( $rows ) && isset( $rows[0] ) ? $rows[0] : array();

		$current = $this->current_view();

		$views = array();

		foreach (
			array(
				'all'       => array( __( 'Wszystkie', 'inpost-vonhalsky' ), (int) ( $counts['total'] ?? 0 ) ),
				'drafts'    => array( __( 'Robocze', 'inpost-vonhalsky' ), (int) ( $counts['drafts'] ?? 0 ) ),
				'invalid'   => array( __( 'Z błędami walidacji', 'inpost-vonhalsky' ), (int) ( $counts['invalid'] ?? 0 ) ),
				'in_flight' => array( __( 'W przetwarzaniu', 'inpost-vonhalsky' ), (int) ( $counts['in_flight'] ?? 0 ) ),
				'failed'    => array( __( 'Nieutworzone', 'inpost-vonhalsky' ), (int) ( $counts['failed'] ?? 0 ) ),
				'dirty'     => array( __( 'Do wysłania', 'inpost-vonhalsky' ), (int) ( $counts['dirty'] ?? 0 ) ),
				'removed'   => array( __( 'Produkt usunięty', 'inpost-vonhalsky' ), (int) ( $counts['removed'] ?? 0 ) ),
			) as $key => $spec
		) {
			$url = Menu::url( Menu::PAGE_OFFERS, 'all' === $key ? array() : array( 'view' => $key ) );

			$views[ $key ] = sprintf(
				'<a href="%s"%s>%s <span class="count">(%s)</span></a>',
				esc_url( $url ),
				$current === $key ? ' class="current" aria-current="page"' : '',
				esc_html( $spec[0] ),
				esc_html( number_format_i18n( $spec[1] ) )
			);
		}

		return $views;
	}

	/**
	 * Load rows.
	 */
	public function prepare_items(): void {
		global $wpdb;

		$per_page = $this->get_items_per_page( 'inpost_vh_offers_per_page', 20 );

		// With no sort chosen the newest offer comes first: the merchant has usually just created it (a bulk
		// listing, a draft) and is looking for it, while sorting by sync time would sink every never-sent
		// offer to the end, since NULLs sort last descending.
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only list state from the URL.
		$paged   = isset( $_REQUEST['paged'] ) ? max( 1, absint( wp_unslash( $_REQUEST['paged'] ) ) ) : 1;
		$search  = isset( $_REQUEST['s'] ) ? sanitize_text_field( wp_unslash( (string) $_REQUEST['s'] ) ) : '';
		$orderby = isset( $_REQUEST['orderby'] ) ? sanitize_key( wp_unslash( (string) $_REQUEST['orderby'] ) ) : 'created';
		$order   = isset( $_REQUEST['order'] ) ? sanitize_key( wp_unslash( (string) $_REQUEST['order'] ) ) : 'desc';
		$status  = isset( $_REQUEST['status'] ) ? sanitize_text_field( wp_unslash( (string) $_REQUEST['status'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$offers   = Schema::table( Schema::OFFER );
		$products = Schema::table( Schema::OFFER_PRODUCT );
		$prices   = Schema::table( Schema::OFFER_PRICE );
		$stocks   = Schema::table( Schema::OFFER_STOCK );

		$where  = array( '1=1' );
		$params = array();

		switch ( $this->current_view() ) {
			case 'drafts':
				$where[] = 'o.is_draft = 1';
				break;
			case 'invalid':
				$where[]  = 'o.inpost_validation_status = %s';
				$params[] = OfferStatus::VALIDATION_ERRORS;
				break;
			case 'in_flight':
				$where[]  = 'o.command_status = %s';
				$params[] = CommandDecision::STATUS_PENDING;
				break;
			case 'failed':
				$where[]  = 'o.status = %s';
				$params[] = OfferStatus::ERROR_NOT_CREATED;
				break;
			case 'dirty':
				$where[] = 'o.require_api_sync = 1';
				break;
			case 'removed':
				$where[] = 'o.product_removed = 1';
				break;
		}

		if ( '' !== $status && array_key_exists( strtoupper( $status ), OfferStatus::all() ) ) {
			$where[]  = 'o.status = %s';
			$params[] = strtoupper( $status );
		}

		if ( '' !== $search ) {
			// Search across the fields a merchant would actually paste in.
			$like     = '%' . $wpdb->esc_like( $search ) . '%';
			$where[]  = '(p.name LIKE %s OR p.sku LIKE %s OR p.ean LIKE %s OR o.inpost_offer_id LIKE %s)';
			$params[] = $like;
			$params[] = $like;
			$params[] = $like;
			$params[] = $like;
		}

		$where_sql = implode( ' AND ', $where );

		$order_sql = Query::order_by(
			$orderby,
			$order,
			array(
				'created' => 'o.entity_id',
				'synced'  => 'o.last_api_sync_at',
				'status'  => 'o.status',
				'product' => 'p.name',
			),
			'created'
		);

		$offset = ( $paged - 1 ) * $per_page;

		// LEFT JOINs throughout: an offer created moments ago may not have its satellites written yet, and an
		// INNER JOIN would hide it from the very list the merchant is checking.

		/*
		 * $where_sql and $order_sql are built above from literal fragments: every value is a %s/%d marker
		 * bound through $params, and the ORDER BY expression comes from the whitelist passed to
		 * Query::order_by(). Neither can be expressed as a placeholder, and the sniff cannot follow the
		 * binding through Query::maybe_prepare() either.
		 */
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- the sniff only counts the %i/%d markers it can see textually and cannot evaluate the spread array_merge() call, so it undercounts against the %s markers folded in via {$where_sql}.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT o.*, p.name AS product_name, p.sku, p.ean,
				        pr.gross_price_amount, pr.gross_price_currency, pr.price_mode, pr.shop_price,
				        st.quantity
				   FROM %i o
			  LEFT JOIN %i p ON p.offer_id = o.entity_id
			  LEFT JOIN %i pr ON pr.offer_id = o.entity_id
			  LEFT JOIN %i st ON st.offer_id = o.entity_id
				  WHERE {$where_sql}
				  {$order_sql}
				  LIMIT %d OFFSET %d",
				...array_merge( array( $offers, $products, $prices, $stocks ), $params, array( $per_page, $offset ) )
			),
			ARRAY_A
		);

		$total = (int) $wpdb->get_var(
			Query::maybe_prepare(
				"SELECT COUNT(*) FROM %i o
			  LEFT JOIN %i p ON p.offer_id = o.entity_id
				  WHERE {$where_sql}",
				array_merge( array( $offers, $products ), $params )
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

		$this->items = is_array( $rows ) ? $rows : array();

		$this->set_pagination_args(
			array(
				'total_items' => $total,
				'per_page'    => $per_page,
				'total_pages' => (int) ceil( $total / max( 1, $per_page ) ),
			)
		);

		$this->_column_headers = array( $this->get_columns(), array(), $this->get_sortable_columns() );
	}

	/**
	 * Empty state.
	 */
	public function no_items(): void {
		esc_html_e( 'Brak ofert. Utwórz je z listy produktów WooCommerce, zaznaczając produkty i wybierając akcję masową InPost.', 'inpost-vonhalsky' );
	}

	/**
	 * The extra filter controls.
	 *
	 * @param string $which Top or bottom.
	 */
	protected function extra_tablenav( $which ): void {
		if ( 'top' !== $which ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only filter state.
		$selected = isset( $_REQUEST['status'] ) ? sanitize_text_field( wp_unslash( (string) $_REQUEST['status'] ) ) : '';

		echo '<div class="alignleft actions">';
		echo '<label class="screen-reader-text" for="inpost-vh-status-filter">'
			. esc_html__( 'Filtruj po statusie', 'inpost-vonhalsky' ) . '</label>';
		echo '<select name="status" id="inpost-vh-status-filter">';
		printf(
			'<option value="">%s</option>',
			esc_html__( 'Wszystkie statusy', 'inpost-vonhalsky' )
		);

		foreach ( OfferStatus::all() as $value => $label ) {
			printf(
				'<option value="%s" %s>%s</option>',
				esc_attr( $value ),
				selected( $selected, $value, false ),
				esc_html( $label )
			);
		}

		echo '</select>';
		submit_button( __( 'Filtruj', 'inpost-vonhalsky' ), 'secondary', 'filter_action', false );
		echo '</div>';
	}

	/**
	 * The checkbox column.
	 *
	 * @param array<string, mixed> $item Row.
	 */
	protected function column_cb( $item ): string {
		return sprintf(
			'<input type="checkbox" name="offer_ids[]" value="%d">',
			(int) $item['entity_id']
		);
	}

	/**
	 * The product column, with row actions.
	 *
	 * @param array<string, mixed> $item Row.
	 */
	protected function column_product( array $item ): string {
		$offer_id   = (int) $item['entity_id'];
		$product_id = (int) ( $item['product_id'] ?? 0 );
		$name       = (string) ( $item['product_name'] ?? '' );

		if ( '' === $name && $product_id > 0 ) {
			$product = wc_get_product( $product_id );
			$name    = $product instanceof \WC_Product ? $product->get_name() : '';
		}

		if ( '' === $name ) {
			$name = sprintf(
				/* translators: %d: offer id */
				__( 'Oferta #%d', 'inpost-vonhalsky' ),
				$offer_id
			);
		}

		$edit_url = Menu::url( Menu::PAGE_OFFER_EDIT, array( 'offer' => $offer_id ) );

		$title = sprintf(
			'<strong><a href="%s">%s</a></strong>',
			esc_url( $edit_url ),
			esc_html( $name )
		);

		if ( ! empty( $item['is_draft'] ) ) {
			$title .= ' <span class="inpost-vh-pill inpost-vh-pill--pending">'
				. esc_html__( 'robocza', 'inpost-vonhalsky' ) . '</span>';
		}

		if ( ! empty( $item['product_removed'] ) ) {
			$title .= ' <span class="inpost-vh-pill inpost-vh-pill--warning" title="'
				. esc_attr__( 'Produkt został usunięty, przeniesiony do kosza lub wycofany z publikacji w sklepie. Oferta jest zamykana w InPost; po ponownej publikacji produktu można ją wznowić.', 'inpost-vonhalsky' )
				. '">' . esc_html__( 'produkt usunięty', 'inpost-vonhalsky' ) . '</span>';
		}

		$inpost_offer_id = trim( (string) ( $item['inpost_offer_id'] ?? '' ) );

		if ( '' !== $inpost_offer_id ) {
			$title .= '<div class="inpost-vh-uuid">' . esc_html( $inpost_offer_id ) . '</div>';
		}

		return $title . $this->row_actions( $this->build_row_actions( $item ) );
	}

	/**
	 * Row actions, gated by what is actually legal for this offer.
	 *
	 * @param array<string, mixed> $item Row.
	 *
	 * @return array<string, string>
	 */
	private function build_row_actions( array $item ): array {
		$offer_id        = (int) $item['entity_id'];
		$status          = (string) ( $item['status'] ?? '' );
		$is_draft        = ! empty( $item['is_draft'] );
		$inpost_offer_id = trim( (string) ( $item['inpost_offer_id'] ?? '' ) );

		$actions = array(
			'edit' => sprintf(
				'<a href="%s">%s</a>',
				esc_url( Menu::url( Menu::PAGE_OFFER_EDIT, array( 'offer' => $offer_id ) ) ),
				esc_html__( 'Edytuj', 'inpost-vonhalsky' )
			),
		);

		// Offered for drafts too: sending is the decision that the offer is ready (see SendOfferService::send()).
		$actions['send'] = $this->action_link( 'send', $offer_id, __( 'Wyślij', 'inpost-vonhalsky' ) );

		if ( $is_draft ) {
			$actions['unmark_draft'] = $this->action_link( 'unmark_draft', $offer_id, __( 'Oznacz jako gotową', 'inpost-vonhalsky' ) );
		} else {
			$actions['mark_draft'] = $this->action_link( 'mark_draft', $offer_id, __( 'Oznacz jako roboczą', 'inpost-vonhalsky' ) );
		}

		if ( OfferStatus::can_close( $status, $inpost_offer_id ) ) {
			$actions['close'] = $this->action_link( 'close', $offer_id, __( 'Zamknij', 'inpost-vonhalsky' ) );
		}

		if ( OfferStatus::can_reopen( $status, $inpost_offer_id ) ) {
			$actions['reopen'] = $this->action_link( 'reopen', $offer_id, __( 'Wznów', 'inpost-vonhalsky' ) );
		}

		if ( '' !== $inpost_offer_id ) {
			$actions['refresh'] = $this->action_link( 'refresh', $offer_id, __( 'Odśwież', 'inpost-vonhalsky' ) );
		}

		$actions['delete'] = $this->action_link(
			'delete',
			$offer_id,
			__( 'Usuń', 'inpost-vonhalsky' ),
			__( 'Usunąć tę ofertę lokalnie?', 'inpost-vonhalsky' )
		);

		return $actions;
	}

	/**
	 * Build a nonced action link.
	 *
	 * @param string      $action  Action slug.
	 * @param int         $offer_id Offer id.
	 * @param string      $label   Link text.
	 * @param string|null $confirm Confirmation prompt.
	 */
	private function action_link( string $action, int $offer_id, string $label, ?string $confirm = null ): string {
		$url = Security::nonce_url(
			admin_url(
				sprintf( 'admin-post.php?action=inpost_vh_offer_action&op=%s&offer=%d', $action, $offer_id )
			),
			'inpost_vh_offer_action'
		);

		return sprintf(
			'<a href="%s"%s%s>%s</a>',
			esc_url( $url ),
			'delete' === $action ? ' class="submitdelete"' : '',
			null !== $confirm ? ' onclick="return confirm(' . esc_attr( wp_json_encode( $confirm ) ) . ')"' : '',
			esc_html( $label )
		);
	}

	/**
	 * SKU and EAN.
	 *
	 * @param array<string, mixed> $item Row.
	 */
	protected function column_sku( array $item ): string {
		$sku = (string) ( $item['sku'] ?? '' );
		$ean = (string) ( $item['ean'] ?? '' );

		$parts = array();

		if ( '' !== $sku ) {
			$parts[] = esc_html( $sku );
		}

		if ( '' !== $ean ) {
			$parts[] = '<span class="description">' . esc_html( $ean ) . '</span>';
		} else {
			// EAN is what makes publication possible at all, so its absence belongs in the list, not only in
			// the offer form.
			$parts[] = '<span style="color:#d63638">' . esc_html__( 'brak EAN', 'inpost-vonhalsky' ) . '</span>';
		}

		// No emptiness check: the branch above always contributes a line, either the EAN or the "missing EAN"
		// marker, so $parts can never be empty here.
		return implode( '<br>', $parts );
	}

	/**
	 * Status, with InPost's reason under an offer it rejected or blocked.
	 *
	 * @param array<string, mixed> $item Row.
	 */
	protected function column_status( array $item ): string {
		$status = (string) ( $item['status'] ?? '' );

		$out = sprintf(
			'<span class="inpost-vh-pill inpost-vh-pill--%s">%s</span>',
			esc_attr( OfferStatus::pill( $status ) ),
			esc_html( OfferStatus::label( $status ) )
		);

		$reasons = json_decode( (string) ( $item['inpost_rejection_reasons'] ?? '' ), true );

		if ( OfferStatus::is_failed( $status ) && is_array( $reasons ) ) {
			foreach ( $reasons as $reason ) {
				$message = is_array( $reason ) ? trim( (string) ( $reason['message'] ?? '' ) ) : '';

				if ( '' !== $message ) {
					$out .= '<div class="description">' . esc_html( $message ) . '</div>';
					break;
				}
			}
		}

		return $out;
	}

	/**
	 * Validation verdict, with the first blocking reason inline.
	 *
	 * @param array<string, mixed> $item Row.
	 */
	protected function column_validation( array $item ): string {
		$verdict = (string) ( $item['inpost_validation_status'] ?? OfferStatus::VALIDATION_PENDING );
		$labels  = OfferStatus::validation_labels();

		$pill = match ( $verdict ) {
			OfferStatus::VALIDATION_PASSED => 'ok',
			OfferStatus::VALIDATION_ERRORS => 'error',
			default                        => 'pending',
		};

		$out = sprintf(
			'<span class="inpost-vh-pill inpost-vh-pill--%s">%s</span>',
			esc_attr( $pill ),
			esc_html( $labels[ $verdict ] ?? $verdict )
		);

		if ( OfferStatus::VALIDATION_ERRORS !== $verdict ) {
			return $out;
		}

		// Showing the first blocking reason here saves opening the offer to find out what is wrong, which on a
		// list of four hundred offers is the difference between usable and not.
		$issues = json_decode( (string) ( $item['inpost_validation'] ?? '' ), true );

		if ( ! is_array( $issues ) ) {
			return $out;
		}

		foreach ( $issues as $issue ) {
			if ( 'error' === ( $issue['severity'] ?? '' ) ) {
				$out .= '<div class="description">' . esc_html( (string) ( $issue['message'] ?? '' ) ) . '</div>';
				break;
			}
		}

		return $out;
	}

	/**
	 * Dedicated send-failure state and readable API reason.
	 *
	 * @param array<string, mixed> $item Row.
	 */
	protected function column_api_error( array $item ): string {
		$error = trim( (string) ( $item['last_api_error'] ?? '' ) );

		if ( '' === $error ) {
			return '<span class="description">—</span>';
		}

		return '<span class="inpost-vh-pill inpost-vh-pill--error">'
			. esc_html__( 'Błąd wysyłki', 'inpost-vonhalsky' )
			. '</span><div class="description">' . esc_html( $error ) . '</div>';
	}

	/**
	 * Command state.
	 *
	 * @param array<string, mixed> $item Row.
	 */
	protected function column_command( array $item ): string {
		$command = (string) ( $item['command_status'] ?? '' );

		if ( '' === $command ) {
			return '<span class="description">—</span>';
		}

		$retries = (int) ( $item['command_retry_count'] ?? 0 );

		$pill = match ( strtoupper( $command ) ) {
			CommandDecision::STATUS_SUCCESS => 'ok',
			CommandDecision::STATUS_FAILURE => 'error',
			default                         => 'pending',
		};

		$out = sprintf(
			'<span class="inpost-vh-pill inpost-vh-pill--%s">%s</span>',
			esc_attr( $pill ),
			esc_html( $command )
		);

		if ( $retries > 0 ) {
			$out .= '<div class="description">' . esc_html(
				sprintf(
					/* translators: %d: number of attempts */
					_n( '%d próba', '%d prób', $retries, 'inpost-vonhalsky' ),
					$retries
				)
			) . '</div>';
		}

		return $out;
	}

	/**
	 * Price.
	 *
	 * @param array<string, mixed> $item Row.
	 */
	protected function column_price( array $item ): string {
		$amount = $item['gross_price_amount'] ?? null;

		if ( null === $amount ) {
			return '<span class="description">—</span>';
		}

		$currency = (string) ( $item['gross_price_currency'] ?? '' );
		$out      = esc_html( sprintf( '%s %s', number_format_i18n( (float) $amount, 2 ), $currency ) );

		// GOKINT-1139: a manual price is marked, and the shop price is shown when InPost sells for another one.
		if ( OfferPriceResolver::MODE_MANUAL === ( $item['price_mode'] ?? '' ) ) {
			$out .= ' <span class="inpost-vh-pill inpost-vh-pill--pending">' . esc_html__( 'ręczna', 'inpost-vonhalsky' ) . '</span>';
		}

		$shop = $item['shop_price'] ?? null;

		if ( is_numeric( $shop ) && number_format( (float) $shop, 2, '.', '' ) !== number_format( (float) $amount, 2, '.', '' ) ) {
			$out .= '<div class="description">' . esc_html(
				sprintf(
					/* translators: 1: shop price, 2: currency */
					__( 'w sklepie: %1$s %2$s', 'inpost-vonhalsky' ),
					number_format_i18n( (float) $shop, 2 ),
					$currency
				)
			) . '</div>';
		}

		return $out;
	}

	/**
	 * Stock.
	 *
	 * @param array<string, mixed> $item Row.
	 */
	protected function column_stock( array $item ): string {
		$quantity = $item['quantity'] ?? null;

		if ( null === $quantity ) {
			return '<span class="description">—</span>';
		}

		return esc_html( number_format_i18n( (int) $quantity ) );
	}

	/**
	 * Last sync, plus the pending-resend marker.
	 *
	 * @param array<string, mixed> $item Row.
	 */
	protected function column_synced( array $item ): string {
		$synced = (string) ( $item['last_api_sync_at'] ?? '' );

		$out = '' !== $synced
			? esc_html(
				sprintf(
					/* translators: %s: human-readable time difference */
					__( '%s temu', 'inpost-vonhalsky' ),
					human_time_diff( (int) strtotime( $synced . ' UTC' ) )
				)
			)
			: '<span class="description">' . esc_html__( 'nigdy', 'inpost-vonhalsky' ) . '</span>';

		if ( ! empty( $item['require_api_sync'] ) ) {
			$out .= '<div><span class="inpost-vh-pill inpost-vh-pill--warning">'
				. esc_html__( 'do wysłania', 'inpost-vonhalsky' ) . '</span></div>';
		}

		return $out;
	}

	/**
	 * Fallback renderer.
	 *
	 * @param array<string, mixed> $item        Row.
	 * @param string               $column_name Column.
	 */
	protected function column_default( $item, $column_name ): string {
		return isset( $item[ $column_name ] ) ? esc_html( (string) $item[ $column_name ] ) : '';
	}

	/**
	 * The current view filter.
	 */
	private function current_view(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only list state.
		$view = isset( $_REQUEST['view'] ) ? sanitize_key( wp_unslash( (string) $_REQUEST['view'] ) ) : 'all';

		return in_array( $view, array( 'all', 'drafts', 'invalid', 'in_flight', 'failed', 'dirty', 'removed' ), true )
			? $view
			: 'all';
	}
}
