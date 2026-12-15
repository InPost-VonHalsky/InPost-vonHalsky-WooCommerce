<?php
/**
 * Activation.
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Db;

use Inpost\VonHalsky\Support\Security;

defined( 'ABSPATH' ) || exit;

/**
 * Runs on plugin activation.
 *
 * Deliberately does NOT schedule Action Scheduler jobs: activation runs before `init`, and AS
 * requires its own tables plus a loaded WooCommerce. Scheduling is reconciled on `init` by
 * Scheduler::sync_all(), which is idempotent, so activation only has to make sure the flag is set.
 */
final class Activator {

	/**
	 * Option set on activation and consumed on the next init.
	 */
	public const NEEDS_SETUP_OPTION = 'inpost_vh_needs_setup';

	/**
	 * Activate.
	 */
	public static function activate(): void {
		Schema::install();
		SchemaInspector::refresh_engine();
		Security::add_caps();

		if ( '' === (string) get_option( Schema::VERSION_OPTION, '' ) ) {
			update_option( Schema::VERSION_OPTION, INPOST_VH_DB_VERSION, false );
		}

		// Consumed by Plugin::boot() on the next request, which then reconciles the schedule and
		// clears the flag. Keeps activation fast and free of AS dependencies.
		update_option( self::NEEDS_SETUP_OPTION, '1', false );
	}
}
