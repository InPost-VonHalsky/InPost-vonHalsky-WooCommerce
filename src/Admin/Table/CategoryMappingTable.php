<?php
/**
 * Mapped category list table (F05).
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Admin\Table;

use Inpost\VonHalsky\Admin\Menu;
use Inpost\VonHalsky\Config\Settings;
use Inpost\VonHalsky\Mapping\CategoryLinkRepository;
use Inpost\VonHalsky\Mapping\CategoryTreeReader;
use Inpost\VonHalsky\Support\Security;

defined( 'ABSPATH' ) || exit;

// WP_List_Table is not autoloaded on every admin screen.
if ( ! class_exists( '\\WP_List_Table' ) && defined( 'ABSPATH' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

/**
 * Lists the InPost categories that have at least one shop category linked to them.
 *
 * Built on WP_List_Table so pagination, sorting, search and the screen-options row count all behave the way
 * they do everywhere else in the admin — a merchant should not have to learn this screen.
 */
final class CategoryMappingTable extends \WP_List_Table {

	/**
	 * Constructor.
	 *
	 * @param Settings               $settings Settings.
	 * @param CategoryLinkRepository $links    Links.
	 * @param CategoryTreeReader     $reader   Tree reader.
	 */
	public function __construct(
		private Settings $settings,
		private CategoryLinkRepository $links,
		private CategoryTreeReader $reader
	) {
		parent::__construct(
			array(
				'singular' => 'inpost_mapping',
				'plural'   => 'inpost_mappings',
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
			'name'  => __( 'Kategoria InPost', 'inpost-vonhalsky' ),
			'path'  => __( 'Ścieżka', 'inpost-vonhalsky' ),
			'terms' => __( 'Kategorie sklepu', 'inpost-vonhalsky' ),
			'links' => __( 'Liczba', 'inpost-vonhalsky' ),
			'state' => __( 'Stan', 'inpost-vonhalsky' ),
		);
	}

	/**
	 * Sortable columns.
	 *
	 * @return array<string, array<int, mixed>>
	 */
	protected function get_sortable_columns(): array {
		return array(
			'name'  => array( 'name', true ),
			'links' => array( 'links', false ),
		);
	}

	/**
	 * Load rows.
	 */
	public function prepare_items(): void {
		$per_page = $this->get_items_per_page( 'inpost_vh_mappings_per_page', 20 );

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only list state from the URL.
		$paged   = isset( $_REQUEST['paged'] ) ? max( 1, absint( wp_unslash( $_REQUEST['paged'] ) ) ) : 1;
		$search  = isset( $_REQUEST['s'] ) ? sanitize_text_field( wp_unslash( (string) $_REQUEST['s'] ) ) : '';
		$orderby = isset( $_REQUEST['orderby'] ) ? sanitize_key( wp_unslash( (string) $_REQUEST['orderby'] ) ) : 'name';
		$order   = isset( $_REQUEST['order'] ) ? sanitize_key( wp_unslash( (string) $_REQUEST['order'] ) ) : 'asc';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$result = $this->links->paginate(
			$this->settings->api_language(),
			array(
				'per_page' => $per_page,
				'page'     => $paged,
				'search'   => $search,
				'orderby'  => $orderby,
				'order'    => $order,
			)
		);

		$this->items = $result['rows'];

		$this->set_pagination_args(
			array(
				'total_items' => $result['total'],
				'per_page'    => $per_page,
				'total_pages' => (int) ceil( $result['total'] / max( 1, $per_page ) ),
			)
		);

		$this->_column_headers = array( $this->get_columns(), array(), $this->get_sortable_columns() );
	}

	/**
	 * Empty state.
	 */
	public function no_items(): void {
		esc_html_e( 'Brak zmapowanych kategorii. Użyj formularza poniżej, aby powiązać kategorię sklepu z kategorią InPost.', 'inpost-vonhalsky' );
	}

	/**
	 * The name column, with row actions.
	 *
	 * @param array<string, mixed> $item Row.
	 */
	protected function column_name( array $item ): string {
		$mapping_id = (int) $item['entity_id'];

		$edit_url = Menu::url(
			Menu::PAGE_CATEGORY_MAPPING,
			array(
				'mapping' => $mapping_id,
			)
		);

		$attributes_url = Menu::url(
			Menu::PAGE_ATTRIBUTE_MAPPING,
			array(
				'category' => (string) $item['inpost_category_id'],
			)
		);

		$delete_url = Security::nonce_url(
			admin_url( 'admin-post.php?action=inpost_vh_delete_category_links&mapping_id=' . $mapping_id ),
			'inpost_vh_delete_category_links'
		);

		$actions = array(
			'edit'       => sprintf( '<a href="%s">%s</a>', esc_url( $edit_url ), esc_html__( 'Edytuj', 'inpost-vonhalsky' ) ),
			'attributes' => sprintf( '<a href="%s">%s</a>', esc_url( $attributes_url ), esc_html__( 'Atrybuty', 'inpost-vonhalsky' ) ),
			'delete'     => sprintf(
				'<a href="%s" class="submitdelete" onclick="return confirm(%s)">%s</a>',
				esc_url( $delete_url ),
				esc_attr( wp_json_encode( __( 'Usunąć wszystkie powiązania tej kategorii?', 'inpost-vonhalsky' ) ) ),
				esc_html__( 'Usuń powiązania', 'inpost-vonhalsky' )
			),
		);

		return sprintf(
			'<strong><a href="%s">%s</a></strong><div class="inpost-vh-uuid">%s</div>%s',
			esc_url( $edit_url ),
			esc_html( (string) $item['name'] ),
			esc_html( (string) $item['inpost_category_id'] ),
			$this->row_actions( $actions )
		);
	}

	/**
	 * The path column.
	 *
	 * @param array<string, mixed> $item Row.
	 */
	protected function column_path( array $item ): string {
		return esc_html( $this->reader->path( (int) $item['entity_id'] ) );
	}

	/**
	 * The linked shop categories.
	 *
	 * @param array<string, mixed> $item Row.
	 */
	protected function column_terms( array $item ): string {
		$term_ids = $this->links->term_ids_for( (int) $item['entity_id'] );

		if ( array() === $term_ids ) {
			return '<em>' . esc_html__( 'brak', 'inpost-vonhalsky' ) . '</em>';
		}

		$names = array();

		foreach ( $term_ids as $term_id ) {
			$term = get_term( $term_id, 'product_cat' );

			if ( $term instanceof \WP_Term ) {
				$names[] = esc_html( $term->name );
				continue;
			}

			// Surfaced rather than hidden: a stale link means the offer pipeline will silently skip products
			// that used to resolve through it.
			$names[] = '<span style="color:#d63638">' . sprintf(
				/* translators: %d: term id */
				esc_html__( 'usunięta (#%d)', 'inpost-vonhalsky' ),
				$term_id
			) . '</span>';
		}

		return implode( ', ', $names );
	}

	/**
	 * The link count.
	 *
	 * @param array<string, mixed> $item Row.
	 */
	protected function column_links( array $item ): string {
		return esc_html( number_format_i18n( (int) ( $item['link_count'] ?? 0 ) ) );
	}

	/**
	 * Category state.
	 *
	 * @param array<string, mixed> $item Row.
	 */
	protected function column_state( array $item ): string {
		$parts = array();

		if ( 1 !== (int) $item['is_active'] ) {
			$parts[] = '<span class="inpost-vh-pill inpost-vh-pill--warning">'
				. esc_html__( 'wycofana', 'inpost-vonhalsky' ) . '</span>';
		}

		if ( 1 !== (int) $item['is_leaf'] ) {
			$parts[] = '<span class="inpost-vh-pill inpost-vh-pill--error">'
				. esc_html__( 'nie końcowa', 'inpost-vonhalsky' ) . '</span>';
		}

		if ( array() === $parts ) {
			$parts[] = '<span class="inpost-vh-pill inpost-vh-pill--ok">' . esc_html__( 'aktywna', 'inpost-vonhalsky' ) . '</span>';
		}

		return implode( ' ', $parts );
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
}
