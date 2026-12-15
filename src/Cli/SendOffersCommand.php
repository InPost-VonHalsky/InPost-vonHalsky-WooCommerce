<?php
/**
 * WP-CLI: send many offers to InPost, or preview whether they would validate.
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Cli;

use Inpost\VonHalsky\Offer\OfferRepository;
use Inpost\VonHalsky\Offer\OfferValidationPreview;
use Inpost\VonHalsky\Offer\SendOfferService;

defined( 'ABSPATH' ) || exit;

/**
 * Calls SendOfferService::send_many() directly rather than going through OfferActions/Admin\Post\OfferActions
 * — that class's only bulk path queues work through Action Scheduler in batches of 10, which is correct for
 * a web request (nothing should block the admin on forty API calls) but wrong here: a CLI command should
 * block and report real counts in one sitting, exactly as AttributeSyncCommand already drives its own work
 * synchronously instead of waiting on WP-Cron ticks.
 *
 * Requires an explicit selector (--ids/--category/--status/--all) rather than defaulting to "everything" —
 * there is no confirmation dialog behind a CLI invocation the way there is behind the admin's bulk-action
 * dropdown, so silently targeting every offer on a bare invocation would be a footgun. A real (non-dry-run)
 * send additionally requires --yes, since this is a real, potentially large, financially-relevant
 * marketplace action.
 */
final class SendOffersCommand {

	/**
	 * Constructor.
	 *
	 * @param SendOfferService       $sender  Sender.
	 * @param OfferRepository        $offers  Offer repository.
	 * @param OfferValidationPreview $preview Dry-run validation.
	 */
	public function __construct(
		private SendOfferService $sender,
		private OfferRepository $offers,
		private OfferValidationPreview $preview
	) {}

	/**
	 * Send many offers, or preview whether they would send cleanly.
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
	 * : Limit to offers with this status (e.g. DRAFT, SENT, CLOSED). DRAFT selects ready local offers not
	 *   yet sent; offers with the local is_draft flag remain excluded.
	 *
	 * [--all]
	 * : Target every non-draft offer. Combine with --category/--status to narrow it; at least one of
	 * --ids, --category, --status or --all is required.
	 *
	 * [--dry-run]
	 * : Validate only — print which offers would block or warn on submission, never send anything.
	 *
	 * [--yes]
	 * : Skip the confirmation prompt before a real (non-dry-run) send.
	 *
	 * ## EXAMPLES
	 *
	 *     wp inpost-vh send-offers --status=DRAFT --dry-run
	 *     wp inpost-vh send-offers --category=1234 --yes
	 *     wp inpost-vh send-offers --ids=12,13,14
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

		if ( ! empty( $assoc_args['dry-run'] ) ) {
			$this->dry_run( $offer_ids );

			return;
		}

		\WP_CLI::confirm( sprintf( 'Send %d offer(s) to InPost now?', count( $offer_ids ) ), $assoc_args );

		$result = $this->sender->send_many( $offer_ids );

		foreach ( $result['results'] as $offer_id => $one ) {
			if ( ! $one['sent'] ) {
				\WP_CLI::log( sprintf( '#%d: %s', $offer_id, (string) $one['message'] ) );
			}
		}

		\WP_CLI::log( sprintf( 'sent=%d failed=%d', $result['sent'], $result['failed'] ) );

		if ( $result['failed'] > 0 ) {
			\WP_CLI::error( sprintf( '%d of %d offers failed to send.', $result['failed'], count( $offer_ids ) ) );

			return;
		}

		\WP_CLI::success( sprintf( 'Sent %d offer(s).', $result['sent'] ) );
	}

	/**
	 * Validate every matched offer without sending.
	 *
	 * @param int[] $offer_ids Offer ids.
	 */
	private function dry_run( array $offer_ids ): void {
		$blocked = 0;

		foreach ( $offer_ids as $offer_id ) {
			$result = $this->preview->preview( $offer_id );

			if ( ! $result['found'] ) {
				\WP_CLI::log( sprintf( '#%d: not found', $offer_id ) );

				continue;
			}

			if ( $result['can_submit'] ) {
				\WP_CLI::log( sprintf( '#%d: OK', $offer_id ) );

				continue;
			}

			++$blocked;

			\WP_CLI::log( sprintf( '#%d: BLOCKED (%d issue(s))', $offer_id, count( $result['blocking'] ) ) );
		}

		$total = count( $offer_ids );

		if ( $blocked > 0 ) {
			\WP_CLI::error( sprintf( '%d of %d offer(s) have blocking issues.', $blocked, $total ) );

			return;
		}

		\WP_CLI::success( sprintf( 'All %d offer(s) would send cleanly.', $total ) );
	}
}
