<?php
/**
 * Status and diagnostics screen (F18).
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Admin\Screen;

use Inpost\VonHalsky\Admin\Menu;
use Inpost\VonHalsky\Scheduler\Scheduler;
use Inpost\VonHalsky\Support\Health;
use Inpost\VonHalsky\Support\Security;
use Inpost\VonHalsky\Sync\SyncRunRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Shows what the integration thinks of itself, and lets the merchant start a sync.
 *
 * The screen a support request should start from: every check Health performs, the recent sync history, the
 * queue depth, and the manual triggers — all without shell access.
 */
final class StatusScreen {

	/**
	 * Constructor.
	 *
	 * @param Health            $health    Diagnostics.
	 * @param SyncRunRepository $runs      Sync runs.
	 * @param Scheduler         $scheduler Scheduler.
	 */
	public function __construct(
		private Health $health,
		private SyncRunRepository $runs,
		private Scheduler $scheduler
	) {}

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
			'slug'       => Menu::PAGE_STATUS,
			'title'      => __( 'Status integracji InPost', 'inpost-vonhalsky' ),
			'menu_title' => __( 'Status', 'inpost-vonhalsky' ),
			'capability' => Security::CAP,
			'callback'   => array( $this, 'render' ),
			'order'      => 95,
		);

		return $pages;
	}

	/**
	 * Render.
	 */
	public function render(): void {
		Security::require_cap();

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only toggle for whether to make a live API call.
		$probe = isset( $_GET['probe'] ) && '1' === sanitize_text_field( wp_unslash( (string) $_GET['probe'] ) );

		$checks = $this->health->checks( $probe );
		$worst  = $this->health->worst( $checks );

		echo '<div class="wrap inpost-vh-status">';
		echo '<h1>' . esc_html__( 'InPost — status integracji', 'inpost-vonhalsky' ) . '</h1>';

		$this->render_summary( $worst );
		$this->render_actions( $probe );
		$this->render_checks( $checks );
		$this->render_runs();

		echo '</div>';
	}

	/**
	 * Overall verdict.
	 *
	 * @param string $worst Worst severity found.
	 */
	private function render_summary( string $worst ): void {
		$class = match ( $worst ) {
			Health::ERROR   => 'notice-error',
			Health::WARNING => 'notice-warning',
			default         => 'notice-success',
		};

		$message = match ( $worst ) {
			Health::ERROR   => __( 'Integracja nie jest gotowa — poniżej znajdziesz błędy do usunięcia.', 'inpost-vonhalsky' ),
			Health::WARNING => __( 'Integracja działa, ale są rzeczy warte uwagi.', 'inpost-vonhalsky' ),
			default         => __( 'Integracja jest gotowa do pracy.', 'inpost-vonhalsky' ),
		};

		printf(
			'<div class="notice %s inline"><p><strong>%s</strong></p></div>',
			esc_attr( $class ),
			esc_html( $message )
		);
	}

	/**
	 * Manual triggers.
	 *
	 * @param bool $probe Whether the live probe is currently on.
	 */
	private function render_actions( bool $probe ): void {
		$categories_run = $this->runs->current( SyncRunRepository::TYPE_CATEGORIES );
		$attributes_run = $this->runs->current( SyncRunRepository::TYPE_ATTRIBUTES );

		echo '<p>';

		if ( null === $categories_run ) {
			printf(
				'<a href="%s" class="button button-primary">%s</a> ',
				esc_url(
					wp_nonce_url(
						admin_url( 'admin-post.php?action=inpost_vh_sync_categories_now' ),
						'inpost_vh_sync_categories_now'
					)
				),
				esc_html__( 'Synchronizuj kategorie', 'inpost-vonhalsky' )
			);
		} else {
			printf(
				'<a href="%s" class="button">%s</a> ',
				esc_url(
					wp_nonce_url(
						admin_url( 'admin-post.php?action=inpost_vh_cancel_run&run=' . (int) $categories_run['run_id'] ),
						'inpost_vh_cancel_run'
					)
				),
				esc_html__( 'Anuluj synchronizację kategorii', 'inpost-vonhalsky' )
			);
		}

		if ( null === $attributes_run ) {
			printf(
				'<a href="%s" class="button">%s</a> ',
				esc_url(
					wp_nonce_url(
						admin_url( 'admin-post.php?action=inpost_vh_sync_attributes_now' ),
						'inpost_vh_sync_attributes_now'
					)
				),
				esc_html__( 'Synchronizuj atrybuty', 'inpost-vonhalsky' )
			);
		} else {
			printf(
				'<a href="%s" class="button">%s</a> ',
				esc_url(
					wp_nonce_url(
						admin_url( 'admin-post.php?action=inpost_vh_cancel_run&run=' . (int) $attributes_run['run_id'] ),
						'inpost_vh_cancel_run'
					)
				),
				esc_html__( 'Anuluj synchronizację atrybutów', 'inpost-vonhalsky' )
			);
		}

		printf(
			'<a href="%s" class="button">%s</a>',
			esc_url( Menu::url( Menu::PAGE_STATUS, $probe ? array() : array( 'probe' => '1' ) ) ),
			esc_html(
				$probe
					? __( 'Odśwież bez odpytywania API', 'inpost-vonhalsky' )
					: __( 'Sprawdź łączność z API', 'inpost-vonhalsky' )
			)
		);

		echo '</p>';

		if ( null !== $categories_run || null !== $attributes_run ) {
			echo '<p class="description">'
				. esc_html__( 'Anulowanie działa na granicy partii — bieżąca partia dokończy pracę, kolejna nie wystartuje.', 'inpost-vonhalsky' )
				. '</p>';
		}
	}

	/**
	 * The check table.
	 *
	 * @param array<int, array<string, mixed>> $checks Checks.
	 */
	private function render_checks( array $checks ): void {
		echo '<h2>' . esc_html__( 'Kontrole', 'inpost-vonhalsky' ) . '</h2>';
		echo '<table class="widefat striped"><tbody>';

		foreach ( $checks as $check ) {
			$status = (string) ( $check['status'] ?? Health::OK );

			$pill = match ( $status ) {
				Health::ERROR   => 'error',
				Health::WARNING => 'warning',
				default         => 'ok',
			};

			$label = match ( $status ) {
				Health::ERROR   => __( 'Błąd', 'inpost-vonhalsky' ),
				Health::WARNING => __( 'Uwaga', 'inpost-vonhalsky' ),
				default         => __( 'OK', 'inpost-vonhalsky' ),
			};

			echo '<tr>';
			printf( '<td style="width:34%%"><strong>%s</strong></td>', esc_html( (string) $check['label'] ) );
			printf(
				'<td style="width:8%%"><span class="inpost-vh-pill inpost-vh-pill--%s">%s</span></td>',
				esc_attr( $pill ),
				esc_html( $label )
			);
			echo '<td>' . esc_html( (string) $check['message'] );

			if ( '' !== (string) ( $check['detail'] ?? '' ) ) {
				echo '<br><span class="description">' . esc_html( (string) $check['detail'] ) . '</span>';
			}

			echo '</td></tr>';
		}

		echo '</tbody></table>';
	}

	/**
	 * Recent sync history.
	 */
	private function render_runs(): void {
		$runs = $this->runs->recent( null, 12 );

		echo '<h2>' . esc_html__( 'Ostatnie synchronizacje', 'inpost-vonhalsky' ) . '</h2>';

		if ( array() === $runs ) {
			echo '<p class="description">' . esc_html__( 'Brak zapisanych przebiegów.', 'inpost-vonhalsky' ) . '</p>';

			return;
		}

		echo '<table class="widefat striped"><thead><tr>';
		foreach (
			array(
				__( 'Typ', 'inpost-vonhalsky' ),
				__( 'Status', 'inpost-vonhalsky' ),
				__( 'Faza', 'inpost-vonhalsky' ),
				__( 'Przetworzono', 'inpost-vonhalsky' ),
				__( 'Błędy', 'inpost-vonhalsky' ),
				__( 'Start', 'inpost-vonhalsky' ),
				__( 'Czas', 'inpost-vonhalsky' ),
				__( 'Komunikat', 'inpost-vonhalsky' ),
			) as $heading
		) {
			echo '<th>' . esc_html( $heading ) . '</th>';
		}
		echo '</tr></thead><tbody>';

		foreach ( $runs as $run ) {
			$status = (string) $run['status'];

			$pill = match ( $status ) {
				SyncRunRepository::STATUS_COMPLETED => 'ok',
				SyncRunRepository::STATUS_FAILED    => 'error',
				SyncRunRepository::STATUS_RUNNING   => 'pending',
				default                             => 'warning',
			};

			$started  = (string) $run['started_at'];
			$finished = (string) $run['finished_at'];

			$duration = '';
			if ( '' !== $started && '' !== $finished ) {
				$seconds  = max( 0, strtotime( $finished . ' UTC' ) - strtotime( $started . ' UTC' ) );
				$duration = sprintf(
					/* translators: %d: seconds */
					_n( '%d sekunda', '%d sekund', $seconds, 'inpost-vonhalsky' ),
					$seconds
				);
			}

			echo '<tr>';
			echo '<td>' . esc_html( (string) $run['type'] ) . '</td>';
			printf(
				'<td><span class="inpost-vh-pill inpost-vh-pill--%s">%s</span></td>',
				esc_attr( $pill ),
				esc_html( $status )
			);
			echo '<td>' . esc_html( (string) $run['phase'] ) . '</td>';
			echo '<td>' . esc_html( number_format_i18n( (int) $run['processed'] ) ) . '</td>';
			echo '<td>' . esc_html( number_format_i18n( (int) $run['errors'] ) ) . '</td>';
			echo '<td>' . esc_html( $started ) . '</td>';
			echo '<td>' . esc_html( $duration ) . '</td>';
			echo '<td>' . esc_html( (string) ( $run['message'] ?? '' ) ) . '</td>';
			echo '</tr>';
		}

		echo '</tbody></table>';

		$counts = $this->scheduler->counts();
		// Plain variables for _n(): wp i18n make-pot skipped the calls whose count was a cast expression.
		$pending     = (int) ( $counts['pending'] ?? 0 );
		$in_progress = (int) ( $counts['in-progress'] ?? 0 );
		$failed      = (int) ( $counts['failed'] ?? 0 );

		printf(
			'<p class="description">%s</p>',
			esc_html(
				sprintf(
					/* translators: 1: pending actions, 2: in-progress actions, 3: failed actions */
					__( 'Kolejka Action Scheduler: %1$s, %2$s, %3$s', 'inpost-vonhalsky' ),
					/* translators: %d: number of pending actions */
					sprintf( _n( '%d oczekująca akcja', '%d oczekujących akcji', $pending, 'inpost-vonhalsky' ), $pending ),
					/* translators: %d: number of running actions */
					sprintf( _n( '%d akcja w toku', '%d akcji w toku', $in_progress, 'inpost-vonhalsky' ), $in_progress ),
					/* translators: %d: number of failed actions */
					sprintf( _n( '%d nieudana akcja', '%d nieudanych akcji', $failed, 'inpost-vonhalsky' ), $failed )
				)
			)
		);
	}
}
