<?php
/**
 * WP-CLI: refresh the organization list from InPost.
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Cli;

use Inpost\VonHalsky\Organization\OrganizationService;

defined( 'ABSPATH' ) || exit;

/**
 * The simplest command in the suite: OrganizationService::sync_all() is a single synchronous call with no
 * run/status row and no scheduled job of its own (organizations are otherwise only refreshed manually, from
 * the settings screen, or via the self-heal in OrganizationService::active()) — so there is nothing here to
 * poll or resume.
 */
final class SyncOrganizationsCommand {

	/**
	 * Constructor.
	 *
	 * @param OrganizationService $organizations Organization service.
	 */
	public function __construct( private OrganizationService $organizations ) {}

	/**
	 * Refresh the organization list from InPost.
	 *
	 * ## EXAMPLES
	 *
	 *     wp inpost-vh sync-organizations
	 *
	 * @param array<int, string>   $args       Positional args (none accepted).
	 * @param array<string, mixed> $assoc_args Named args (none accepted).
	 */
	public function __invoke( array $args, array $assoc_args ): void {
		// Without an OPTIONS section WP-CLI passes any flag through; an unknown one must not look accepted.
		if ( 0 < count( $args ) || 0 < count( $assoc_args ) ) {
			\WP_CLI::error( 'The sync-organizations command does not accept positional arguments or options.' );
		}

		$count = $this->organizations->sync_all();

		if ( false === $count ) {
			\WP_CLI::error( 'Organization sync could not store the API response; inspect the WooCommerce log.' );

			return;
		}

		\WP_CLI::success( sprintf( '%d organization(s) known after sync.', $count ) );
	}
}
