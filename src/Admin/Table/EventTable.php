<?php
/**
 * Event list table (F12).
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Admin\Table;

use Inpost\VonHalsky\Admin\Menu;
use Inpost\VonHalsky\Db\Query;
use Inpost\VonHalsky\Db\Schema;
use Inpost\VonHalsky\Events\EventCursor;

defined( 'ABSPATH' ) || exit;

// WP_List_Table is not autoloaded on every admin screen.
if ( ! class_exists( '\\WP_List_Table' ) && defined( 'ABSPATH' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

/**
 * Lists raw offer or order events recorded by EventStore.
 *
 * The engine (cursor, dedup, lease) has been in place and tested since F12 shipped; what was missing was a way
 * for a merchant to actually see why an offer got rejected or an order changed state without querying the
 * database directly. One class serves both streams — the query shape (filter by type/date, paginate, link to the
 * related entity) is identical, only the entity link and the type vocabulary differ, and those are the two
 * things driven by the `$stream` constructor argument.
 */
final class EventTable extends \WP_List_Table {

	/**
	 * Constructor.
	 *
	 * @param string $stream One of EventCursor::STREAM_OFFER / STREAM_ORDER.
	 */
	public function __construct( private string $stream ) {
		parent::__construct(
			array(
				'singular' => 'inpost_event',
				'plural'   => 'inpost_events',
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
			'type'       => __( 'Typ zdarzenia', 'inpost-vonhalsky' ),
			'entity'     => $this->is_order()
				? __( 'Zamówienie', 'inpost-vonhalsky' )
				: __( 'Oferta', 'inpost-vonhalsky' ),
			'occured_at' => __( 'Wystąpiło', 'inpost-vonhalsky' ),
			'created_at' => __( 'Zarejestrowano', 'inpost-vonhalsky' ),
		);
	}

	/**
	 * Sortable columns.
	 *
	 * @return array<string, array<int, mixed>>
	 */
	protected function get_sortable_columns(): array {
		return array(
			'occured_at' => array( 'occured_at', true ),
			'created_at' => array( 'created_at', false ),
		);
	}

	/**
	 * Load rows.
	 */
	public function prepare_items(): void {
		global $wpdb;

		$per_page = $this->get_items_per_page( 'inpost_vh_events_per_page', 20 );

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only list state from the URL.
		$paged     = isset( $_REQUEST['paged'] ) ? max( 1, absint( wp_unslash( $_REQUEST['paged'] ) ) ) : 1;
		$orderby   = isset( $_REQUEST['orderby'] ) ? sanitize_key( wp_unslash( (string) $_REQUEST['orderby'] ) ) : 'occured_at';
		$order     = isset( $_REQUEST['order'] ) ? sanitize_key( wp_unslash( (string) $_REQUEST['order'] ) ) : 'desc';
		$type      = isset( $_REQUEST['event_type'] ) ? sanitize_text_field( wp_unslash( (string) $_REQUEST['event_type'] ) ) : '';
		$date_from = isset( $_REQUEST['date_from'] ) ? sanitize_text_field( wp_unslash( (string) $_REQUEST['date_from'] ) ) : '';
		$date_to   = isset( $_REQUEST['date_to'] ) ? sanitize_text_field( wp_unslash( (string) $_REQUEST['date_to'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$table       = $this->is_order() ? Schema::table( Schema::ORDER_EVENT ) : Schema::table( Schema::OFFER_EVENT );
		$type_column = $this->is_order() ? 'order_event_type' : 'offer_event_type';

		$where  = array( '1=1' );
		$params = array();

		if ( '' !== $type ) {
			$where[]  = "e.{$type_column} = %s";
			$params[] = strtoupper( $type );
		}

		// Filtered on occurred_at when the API reported it, falling back to the local recording time
		// otherwise — an event with no reported timestamp should not simply disappear from a date filter.
		if ( '' !== $date_from ) {
			$where[]  = 'COALESCE(e.occured_at, e.created_at) >= %s';
			$params[] = gmdate( 'Y-m-d 00:00:00', (int) strtotime( $date_from ) );
		}

		if ( '' !== $date_to ) {
			$where[]  = 'COALESCE(e.occured_at, e.created_at) <= %s';
			$params[] = gmdate( 'Y-m-d 23:59:59', (int) strtotime( $date_to ) );
		}

		$where_sql = implode( ' AND ', $where );

		$order_sql = Query::order_by(
			$orderby,
			$order,
			array(
				'occured_at' => 'e.occured_at',
				'created_at' => 'e.created_at',
			),
			'occured_at'
		);

		$offset = ( $paged - 1 ) * $per_page;

		if ( $this->is_order() ) {
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- identifier from Schema::table(); $where_sql/$order_sql are built from literal fragments and Query::order_by()'s whitelist, never request data; values bound via $params.
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT e.inpost_order_event_id AS event_id, e.order_event_type AS type,
					        e.occured_at, e.created_at, e.inpost_order_id AS entity_ref, e.wc_order_id
					   FROM `{$table}` e
					  WHERE {$where_sql}
					  {$order_sql}
					  LIMIT %d OFFSET %d",
					...array_merge( $params, array( $per_page, $offset ) )
				),
				ARRAY_A
			);
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		} else {
			$offers = Schema::table( Schema::OFFER );

			// LEFT JOIN: an offer event can arrive before the local offer row exists (or after it has been
			// deleted locally), and the event itself must still show up.
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- identifiers from Schema::table(); $where_sql/$order_sql are built from literal fragments and Query::order_by()'s whitelist, never request data; values bound via $params.
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT e.inpost_offer_event_id AS event_id, e.offer_event_type AS type,
					        e.occured_at, e.created_at, e.inpost_offer_id AS entity_ref,
					        o.entity_id AS local_offer_id
					   FROM `{$table}` e
				  LEFT JOIN `{$offers}` o ON o.inpost_offer_id = e.inpost_offer_id
					  WHERE {$where_sql}
					  {$order_sql}
					  LIMIT %d OFFSET %d",
					...array_merge( $params, array( $per_page, $offset ) )
				),
				ARRAY_A
			);
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- identifier from Schema::table(); $where_sql is built from literal fragments, never request data; values bound via $params through Query::maybe_prepare().
		$total = (int) $wpdb->get_var(
			Query::maybe_prepare( "SELECT COUNT(*) FROM `{$table}` e WHERE {$where_sql}", $params )
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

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
		if ( $this->is_order() ) {
			esc_html_e( 'Brak zarejestrowanych zdarzeń zamówień.', 'inpost-vonhalsky' );
			return;
		}

		esc_html_e( 'Brak zarejestrowanych zdarzeń ofert.', 'inpost-vonhalsky' );
	}

	/**
	 * The type/date filter controls.
	 *
	 * @param string $which Top or bottom.
	 */
	protected function extra_tablenav( $which ): void {
		if ( 'top' !== $which ) {
			return;
		}

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only filter state.
		$selected_type = isset( $_REQUEST['event_type'] ) ? sanitize_text_field( wp_unslash( (string) $_REQUEST['event_type'] ) ) : '';
		$date_from     = isset( $_REQUEST['date_from'] ) ? sanitize_text_field( wp_unslash( (string) $_REQUEST['date_from'] ) ) : '';
		$date_to       = isset( $_REQUEST['date_to'] ) ? sanitize_text_field( wp_unslash( (string) $_REQUEST['date_to'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		echo '<div class="alignleft actions">';

		echo '<label class="screen-reader-text" for="inpost-vh-event-type-filter">'
			. esc_html__( 'Filtruj po typie zdarzenia', 'inpost-vonhalsky' ) . '</label>';
		echo '<select name="event_type" id="inpost-vh-event-type-filter">';
		printf( '<option value="">%s</option>', esc_html__( 'Wszystkie typy', 'inpost-vonhalsky' ) );

		foreach ( $this->distinct_types() as $type ) {
			printf(
				'<option value="%s" %s>%s</option>',
				esc_attr( $type ),
				selected( $selected_type, $type, false ),
				esc_html( $type )
			);
		}

		echo '</select> ';

		printf(
			'<label class="screen-reader-text" for="inpost-vh-event-date-from">%s</label>'
			. '<input type="date" id="inpost-vh-event-date-from" name="date_from" value="%s" placeholder="%s"> ',
			esc_html__( 'Od daty', 'inpost-vonhalsky' ),
			esc_attr( $date_from ),
			esc_attr__( 'od', 'inpost-vonhalsky' )
		);

		printf(
			'<label class="screen-reader-text" for="inpost-vh-event-date-to">%s</label>'
			. '<input type="date" id="inpost-vh-event-date-to" name="date_to" value="%s" placeholder="%s"> ',
			esc_html__( 'Do daty', 'inpost-vonhalsky' ),
			esc_attr( $date_to ),
			esc_attr__( 'do', 'inpost-vonhalsky' )
		);

		submit_button( __( 'Filtruj', 'inpost-vonhalsky' ), 'secondary', 'filter_action', false );
		echo '</div>';
	}

	/**
	 * The type column.
	 *
	 * @param array<string, mixed> $item Row.
	 */
	protected function column_type( array $item ): string {
		$type = (string) ( $item['type'] ?? '' );

		return sprintf(
			'<span class="inpost-vh-pill inpost-vh-pill--%s">%s</span>',
			esc_attr( $this->pill_for_type( $type ) ),
			esc_html( $type )
		);
	}

	/**
	 * The linked entity column: local offer, or WooCommerce order.
	 *
	 * @param array<string, mixed> $item Row.
	 */
	protected function column_entity( array $item ): string {
		$ref = (string) ( $item['entity_ref'] ?? '' );

		if ( $this->is_order() ) {
			$wc_order_id = (int) ( $item['wc_order_id'] ?? 0 );

			if ( $wc_order_id > 0 ) {
				$order = wc_get_order( $wc_order_id );

				if ( $order instanceof \WC_Order ) {
					return sprintf(
						'<a href="%s">%s</a><div class="inpost-vh-uuid">%s</div>',
						esc_url( $order->get_edit_order_url() ),
						esc_html( $order->get_order_number() ),
						esc_html( $ref )
					);
				}
			}

			return '<span class="description">' . esc_html__( 'jeszcze niezaimportowane', 'inpost-vonhalsky' ) . '</span>'
				. '<div class="inpost-vh-uuid">' . esc_html( $ref ) . '</div>';
		}

		$local_offer_id = (int) ( $item['local_offer_id'] ?? 0 );

		if ( $local_offer_id > 0 ) {
			return sprintf(
				'<a href="%s">%s</a><div class="inpost-vh-uuid">%s</div>',
				esc_url( Menu::url( Menu::PAGE_OFFER_EDIT, array( 'offer' => $local_offer_id ) ) ),
				esc_html__( 'Zobacz ofertę', 'inpost-vonhalsky' ),
				esc_html( $ref )
			);
		}

		return '<span class="description">' . esc_html__( 'brak lokalnej oferty', 'inpost-vonhalsky' ) . '</span>'
			. '<div class="inpost-vh-uuid">' . esc_html( $ref ) . '</div>';
	}

	/**
	 * When the event happened at InPost.
	 *
	 * @param array<string, mixed> $item Row.
	 */
	protected function column_occured_at( array $item ): string {
		$value = (string) ( $item['occured_at'] ?? '' );

		return '' !== $value
			? esc_html( $value )
			: '<span class="description">' . esc_html__( 'nieznane', 'inpost-vonhalsky' ) . '</span>';
	}

	/**
	 * When the event was recorded locally.
	 *
	 * @param array<string, mixed> $item Row.
	 */
	protected function column_created_at( array $item ): string {
		return esc_html( (string) ( $item['created_at'] ?? '' ) );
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
	 * Distinct event types actually present in this stream, for the filter dropdown.
	 *
	 * Read from the data rather than a hardcoded enum: order events have no fixed vocabulary in the SDK, and a
	 * hardcoded offer list would silently go stale the day InPost adds a new offer event type.
	 *
	 * @return string[]
	 */
	private function distinct_types(): array {
		global $wpdb;

		$table       = $this->is_order() ? Schema::table( Schema::ORDER_EVENT ) : Schema::table( Schema::OFFER_EVENT );
		$type_column = $this->is_order() ? 'order_event_type' : 'offer_event_type';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- identifiers from Schema::table() and a fixed two-value column list, never request data.
		$types = $wpdb->get_col( "SELECT DISTINCT {$type_column} FROM `{$table}` WHERE {$type_column} <> '' ORDER BY {$type_column} ASC" );

		return is_array( $types ) ? $types : array();
	}

	/**
	 * A pill colour for an event type, by keyword rather than an exhaustive per-type map — the same heuristic
	 * has to work for both the fixed offer vocabulary and the open-ended order one.
	 *
	 * @param string $type Event type.
	 */
	private function pill_for_type( string $type ): string {
		if ( str_contains( $type, 'FAIL' ) || str_contains( $type, 'REJECT' ) || str_contains( $type, 'ERROR' ) ) {
			return 'error';
		}

		if ( str_contains( $type, 'CLOS' ) || str_contains( $type, 'EXPIR' ) || str_contains( $type, 'CANCEL' ) || str_contains( $type, 'SOLDOUT' ) ) {
			return 'warning';
		}

		if ( str_contains( $type, 'CREAT' ) || str_contains( $type, 'PUBLISH' ) || str_contains( $type, 'ACCEPT' ) || str_contains( $type, 'CONFIRM' ) || str_contains( $type, 'COMPLETE' ) ) {
			return 'ok';
		}

		return 'pending';
	}

	/**
	 * Whether this table shows the order stream.
	 */
	private function is_order(): bool {
		return EventCursor::STREAM_ORDER === $this->stream;
	}
}
