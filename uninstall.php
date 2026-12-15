<?php
/**
 * Uninstall routine.
 *
 * Runs only on explicit "Delete" from the plugins screen, never on deactivation.
 *
 * Data removal is OPT-IN. A marketplace integration accumulates category mappings, attribute
 * mappings and offer history that took real merchant effort to build and that cannot be recovered
 * from the API — an accidental delete-and-reinstall must not destroy it. Set the option
 * inpost_vh_delete_data_on_uninstall (or define INPOST_VH_DELETE_DATA_ON_UNINSTALL) to opt in.
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

require_once __DIR__ . '/inpost-vonhalsky.php';

/**
 * Remove options, capabilities and (optionally) tables for one site.
 */
$inpost_vh_uninstall_site = static function (): void {
	$delete_data = ( '1' === (string) get_option( 'inpost_vh_delete_data_on_uninstall', '' ) )
		|| ( defined( 'INPOST_VH_DELETE_DATA_ON_UNINSTALL' ) && constant( 'INPOST_VH_DELETE_DATA_ON_UNINSTALL' ) );

	// Scheduled work always goes: leaving actions behind that reference classes which no longer exist
	// produces a stream of fatal errors in the Action Scheduler queue.
	if ( function_exists( 'as_unschedule_all_actions' ) ) {
		as_unschedule_all_actions( '', array(), \Inpost\VonHalsky\Scheduler\Scheduler::GROUP );
	}

	\Inpost\VonHalsky\Support\Security::remove_caps();

	// Credentials always go, whether or not data is kept: leaving an encrypted client secret and a
	// refresh token in the database of a site that no longer has the plugin is indefensible.
	$always_delete = array(
		\Inpost\VonHalsky\Config\Settings::OPTION,
		\Inpost\VonHalsky\Scheduler\Scheduler::FINGERPRINT_OPTION,
		\Inpost\VonHalsky\Db\SchemaInspector::ENGINE_OPTION,
		\Inpost\VonHalsky\Db\Activator::NEEDS_SETUP_OPTION,
		'inpost_vh_access_token',
		'inpost_vh_access_token_expires_at',
		'inpost_vh_refresh_token',
		'inpost_vh_reauth_required',
	);

	foreach ( $always_delete as $option ) {
		delete_option( $option );
	}

	// Transients and locks.
	global $wpdb;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- bulk cleanup, no core API for prefix deletion.
	$wpdb->query(
		$wpdb->prepare(
			"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s",
			$wpdb->esc_like( '_transient_inpost_vh_' ) . '%',
			$wpdb->esc_like( '_transient_timeout_inpost_vh_' ) . '%',
			$wpdb->esc_like( 'inpost_vh_lock_' ) . '%'
		)
	);

	if ( ! $delete_data ) {
		return;
	}

	foreach (
		array(
			\Inpost\VonHalsky\Config\Settings::FIELD_MAP_OPTION,
			\Inpost\VonHalsky\Config\Settings::VALUE_MAP_OPTION,
			'inpost_vh_delete_data_on_uninstall',
		) as $option
	) {
		delete_option( $option );
	}

	\Inpost\VonHalsky\Db\Schema::drop_all();
};

if ( is_multisite() ) {
	// Multisite is out of scope as a supported scenario, but a network-wide delete must still clean up
	// every site it touched rather than orphaning 21 tables per blog.
	$inpost_vh_sites = get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	);

	foreach ( $inpost_vh_sites as $inpost_vh_site_id ) {
		switch_to_blog( (int) $inpost_vh_site_id );
		$inpost_vh_uninstall_site();
		restore_current_blog();
	}
} else {
	$inpost_vh_uninstall_site();
}
