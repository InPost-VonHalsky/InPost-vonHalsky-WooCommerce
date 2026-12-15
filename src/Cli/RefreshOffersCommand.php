<?php
/**
 * WP-CLI: re-pull many offers' state from InPost.
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Cli;

use Inpost\VonHalsky\Offer\OfferRefresher;
use Inpost\VonHalsky\Offer\OfferRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Calls OfferRefresher::refresh_many() directly — there is no OfferActions bulk-refresh equivalent to
 * delegate to, unlike the send/close/reopen operations. A refresh has no "would this validate" concept, so
 * unlike SendOffersCommand this command takes no --dry-run.
 */
final class RefreshOffersCommand {

	/**
	 * Constructor.
	 *
	 * @param OfferRefresher  $refresher Refresher.
	 * @param OfferRepository $offers    Offer repository.
	 */
	public function __construct(
		private OfferRefresher $refresher,
		private OfferRepository $offers
	) {}

	/**
	 * Re-pull many offers' state from InPost.
	 *
	 * ## OPTIONS
	 *
	 * [--ids=<ids>]
	 * : Comma-separated offer ids.
	 *
	 * [--category=<inpost_category_id>]
	 * : Limit to offers mapped to this InPost category id.
	 *
	 * [--status=<status>]
	 * : Limit to offers with this status (e.g. SENT, CLOSED).
	 *
	 * [--all]
	 * : Target every non-draft offer. Combine with --category/--status to narrow it; at least one of
	 * --ids, --category, --status or --all is required.
	 *
	 * ## EXAMPLES
	 *
	 *     wp inpost-vh refresh-offers --ids=12,13,14
	 *     wp inpost-vh refresh-offers --status=SENT
	 *
	 * @param array<int, string>   $args       Positional args (unused).
	 * @param array<string, mixed> $assoc_args Named args.
	 */
	public function __invoke( array $args, array $assoc_args ): void {
		if ( ! isset( $assoc_args['ids'] ) && ! isset( $assoc_args['category'] ) && ! isset( $assoc_args['status'] ) && empty( $assoc_args['all'] ) ) {
			\WP_CLI::error( 'Refusing to target every offer implicitly — pass --ids, --category, --status, or --all.' );

			return;
		}

		$filters = array( 'exclude_draft' => true );

		if ( isset( $assoc_args['ids'] ) ) {
			$filters['ids'] = array_map( 'intval', array_filter( array_map( 'trim', explode( ',', (string) $assoc_args['ids'] ) ) ) );
		}

		if ( isset( $assoc_args['category'] ) ) {
			$filters['category'] = (string) $assoc_args['category'];
		}

		if ( isset( $assoc_args['status'] ) ) {
			$filters['status'] = (string) $assoc_args['status'];
		}

		$offer_ids = $this->offers->find_ids_by_filter( $filters );

		if ( array() === $offer_ids ) {
			\WP_CLI::success( 'No offers matched — nothing to do.' );

			return;
		}

		$result = $this->refresher->refresh_many( $offer_ids );

		\WP_CLI::log( sprintf( 'refreshed=%d failed=%d', $result['refreshed'], $result['failed'] ) );

		if ( $result['failed'] > 0 ) {
			\WP_CLI::error( sprintf( '%d of %d offers failed to refresh.', $result['failed'], count( $offer_ids ) ) );

			return;
		}

		\WP_CLI::success( sprintf( 'Refreshed %d offer(s).', $result['refreshed'] ) );
	}
}
