<?php
/**
 * Bulk listing from the products list (F11).
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Admin\Product;

use Inpost\VonHalsky\Admin\Menu;
use Inpost\VonHalsky\Config\Settings;
use Inpost\VonHalsky\Log\Logger;
use Inpost\VonHalsky\Offer\OfferCreationService;
use Inpost\VonHalsky\Offer\OfferRepository;
use Inpost\VonHalsky\Offer\OfferStatus;
use Inpost\VonHalsky\Offer\ProductPreValidation;
use Inpost\VonHalsky\Organization\OrganizationService;
use Inpost\VonHalsky\Scheduler\Scheduler;
use Inpost\VonHalsky\Support\AdminNotices;
use Inpost\VonHalsky\Support\Security;

defined( 'ABSPATH' ) || exit;

/**
 * Lets a merchant list products on InPost straight from the WooCommerce products screen.
 *
 * The flow is deliberately not one click. Selecting products and going straight to creation would either create
 * hundreds of drafts that silently fail validation, or refuse the whole batch because of one bad product. So a
 * bulk action lands on an interstitial screen that says, per product, what will happen — and only then creates.
 *
 * That interstitial is Magento's MassListConfirm, and it exists for the same reason: bulk listing is the moment
 * a merchant's catalogue meets the marketplace's requirements for the first time, and it never goes cleanly.
 *
 * Creation itself is queued. Four hundred products is four hundred category resolutions and satellite writes,
 * which is more than one request should attempt.
 */
final class BulkListing {

	public const BULK_ACTION = 'inpost_vh_list_on_inpost';
	public const HOOK_CREATE = 'inpost_vh_create_drafts_batch';

	/**
	 * Products per queued batch.
	 */
	private const BATCH = 20;

	/**
	 * How many products may be judged in one interstitial page load.
	 *
	 * Pre-validation is a few queries per product; beyond this the page itself becomes the problem.
	 */
	private const MAX_PREVIEW = 300;

	/**
	 * Constructor.
	 *
	 * @param Settings             $settings   Settings.
	 * @param ProductPreValidation $prevalidate Pre-validation.
	 * @param OfferCreationService $creator    Draft creation.
	 * @param OfferRepository      $offers     Offer repository.
	 * @param OrganizationService  $orgs       Organizations.
	 * @param Scheduler            $scheduler  Scheduler.
	 * @param Logger               $logger     Logger.
	 */
	public function __construct(
		private Settings $settings,
		private ProductPreValidation $prevalidate,
		private OfferCreationService $creator,
		private OfferRepository $offers,
		private OrganizationService $orgs,
		private Scheduler $scheduler,
		private Logger $logger
	) {}

	/**
	 * Register the hooks.
	 */
	public function register(): void {
		add_filter( 'bulk_actions-edit-product', array( $this, 'add_bulk_action' ) );
		add_filter( 'handle_bulk_actions-edit-product', array( $this, 'handle_bulk_action' ), 10, 3 );

		// A column so the merchant can see at a glance which products are already listed.
		add_filter( 'manage_edit-product_columns', array( $this, 'add_column' ) );
		add_action( 'manage_product_posts_custom_column', array( $this, 'render_column' ), 10, 2 );

		add_filter( 'inpost_vh_admin_pages', array( $this, 'declare_page' ) );
		add_action( 'inpost_vh_admin_assets', array( $this, 'enqueue' ), 10, 1 );

		add_action( 'admin_post_inpost_vh_create_drafts', array( $this, 'create' ) );
		add_action( self::HOOK_CREATE, array( $this, 'run_batch' ), 10, 1 );
	}

	/**
	 * Enqueue the interstitial screen's "suggest a category" script.
	 *
	 * @param string $page Current InPost page slug.
	 */
	public function enqueue( string $page ): void {
		if ( Menu::PAGE_BULK_LIST !== $page ) {
			return;
		}

		wp_enqueue_script(
			'inpost-vh-bulk-listing',
			INPOST_VH_URL . 'assets/admin/js/bulk-listing.js',
			array(),
			INPOST_VH_VERSION,
			true
		);

		wp_localize_script(
			'inpost-vh-bulk-listing',
			'inpostVhBulkListing',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => Security::ajax_nonce(),
				'i18n'    => array(
					'checking'   => __( 'Sprawdzam…', 'inpost-vonhalsky' ),
					'suggest'    => __( 'Sugeruj kategorię', 'inpost-vonhalsky' ),
					'mapIt'      => __( 'Zmapuj tę kategorię', 'inpost-vonhalsky' ),
					/* translators: %d: number of attribute values InPost already knows for this product */
					'attributes' => __( '+ %d wartości atrybutów od InPost', 'inpost-vonhalsky' ),
					'error'      => __( 'Nie udało się pobrać podpowiedzi.', 'inpost-vonhalsky' ),
				),
			)
		);
	}

	/**
	 * Add the bulk action.
	 *
	 * @param array<string, string> $actions Bulk actions.
	 *
	 * @return array<string, string>
	 */
	public function add_bulk_action( array $actions ): array {
		if ( ! Security::can() ) {
			return $actions;
		}

		$actions[ self::BULK_ACTION ] = __( 'Wystaw na InPost', 'inpost-vonhalsky' );

		return $actions;
	}

	/**
	 * Redirect the bulk action to the confirmation screen.
	 *
	 * @param string $redirect_to Redirect URL.
	 * @param string $action      Action.
	 * @param int[]  $post_ids    Selected post ids.
	 */
	public function handle_bulk_action( string $redirect_to, string $action, array $post_ids ): string {
		if ( self::BULK_ACTION !== $action || ! Security::can() ) {
			return $redirect_to;
		}

		// Every variation is its own offer (F07): a selected variable product stands for its variations.
		$product_ids = self::expand_variations( array_values( array_filter( array_map( 'absint', $post_ids ) ) ) );

		if ( array() === $product_ids ) {
			return $redirect_to;
		}

		// Ids travel through a transient rather than the query string: four hundred ids exceed what a URL can
		// carry, and putting them in the URL would also make the confirmation page bookmarkable in a way that
		// invites re-submission.
		$token = 'inpost_vh_bulk_' . wp_generate_password( 12, false, false );

		set_transient( $token, $product_ids, 30 * MINUTE_IN_SECONDS );

		return Menu::url( Menu::PAGE_BULK_LIST, array( 'batch' => $token ) );
	}

	/**
	 * Replace each variable product by its published variations.
	 *
	 * The parent has no price or stock of its own, so it cannot be an offer. A variable product without
	 * published variations stays in the list, so the confirmation screen says why it cannot be listed.
	 *
	 * @param int[] $product_ids Selected product ids.
	 *
	 * @return int[]
	 */
	private static function expand_variations( array $product_ids ): array {
		$expanded = array();

		foreach ( $product_ids as $product_id ) {
			$product    = wc_get_product( $product_id );
			$variations = array();

			if ( $product instanceof \WC_Product && $product->is_type( 'variable' ) ) {
				$variations = array_values(
					array_filter(
						array_map( 'intval', $product->get_children() ),
						static fn( int $id ): bool => 'publish' === get_post_status( $id )
					)
				);
			}

			foreach ( array() !== $variations ? $variations : array( $product_id ) as $id ) {
				$expanded[ $id ] = $id;
			}
		}

		return array_values( $expanded );
	}

	/**
	 * The post whose edit screen shows a product: a variation has none of its own, its parent lists it.
	 *
	 * @param int $product_id Product or variation id.
	 */
	private static function edit_id( int $product_id ): int {
		$parent = 'product_variation' === get_post_type( $product_id ) ? (int) wp_get_post_parent_id( $product_id ) : 0;

		return $parent > 0 ? $parent : $product_id;
	}

	/**
	 * Declare the (hidden) confirmation page.
	 *
	 * @param array<int, array<string, mixed>> $pages Pages.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function declare_page( array $pages ): array {
		$pages[] = array(
			'slug'       => Menu::PAGE_BULK_LIST,
			'title'      => __( 'Wystaw produkty na InPost', 'inpost-vonhalsky' ),
			'menu_title' => __( 'Wystaw produkty', 'inpost-vonhalsky' ),
			'capability' => Security::CAP,
			'callback'   => array( $this, 'render' ),
			'hidden'     => true,
			'order'      => 15,
		);

		return $pages;
	}

	/**
	 * The confirmation screen.
	 */
	public function render(): void {
		Security::require_cap();

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- opaque single-use token, validated below.
		$token = isset( $_GET['batch'] ) ? sanitize_key( wp_unslash( (string) $_GET['batch'] ) ) : '';

		$product_ids = '' !== $token ? get_transient( $token ) : false;

		echo '<div class="wrap inpost-vh-bulk">';
		echo '<h1>' . esc_html__( 'Wystaw produkty na InPost', 'inpost-vonhalsky' ) . '</h1>';

		if ( ! is_array( $product_ids ) || array() === $product_ids ) {
			printf(
				'<div class="notice notice-warning"><p>%s</p></div><p><a href="%s" class="button">%s</a></p></div>',
				esc_html__( 'Wybór produktów wygasł. Zaznacz je ponownie na liście produktów.', 'inpost-vonhalsky' ),
				esc_url( admin_url( 'edit.php?post_type=product' ) ),
				esc_html__( 'Wróć do produktów', 'inpost-vonhalsky' )
			);

			return;
		}

		$truncated = false;

		if ( count( $product_ids ) > self::MAX_PREVIEW ) {
			// Say so rather than silently judging a subset: a merchant told "12 blocked" about a 300-product
			// slice of a 900-product selection would draw the wrong conclusion.
			$truncated   = true;
			$product_ids = array_slice( $product_ids, 0, self::MAX_PREVIEW );
		}

		$report = $this->prevalidate->check_many( $product_ids );

		$this->render_summary( $report, $truncated, count( $product_ids ) );
		$this->render_organization();
		$this->render_table( $report );
		$this->render_form( $report, $token );

		echo '</div>';
	}

	/**
	 * Queue creation for the listable products.
	 */
	public function create(): void {
		Security::require_cap();
		Security::verify_nonce( 'inpost_vh_create_drafts' );

		// The sniff only recognises the WordPress nonce functions when they are called as global functions,
		// so it cannot see the Security::verify_nonce() call directly above.
		// phpcs:disable WordPress.Security.NonceVerification.Missing
		$product_ids = isset( $_POST['product_ids'] )
			? array_map( 'absint', (array) wp_unslash( $_POST['product_ids'] ) )
			: array();
		$product_ids = array_values( array_filter( $product_ids ) );

		$token = isset( $_POST['batch'] ) ? sanitize_key( wp_unslash( (string) $_POST['batch'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		if ( '' !== $token ) {
			delete_transient( $token );
		}

		if ( array() === $product_ids ) {
			AdminNotices::warning( __( 'Nie wybrano produktów do wystawienia.', 'inpost-vonhalsky' ) );

			wp_safe_redirect( admin_url( 'edit.php?post_type=product' ) );
			exit;
		}

		if ( ! $this->scheduler->available() ) {
			// Without a scheduler there is nowhere to defer to. Creating inline is bounded here because the
			// merchant is waiting, so a small batch is honest and a large one is refused.
			if ( count( $product_ids ) > self::BATCH ) {
				AdminNotices::error(
					__( 'Action Scheduler jest niedostępny — wystaw mniejszą partię produktów albo napraw przetwarzanie w tle.', 'inpost-vonhalsky' )
				);

				wp_safe_redirect( Menu::url( Menu::PAGE_OFFERS ) );
				exit;
			}

			$result = $this->creator->create_drafts( $product_ids );

			AdminNotices::success(
				sprintf(
					/* translators: 1: created count, 2: skipped count */
					__( 'Utworzono %1$d ofert roboczych, pominięto %2$d.', 'inpost-vonhalsky' ),
					$result['created'],
					$result['skipped']
				)
			);

			wp_safe_redirect( Menu::url( Menu::PAGE_OFFERS ) );
			exit;
		}

		$batches = array_chunk( $product_ids, self::BATCH );

		foreach ( $batches as $batch ) {
			$this->scheduler->enqueue_async( self::HOOK_CREATE, array( $batch ), false );
		}

		$this->logger->info(
			'Queued draft creation from the products list.',
			array(
				'products' => count( $product_ids ),
				'batches'  => count( $batches ),
			)
		);

		AdminNotices::success(
			sprintf(
				/* translators: %d: number of products */
				_n(
					'Zakolejkowano utworzenie oferty dla %d produktu. Pojawi się na liście ofert za chwilę.',
					'Zakolejkowano utworzenie ofert dla %d produktów. Pojawią się na liście ofert za chwilę.',
					count( $product_ids ),
					'inpost-vonhalsky'
				),
				count( $product_ids )
			)
		);

		wp_safe_redirect( Menu::url( Menu::PAGE_OFFERS ) );
		exit;
	}

	/**
	 * Create drafts for one queued batch.
	 *
	 * @param array<int, int|string> $product_ids Product ids.
	 */
	public function run_batch( array $product_ids ): void {
		$product_ids = array_values( array_filter( array_map( 'absint', (array) $product_ids ) ) );

		if ( array() === $product_ids ) {
			return;
		}

		$result = $this->creator->create_drafts( $product_ids );

		$this->logger->info(
			'Created draft offers from a queued batch.',
			array(
				'created' => $result['created'],
				'skipped' => $result['skipped'],
			)
		);
	}

	/**
	 * Add the InPost column to the products list.
	 *
	 * @param array<string, string> $columns Columns.
	 *
	 * @return array<string, string>
	 */
	public function add_column( array $columns ): array {
		if ( ! Security::can() ) {
			return $columns;
		}

		$columns['inpost_vh'] = __( 'InPost', 'inpost-vonhalsky' );

		return $columns;
	}

	/**
	 * Render the InPost column.
	 *
	 * @param string $column  Column key.
	 * @param int    $post_id Product id.
	 */
	public function render_column( $column, $post_id ): void {
		if ( 'inpost_vh' !== $column ) {
			return;
		}

		$product = wc_get_product( (int) $post_id );

		// A variable product is never an offer itself; show its variations' offers on its row.
		$offers = $product instanceof \WC_Product && $product->is_type( 'variable' )
			? $this->offers->find_by_products( $product->get_children() )
			: $this->offers->find_by_product( (int) $post_id );

		if ( array() === $offers ) {
			echo '<span class="description">—</span>';

			return;
		}

		foreach ( $offers as $offer ) {
			$status = (string) $offer['status'];

			printf(
				'<a href="%s"><span class="inpost-vh-pill inpost-vh-pill--%s">%s</span></a>',
				esc_url( Menu::url( Menu::PAGE_OFFER_EDIT, array( 'offer' => (int) $offer['entity_id'] ) ) ),
				esc_attr( OfferStatus::pill( $status ) ),
				esc_html( OfferStatus::label( $status ) )
			);
		}
	}

	/**
	 * The verdict summary.
	 *
	 * @param array<string, mixed> $report    Pre-validation report.
	 * @param bool                 $truncated Whether the selection was cut down.
	 * @param int                  $judged    How many products were judged.
	 */
	private function render_summary( array $report, bool $truncated, int $judged ): void {
		printf(
			'<p>%s</p>',
			esc_html(
				sprintf(
					/* translators: 1: ready, 2: warning, 3: blocked */
					__( 'Gotowych: %1$d · z ostrzeżeniami: %2$d · zablokowanych: %3$d', 'inpost-vonhalsky' ),
					(int) $report['ready'],
					(int) $report['warning'],
					(int) $report['blocked']
				)
			)
		);

		if ( $truncated ) {
			printf(
				'<div class="notice notice-warning inline"><p>%s</p></div>',
				esc_html(
					sprintf(
						/* translators: %d: number of products shown */
						__( 'Sprawdzono pierwsze %d produktów z zaznaczenia. Pozostałe wystaw w kolejnej partii.', 'inpost-vonhalsky' ),
						$judged
					)
				)
			);
		}

		if ( (int) $report['blocked'] > 0 ) {
			printf(
				'<div class="notice notice-info inline"><p>%s</p></div>',
				esc_html__( 'Produkty zablokowane zostaną pominięte — najczęściej brakuje im zmapowanej kategorii InPost.', 'inpost-vonhalsky' )
			);
		}
	}

	/**
	 * State which organization the offers will belong to.
	 */
	private function render_organization(): void {
		$organization_id = $this->settings->organization_id();

		if ( '' === $organization_id ) {
			printf(
				'<div class="notice notice-error inline"><p>%s <a href="%s">%s</a></p></div>',
				esc_html__( 'Nie wybrano organizacji InPost — oferty nie będą mogły zostać wysłane.', 'inpost-vonhalsky' ),
				esc_url( Menu::url( Menu::PAGE_SETTINGS ) ),
				esc_html__( 'Ustawienia', 'inpost-vonhalsky' )
			);

			return;
		}

		$name = $this->orgs->current_name();

		printf(
			'<p class="description">%s</p>',
			esc_html(
				sprintf(
					/* translators: %s: organization name or id */
					__( 'Oferty zostaną utworzone w organizacji: %s', 'inpost-vonhalsky' ),
					'' !== $name ? $name : $organization_id
				)
			)
		);
	}

	/**
	 * The per-product verdict table.
	 *
	 * @param array<string, mixed> $report Report.
	 */
	private function render_table( array $report ): void {
		echo '<table class="widefat striped"><thead><tr>';
		foreach (
			array(
				__( 'Produkt', 'inpost-vonhalsky' ),
				__( 'Kategoria InPost', 'inpost-vonhalsky' ),
				__( 'Stan', 'inpost-vonhalsky' ),
				__( 'Uwagi', 'inpost-vonhalsky' ),
			) as $heading
		) {
			echo '<th>' . esc_html( $heading ) . '</th>';
		}
		echo '</tr></thead><tbody>';

		foreach ( (array) $report['rows'] as $row ) {
			$verdict = (string) $row['verdict'];

			$pill = match ( $verdict ) {
				ProductPreValidation::READY   => 'ok',
				ProductPreValidation::WARNING => 'warning',
				default                       => 'error',
			};

			$label = match ( $verdict ) {
				ProductPreValidation::READY   => __( 'gotowy', 'inpost-vonhalsky' ),
				ProductPreValidation::WARNING => __( 'ostrzeżenia', 'inpost-vonhalsky' ),
				default                       => __( 'zablokowany', 'inpost-vonhalsky' ),
			};

			echo '<tr>';
			printf(
				'<td><a href="%s">%s</a></td>',
				esc_url( (string) get_edit_post_link( self::edit_id( (int) $row['product_id'] ) ) ),
				esc_html( (string) $row['name'] )
			);
			echo '<td>';
			if ( '' !== (string) $row['category_name'] ) {
				echo esc_html( (string) $row['category_name'] );
			} else {
				printf(
					'<button type="button" class="button button-small inpost-vh-suggest" data-product="%1$d">%2$s</button>'
					. '<div class="inpost-vh-hint" data-product="%1$d" hidden></div>',
					(int) $row['product_id'],
					esc_html__( 'Sugeruj kategorię', 'inpost-vonhalsky' )
				);
			}
			echo '</td>';
			printf(
				'<td><span class="inpost-vh-pill inpost-vh-pill--%s">%s</span></td>',
				esc_attr( $pill ),
				esc_html( $label )
			);

			echo '<td>';
			if ( array() === $row['reasons'] ) {
				echo '<span class="description">—</span>';
			} else {
				echo '<ul style="margin:0;list-style:disc inside">';
				foreach ( (array) $row['reasons'] as $reason ) {
					echo '<li>' . esc_html( (string) $reason ) . '</li>';
				}
				echo '</ul>';
			}
			echo '</td></tr>';
		}

		echo '</tbody></table>';
	}

	/**
	 * The confirm form.
	 *
	 * @param array<string, mixed> $report Report.
	 * @param string               $token  Batch token.
	 */
	private function render_form( array $report, string $token ): void {
		$listable = $this->prevalidate->listable( (array) $report['rows'] );

		if ( array() === $listable ) {
			printf(
				'<p><a href="%s" class="button">%s</a></p>',
				esc_url( admin_url( 'edit.php?post_type=product' ) ),
				esc_html__( 'Wróć do produktów', 'inpost-vonhalsky' )
			);

			return;
		}

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="margin-top:1.5em">';
		echo '<input type="hidden" name="action" value="inpost_vh_create_drafts">';
		printf( '<input type="hidden" name="batch" value="%s">', esc_attr( $token ) );
		Security::nonce_field( 'inpost_vh_create_drafts' );

		foreach ( $listable as $product_id ) {
			printf( '<input type="hidden" name="product_ids[]" value="%d">', (int) $product_id );
		}

		submit_button(
			sprintf(
				/* translators: %d: number of products */
				_n(
					'Utwórz ofertę roboczą dla %d produktu',
					'Utwórz oferty robocze dla %d produktów',
					count( $listable ),
					'inpost-vonhalsky'
				),
				count( $listable )
			),
			'primary',
			'submit',
			false
		);

		printf(
			' <a href="%s" class="button">%s</a>',
			esc_url( admin_url( 'edit.php?post_type=product' ) ),
			esc_html__( 'Anuluj', 'inpost-vonhalsky' )
		);

		echo '<p class="description">'
			. esc_html__( 'Oferty powstaną jako robocze — nic nie zostanie wysłane do InPost, dopóki nie oznaczysz ich jako gotowe.', 'inpost-vonhalsky' )
			. '</p>';

		echo '</form>';
	}
}
