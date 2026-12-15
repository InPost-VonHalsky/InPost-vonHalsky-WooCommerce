<?php
/**
 * Category mapping screen (F05).
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Admin\Screen;

use Inpost\VonHalsky\Admin\Menu;
use Inpost\VonHalsky\Admin\Table\CategoryMappingTable;
use Inpost\VonHalsky\Api\ApiConnectionValidator;
use Inpost\VonHalsky\Config\Settings;
use Inpost\VonHalsky\Mapping\CategoryLinkRepository;
use Inpost\VonHalsky\Mapping\CategoryTreeReader;
use Inpost\VonHalsky\Support\Security;
use Inpost\VonHalsky\Sync\SyncRunRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Links WooCommerce product categories to InPost leaf categories.
 *
 * Two halves: a list of what is already mapped, and an editor for one InPost category at a time. The editor
 * is driven by search rather than by a rendered tree — with thousands of categories, typing three letters
 * beats expanding six levels — but the tree is available for browsing when the merchant does not know the
 * name.
 *
 * The screen refuses to be useful before the catalogue exists, and says why: an empty mapping form with no
 * explanation is the most common "the plugin is broken" report on integrations like this one.
 */
final class CategoryMappingScreen {

	/**
	 * Constructor.
	 *
	 * @param Settings               $settings  Settings.
	 * @param CategoryLinkRepository $links     Links.
	 * @param CategoryTreeReader     $reader    Tree reader.
	 * @param ApiConnectionValidator $validator Readiness.
	 * @param SyncRunRepository      $runs      Sync progress.
	 */
	public function __construct(
		private Settings $settings,
		private CategoryLinkRepository $links,
		private CategoryTreeReader $reader,
		private ApiConnectionValidator $validator,
		private SyncRunRepository $runs
	) {}

	/**
	 * Register.
	 */
	public function register(): void {
		add_filter( 'inpost_vh_admin_pages', array( $this, 'declare_page' ) );
		add_action( 'inpost_vh_admin_assets', array( $this, 'enqueue' ), 10, 1 );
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
			'slug'       => Menu::PAGE_CATEGORY_MAPPING,
			'title'      => __( 'Mapowanie kategorii InPost', 'inpost-vonhalsky' ),
			'menu_title' => __( 'Mapowanie kategorii', 'inpost-vonhalsky' ),
			'capability' => Security::CAP,
			'callback'   => array( $this, 'render' ),
			'order'      => 30,
		);

		return $pages;
	}

	/**
	 * Enqueue the tree/search script.
	 *
	 * @param string $page Current InPost page slug.
	 */
	public function enqueue( string $page ): void {
		if ( Menu::PAGE_CATEGORY_MAPPING !== $page ) {
			return;
		}

		wp_enqueue_script(
			'inpost-vh-category-mapping',
			INPOST_VH_URL . 'assets/admin/js/category-mapping.js',
			array( 'wp-a11y' ),
			INPOST_VH_VERSION,
			true
		);

		wp_localize_script(
			'inpost-vh-category-mapping',
			'inpostVhMapping',
			array(
				'ajaxUrl'  => admin_url( 'admin-ajax.php' ),
				'nonce'    => Security::ajax_nonce(),
				'minChars' => 2,
				'i18n'     => array(
					'searching'    => __( 'Szukam…', 'inpost-vonhalsky' ),
					'noResults'    => __( 'Brak wyników.', 'inpost-vonhalsky' ),
					'capped'       => __( 'Pokazano pierwsze 50 wyników — uściślij zapytanie.', 'inpost-vonhalsky' ),
					'loading'      => __( 'Wczytuję…', 'inpost-vonhalsky' ),
					'error'        => __( 'Nie udało się pobrać danych.', 'inpost-vonhalsky' ),
					'selected'     => __( 'Wybrano:', 'inpost-vonhalsky' ),
					'leafOnly'     => __( 'Tylko kategorie końcowe można mapować.', 'inpost-vonhalsky' ),
					'resultsFound' => __( 'Znaleziono wyniki wyszukiwania.', 'inpost-vonhalsky' ),
				),
			)
		);
	}

	/**
	 * Render.
	 */
	public function render(): void {
		Security::require_cap();

		echo '<div class="wrap inpost-vh-category-mapping">';
		echo '<h1>' . esc_html__( 'InPost — mapowanie kategorii', 'inpost-vonhalsky' ) . '</h1>';

		$attribute_run = $this->runs->current( SyncRunRepository::TYPE_ATTRIBUTES, $this->settings->api_language() );

		if ( null !== $attribute_run ) {
			printf(
				'<div class="notice notice-info"><p>%s</p></div>',
				esc_html(
					sprintf(
						/* translators: %d: number of processed categories */
						__( 'Synchronizacja atrybutów trwa. Liczba przetworzonych kategorii: %d. Nie uruchamiaj kolejnej synchronizacji — postęp jest widoczny na bieżąco.', 'inpost-vonhalsky' ),
						(int) $attribute_run['processed']
					)
				)
			);
		}

		$message = $this->validator->mapping_message();

		if ( '' !== $message ) {
			echo '<div class="notice notice-warning"><p>' . esc_html( $message ) . '</p>';

			if ( ApiConnectionValidator::STATUS_AWAITING === $this->validator->mapping_status() ) {
				printf(
					'<p><a href="%s" class="button button-primary">%s</a></p>',
					esc_url( Menu::url( Menu::PAGE_STATUS ) ),
					esc_html(
						null === $attribute_run
							? __( 'Przejdź do statusu i uruchom synchronizację', 'inpost-vonhalsky' )
							: __( 'Zobacz postęp synchronizacji', 'inpost-vonhalsky' )
					)
				);
			}

			echo '</div></div>';

			return;
		}

		$this->render_editor();

		echo '<p class="description">'
			. esc_html__( 'Oferta bez przypisanej kategorii InPost zostanie odrzucona. Mapowania dodasz w formularzu powyżej; mapować można wyłącznie kategorie końcowe — te bez podkategorii.', 'inpost-vonhalsky' )
			. '</p>';

		$this->render_list();

		echo '</div>';
	}

	/**
	 * The editor for one InPost category.
	 */
	private function render_editor(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only selection of which category to edit.
		$mapping_id = isset( $_GET['mapping'] ) ? absint( wp_unslash( $_GET['mapping'] ) ) : 0;

		$category = $mapping_id > 0 ? $this->reader->find( $mapping_id ) : null;

		$selected_terms = null !== $category ? $this->links->term_ids_for( $mapping_id ) : array();

		echo '<div class="card" style="max-width:none;padding:1em 1.5em">';
		echo '<h2 style="margin-top:0">'
			. esc_html(
				null !== $category
					? __( 'Edytuj powiązanie', 'inpost-vonhalsky' )
					: __( 'Nowe powiązanie', 'inpost-vonhalsky' )
			)
			. '</h2>';

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="inpost_vh_save_category_links">';
		Security::nonce_field( 'inpost_vh_save_category_links' );

		echo '<table class="form-table" role="presentation"><tbody>';

		// --- InPost category ------------------------------------------------
		echo '<tr><th scope="row"><label for="inpost-vh-category-search">'
			. esc_html__( 'Kategoria InPost', 'inpost-vonhalsky' ) . '</label></th><td>';

		printf(
			'<input type="hidden" name="mapping_id" id="inpost-vh-mapping-id" value="%d">',
			(int) $mapping_id
		);

		if ( null !== $category ) {
			printf(
				'<p id="inpost-vh-selected" data-empty="0"><strong>%s</strong><br><span class="description">%s</span></p>',
				esc_html( (string) $category['name'] ),
				esc_html( $this->reader->path( $mapping_id ) )
			);
		} else {
			echo '<p id="inpost-vh-selected" data-empty="1"><em>'
				. esc_html__( 'nie wybrano', 'inpost-vonhalsky' ) . '</em></p>';
		}

		printf(
			'<input type="search" id="inpost-vh-category-search" class="regular-text" placeholder="%s" autocomplete="off" aria-controls="inpost-vh-search-results" aria-expanded="false">',
			esc_attr__( 'szukaj kategorii końcowej…', 'inpost-vonhalsky' )
		);

		echo '<div id="inpost-vh-search-results" role="listbox" aria-live="polite" hidden style="max-height:260px;overflow:auto;margin-top:.5em"></div>';

		printf(
			'<p><button type="button" class="button" id="inpost-vh-toggle-tree" aria-expanded="false">%s</button></p>',
			esc_html__( 'Przeglądaj drzewo', 'inpost-vonhalsky' )
		);

		echo '<div id="inpost-vh-tree" hidden style="max-height:360px;overflow:auto;border:1px solid #dcdcde;padding:.5em"></div>';

		echo '</td></tr>';

		// --- Shop categories -----------------------------------------------
		echo '<tr><th scope="row"><label for="inpost-vh-terms">'
			. esc_html__( 'Kategorie sklepu', 'inpost-vonhalsky' ) . '</label></th><td>';

		$this->render_term_select( $selected_terms );

		echo '<p class="description">'
			. esc_html__( 'Możesz wskazać wiele kategorii sklepu. Produkt trafi do tej kategorii InPost, jeśli należy do którejkolwiek z nich.', 'inpost-vonhalsky' )
			. '</p>';

		echo '</td></tr>';
		echo '</tbody></table>';

		submit_button(
			null !== $category
				? __( 'Zapisz powiązanie', 'inpost-vonhalsky' )
				: __( 'Dodaj powiązanie', 'inpost-vonhalsky' )
		);

		if ( null !== $category ) {
			printf(
				' <a href="%s" class="button">%s</a>',
				esc_url( Menu::url( Menu::PAGE_CATEGORY_MAPPING ) ),
				esc_html__( 'Anuluj', 'inpost-vonhalsky' )
			);
		}

		echo '</form>';
		echo '</div>';
	}

	/**
	 * The shop-category multi-select.
	 *
	 * A flat indented select rather than a checkbox tree: WooCommerce catalogues routinely have hundreds of
	 * product categories, and hundreds of checkboxes is a worse experience than a native multi-select that
	 * supports type-to-find and keyboard selection.
	 *
	 * @param int[] $selected Selected term ids.
	 */
	private function render_term_select( array $selected ): void {
		$terms = get_terms(
			array(
				'taxonomy'   => 'product_cat',
				'hide_empty' => false,
				'orderby'    => 'name',
			)
		);

		if ( is_wp_error( $terms ) || array() === $terms ) {
			echo '<p><em>' . esc_html__( 'Sklep nie ma jeszcze kategorii produktów.', 'inpost-vonhalsky' ) . '</em></p>';

			return;
		}

		// Order into a parent-first tree so the indentation is meaningful.
		$by_parent = array();
		foreach ( $terms as $term ) {
			$by_parent[ (int) $term->parent ][] = $term;
		}

		echo '<select name="term_ids[]" id="inpost-vh-terms" multiple size="12" style="min-width:24em">';
		$this->render_term_options( $by_parent, 0, 0, $selected );
		echo '</select>';
	}

	/**
	 * Recursively render indented options.
	 *
	 * @param array<int, array<int, \WP_Term>> $by_parent Terms grouped by parent.
	 * @param int                              $parent_id Current parent.
	 * @param int                              $depth     Current depth.
	 * @param int[]                            $selected  Selected ids.
	 */
	private function render_term_options( array $by_parent, int $parent_id, int $depth, array $selected ): void {
		if ( ! isset( $by_parent[ $parent_id ] ) || $depth > 12 ) {
			return;
		}

		foreach ( $by_parent[ $parent_id ] as $term ) {
			printf(
				'<option value="%d" %s>%s%s</option>',
				(int) $term->term_id,
				selected( in_array( (int) $term->term_id, $selected, true ), true, false ),
				esc_html( str_repeat( '　', $depth ) ),
				esc_html( $term->name )
			);

			$this->render_term_options( $by_parent, (int) $term->term_id, $depth + 1, $selected );
		}
	}

	/**
	 * The list of existing mappings.
	 */
	private function render_list(): void {
		$table = new CategoryMappingTable( $this->settings, $this->links, $this->reader );
		$table->prepare_items();

		echo '<h2>' . esc_html__( 'Istniejące powiązania', 'inpost-vonhalsky' ) . '</h2>';

		echo '<form method="get">';
		printf( '<input type="hidden" name="page" value="%s">', esc_attr( Menu::PAGE_CATEGORY_MAPPING ) );
		$table->search_box( __( 'Szukaj', 'inpost-vonhalsky' ), 'inpost-vh-mapping-search' );
		$table->display();
		echo '</form>';
	}
}
