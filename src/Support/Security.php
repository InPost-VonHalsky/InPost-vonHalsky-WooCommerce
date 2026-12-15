<?php
/**
 * Capabilities and request verification.
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Support;

defined( 'ABSPATH' ) || exit;

/**
 * The single gate for every privileged action.
 *
 * A dedicated capability rather than plain manage_woocommerce: the settings screen holds an OAuth2
 * client secret and can disconnect a live marketplace integration. A real requirement is being able
 * to withhold that from a shop manager while leaving the rest of WooCommerce alone, and a custom
 * capability is the only way a role plugin can express it. There is deliberately no
 * manage_woocommerce fallback, which would defeat the point.
 */
final class Security {

	public const CAP = 'manage_inpost_vonhalsky';

	/**
	 * Nonce action for all AJAX endpoints.
	 */
	public const AJAX_NONCE = 'inpost_vh_ajax';

	/**
	 * Roles that receive the capability, identified by an existing capability they hold.
	 */
	private const SEED_CAP = 'manage_woocommerce';

	/**
	 * Whether the current user may use the integration at all.
	 */
	public static function can(): bool {
		return current_user_can( self::CAP );
	}

	/**
	 * Whether the current user holds a specific sub-capability.
	 *
	 * Sub-capabilities (offer send/close/reopen/delete etc.) are modelled as distinct capabilities so
	 * they can be delegated, but they all imply the base capability.
	 *
	 * @param string $capability Capability name.
	 */
	public static function can_do( string $capability ): bool {
		return current_user_can( $capability ) || current_user_can( self::CAP );
	}

	/**
	 * Abort unless the current user may act.
	 *
	 * @param string|null $capability Optional specific capability.
	 */
	public static function require_cap( ?string $capability = null ): void {
		$allowed = null === $capability ? self::can() : self::can_do( $capability );

		if ( ! $allowed ) {
			wp_die(
				esc_html__( 'Nie masz uprawnień do wykonania tej operacji.', 'inpost-vonhalsky' ),
				esc_html__( 'Brak uprawnień', 'inpost-vonhalsky' ),
				array( 'response' => 403 )
			);
		}
	}

	/**
	 * Verify an admin-post/form nonce, dying on failure.
	 *
	 * @param string $action Nonce action.
	 * @param string $field  Request field holding the nonce.
	 */
	public static function verify_nonce( string $action, string $field = '_wpnonce' ): void {
		check_admin_referer( $action, $field );
	}

	/**
	 * Verify an AJAX nonce, dying on failure.
	 *
	 * @param string $field Request field holding the nonce.
	 */
	public static function verify_ajax_nonce( string $field = 'nonce' ): void {
		check_ajax_referer( self::AJAX_NONCE, $field );
	}

	/**
	 * Render a nonce field.
	 *
	 * @param string $action Nonce action.
	 */
	public static function nonce_field( string $action ): void {
		wp_nonce_field( $action );
	}

	/**
	 * Add a nonce to a URL.
	 *
	 * @param string $url    URL.
	 * @param string $action Nonce action.
	 */
	public static function nonce_url( string $url, string $action ): string {
		return wp_nonce_url( $url, $action );
	}

	/**
	 * A fresh AJAX nonce, for wp_localize_script.
	 */
	public static function ajax_nonce(): string {
		return wp_create_nonce( self::AJAX_NONCE );
	}

	/**
	 * Every capability the plugin defines.
	 *
	 * @return array<string, string> Capability => human label.
	 */
	public static function all_caps(): array {
		return array(
			self::CAP                  => __( 'Zarządzanie integracją InPost', 'inpost-vonhalsky' ),
			'inpost_vh_manage_mapping' => __( 'Mapowanie kategorii i atrybutów', 'inpost-vonhalsky' ),
			'inpost_vh_edit_offer'     => __( 'Edycja ofert', 'inpost-vonhalsky' ),
			'inpost_vh_send_offer'     => __( 'Wysyłanie ofert do InPost', 'inpost-vonhalsky' ),
			'inpost_vh_close_offer'    => __( 'Zamykanie ofert', 'inpost-vonhalsky' ),
			'inpost_vh_reopen_offer'   => __( 'Wznawianie ofert', 'inpost-vonhalsky' ),
			'inpost_vh_delete_offer'   => __( 'Usuwanie ofert', 'inpost-vonhalsky' ),
			'inpost_vh_create_draft'   => __( 'Masowe tworzenie ofert roboczych', 'inpost-vonhalsky' ),
			'inpost_vh_manage_orders'  => __( 'Zarządzanie zamówieniami InPost', 'inpost-vonhalsky' ),
		);
	}

	/**
	 * Grant every capability to roles that already manage WooCommerce.
	 *
	 * Called on activation AND from the upgrader, so a role added later still receives them.
	 */
	public static function add_caps(): void {
		$roles = wp_roles();
		if ( ! $roles instanceof \WP_Roles ) {
			return;
		}

		foreach ( $roles->role_objects as $role ) {
			if ( ! $role instanceof \WP_Role ) {
				continue;
			}
			// Administrators may not have manage_woocommerce before WooCommerce installs, so include
			// them explicitly.
			if ( ! $role->has_cap( self::SEED_CAP ) && ! $role->has_cap( 'manage_options' ) ) {
				continue;
			}
			foreach ( array_keys( self::all_caps() ) as $capability ) {
				if ( ! $role->has_cap( $capability ) ) {
					$role->add_cap( $capability );
				}
			}
		}
	}

	/**
	 * Remove every capability. Only used by the uninstaller.
	 */
	public static function remove_caps(): void {
		$roles = wp_roles();
		if ( ! $roles instanceof \WP_Roles ) {
			return;
		}

		foreach ( $roles->role_objects as $role ) {
			if ( ! $role instanceof \WP_Role ) {
				continue;
			}
			foreach ( array_keys( self::all_caps() ) as $capability ) {
				$role->remove_cap( $capability );
			}
		}
	}
}
