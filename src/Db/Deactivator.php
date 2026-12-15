<?php
/**
 * Deactivation.
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Db;

use Inpost\VonHalsky\Scheduler\Scheduler;

defined( 'ABSPATH' ) || exit;

/**
 * Runs on plugin deactivation.
 *
 * Removes scheduled work but never touches data: deactivation is routinely used for debugging, and a
 * plugin that discards a merchant's category mappings when they toggle it off is indefensible. Data
 * removal is the uninstaller's job, and even there it is opt-in.
 */
final class Deactivator {

	/**
	 * Deactivate.
	 */
	public static function deactivate(): void {
		// One call clears every pending action in our group, including in-flight sync batches.
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( '', array(), Scheduler::GROUP );
		}

		// Forces a clean rebuild of the recurring actions on reactivation.
		delete_option( Scheduler::FINGERPRINT_OPTION );
		delete_option( Activator::NEEDS_SETUP_OPTION );
	}
}
