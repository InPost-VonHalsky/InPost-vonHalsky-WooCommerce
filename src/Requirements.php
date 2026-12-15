<?php
/**
 * Dependency and environment checks.
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky;

defined( 'ABSPATH' ) || exit;

/**
 * Verifies the plugin can run, and explains itself when it cannot.
 *
 * Never fatals: a missing dependency produces an admin notice and a quiet bail, because a white
 * screen on a live shop is a worse outcome than a disabled integration.
 */
final class Requirements {

	/**
	 * Collected failure messages.
	 *
	 * @var string[]
	 */
	private array $failures = array();

	/**
	 * Run all checks.
	 *
	 * @return bool True when the plugin may boot.
	 */
	public function check(): bool {
		$this->failures = array();

		$this->check_php();
		$this->check_wp();
		$this->check_woocommerce();
		$this->check_action_scheduler();
		$this->check_extensions();

		return array() === $this->failures;
	}

	/**
	 * Failure messages from the last check().
	 *
	 * @return string[]
	 */
	public function failures(): array {
		return $this->failures;
	}

	/**
	 * Render the failures as an admin notice.
	 */
	public function render_notice(): void {
		if ( array() === $this->failures || ! current_user_can( 'activate_plugins' ) ) {
			return;
		}

		echo '<div class="notice notice-error"><p><strong>';
		echo esc_html__( 'InPost VonHalsky nie może zostać uruchomiony:', 'inpost-vonhalsky' );
		echo '</strong></p><ul style="list-style:disc;margin-left:2em">';
		foreach ( $this->failures as $failure ) {
			echo '<li>' . esc_html( $failure ) . '</li>';
		}
		echo '</ul></div>';
	}

	/**
	 * PHP version.
	 */
	private function check_php(): void {
		if ( version_compare( PHP_VERSION, INPOST_VH_MIN_PHP, '<' ) ) {
			$this->failures[] = sprintf(
				/* translators: 1: required PHP version, 2: current PHP version */
				__( 'Wymagany PHP %1$s lub nowszy (obecnie %2$s).', 'inpost-vonhalsky' ),
				INPOST_VH_MIN_PHP,
				PHP_VERSION
			);
		}
	}

	/**
	 * WordPress version.
	 */
	private function check_wp(): void {
		global $wp_version;

		if ( isset( $wp_version ) && version_compare( $wp_version, INPOST_VH_MIN_WP, '<' ) ) {
			$this->failures[] = sprintf(
				/* translators: 1: required WordPress version, 2: current WordPress version */
				__( 'Wymagany WordPress %1$s lub nowszy (obecnie %2$s).', 'inpost-vonhalsky' ),
				INPOST_VH_MIN_WP,
				$wp_version
			);
		}
	}

	/**
	 * WooCommerce presence and version.
	 */
	private function check_woocommerce(): void {
		if ( ! class_exists( 'WooCommerce' ) ) {
			$this->failures[] = __( 'Wtyczka WooCommerce musi być zainstalowana i aktywna.', 'inpost-vonhalsky' );
			return;
		}

		if ( defined( 'WC_VERSION' ) && version_compare( WC_VERSION, INPOST_VH_MIN_WC, '<' ) ) {
			$this->failures[] = sprintf(
				/* translators: 1: required WooCommerce version, 2: current WooCommerce version */
				__( 'Wymagane WooCommerce %1$s lub nowsze (obecnie %2$s).', 'inpost-vonhalsky' ),
				INPOST_VH_MIN_WC,
				WC_VERSION
			);
		}
	}

	/**
	 * Action Scheduler.
	 *
	 * Consumed from WooCommerce rather than bundled-and-prefixed; see scoper.inc.php for why.
	 * If it is genuinely absent something is very wrong with the WooCommerce install, so say so
	 * rather than silently degrading to WP-Cron.
	 */
	private function check_action_scheduler(): void {
		if ( ! function_exists( 'as_schedule_recurring_action' ) ) {
			$this->failures[] = __(
				'Action Scheduler jest niedostępny. Zwykle dostarcza go WooCommerce — sprawdź poprawność instalacji WooCommerce.',
				'inpost-vonhalsky'
			);
		}
	}

	/**
	 * PHP extensions.
	 *
	 * OpenSSL is required by Config\Secrets. Sodium is preferred but optional — Secrets falls back to
	 * openssl AES-256-GCM, so it is not listed as a hard requirement.
	 */
	private function check_extensions(): void {
		foreach ( array( 'curl', 'json', 'mbstring', 'openssl' ) as $extension ) {
			if ( ! extension_loaded( $extension ) ) {
				$this->failures[] = sprintf(
					/* translators: %s: PHP extension name */
					__( 'Wymagane rozszerzenie PHP: %s.', 'inpost-vonhalsky' ),
					$extension
				);
			}
		}
	}
}
