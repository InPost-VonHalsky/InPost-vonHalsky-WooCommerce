<?php
/**
 * Manual sync triggers.
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Admin\Post;

use Inpost\VonHalsky\Admin\Menu;
use Inpost\VonHalsky\Support\AdminNotices;
use Inpost\VonHalsky\Support\Security;
use Inpost\VonHalsky\Sync\AttributeSyncService;
use Inpost\VonHalsky\Sync\CategorySyncService;
use Inpost\VonHalsky\Sync\SyncRunRepository;

defined( 'ABSPATH' ) || exit;

/**
 * "Sync now" and "cancel" from the status screen.
 *
 * These start or stop a run; they never do the work inline. A category import is thousands of API calls and
 * running it in the request that handled the button click would time out and leave a half-imported tree — the
 * failure mode that makes an integration feel unreliable. The handler enqueues and redirects; Action
 * Scheduler does the work.
 */
final class SyncActions {

	/**
	 * Constructor.
	 *
	 * @param CategorySyncService  $categories Category sync.
	 * @param AttributeSyncService $attributes Attribute sync.
	 * @param SyncRunRepository    $runs       Run bookkeeping.
	 */
	public function __construct(
		private CategorySyncService $categories,
		private AttributeSyncService $attributes,
		private SyncRunRepository $runs
	) {}

	/**
	 * Register the handlers.
	 */
	public function register(): void {
		add_action( 'admin_post_inpost_vh_sync_categories_now', array( $this, 'sync_categories' ) );
		add_action( 'admin_post_inpost_vh_sync_attributes_now', array( $this, 'sync_attributes' ) );
		add_action( 'admin_post_inpost_vh_cancel_run', array( $this, 'cancel_run' ) );
	}

	/**
	 * Start a category sync.
	 */
	public function sync_categories(): void {
		Security::require_cap();
		Security::verify_nonce( 'inpost_vh_sync_categories_now' );

		$run_id = $this->categories->start();

		if ( null === $run_id ) {
			AdminNotices::warning(
				__( 'Nie udało się rozpocząć synchronizacji kategorii — sprawdź konfigurację lub poczekaj na zakończenie bieżącego przebiegu.', 'inpost-vonhalsky' )
			);
		} else {
			AdminNotices::success(
				__( 'Synchronizacja kategorii rozpoczęta. Postęp pojawi się poniżej — pierwszy import może potrwać kilka minut.', 'inpost-vonhalsky' )
			);
		}

		$this->back();
	}

	/**
	 * Start an attribute sync.
	 */
	public function sync_attributes(): void {
		Security::require_cap();
		Security::verify_nonce( 'inpost_vh_sync_attributes_now' );

		$run_id = $this->attributes->start();

		if ( null === $run_id ) {
			AdminNotices::warning(
				__( 'Nie udało się rozpocząć synchronizacji atrybutów — sprawdź konfigurację lub poczekaj na zakończenie bieżącego przebiegu.', 'inpost-vonhalsky' )
			);
		} else {
			AdminNotices::success(
				__( 'Synchronizacja atrybutów rozpoczęta. To najdłuższe zadanie — jedno zapytanie na kategorię końcową.', 'inpost-vonhalsky' )
			);
		}

		$this->back();
	}

	/**
	 * Request cancellation of a run.
	 */
	public function cancel_run(): void {
		Security::require_cap();
		Security::verify_nonce( 'inpost_vh_cancel_run' );

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- nonce verified above.
		$run_id = isset( $_GET['run'] ) ? absint( wp_unslash( $_GET['run'] ) ) : 0;

		$run = $run_id > 0 ? $this->runs->find( $run_id ) : null;

		if ( null === $run ) {
			AdminNotices::error( __( 'Nie znaleziono wskazanego przebiegu.', 'inpost-vonhalsky' ) );

			$this->back();
		}

		if ( SyncRunRepository::STATUS_RUNNING !== $run['status'] ) {
			AdminNotices::info( __( 'Ten przebieg już się zakończył.', 'inpost-vonhalsky' ) );

			$this->back();
		}

		$this->runs->cancel( $run_id );

		AdminNotices::success(
			__( 'Anulowano. Bieżąca partia dokończy pracę, kolejna nie wystartuje.', 'inpost-vonhalsky' )
		);

		$this->back();
	}

	/**
	 * Return to the status screen and stop.
	 */
	private function back(): never {
		wp_safe_redirect( Menu::url( Menu::PAGE_STATUS ) );
		exit;
	}
}
