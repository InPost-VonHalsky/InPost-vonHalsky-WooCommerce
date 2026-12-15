<?php
/**
 * WP-CLI: one bounded pass of marketplace order fetch and import.
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Cli;

use Inpost\VonHalsky\Orders\OrderSyncService;

defined( 'ABSPATH' ) || exit;

/**
 * Unlike the category/attribute sync, OrderSyncService::sync() already loops internally to completion in
 * one blocking call (bounded by its own MAX_BATCHES) — there is no run/status row to poll, so this command
 * has no restart/resume logic to mirror.
 *
 * Deliberately does not also drain the order-event stream: `sync-events --stream=order` is the companion
 * command for order-status catch-up, registered and scheduled independently of this one. Folding it in
 * here would give this command a meaning with no production analogue (nothing chains the two jobs
 * together) and risks double-processing when an operator runs both.
 */
final class SyncOrdersCommand {

	/**
	 * Constructor.
	 *
	 * @param OrderSyncService $orders Order sync service.
	 */
	public function __construct( private OrderSyncService $orders ) {}

	/**
	 * Fetch and import marketplace orders.
	 *
	 * ## OPTIONS
	 *
	 * [--dry-run]
	 * : Fetch the orders and report what a real run would import, without storing or importing anything.
	 *
	 * ## EXAMPLES
	 *
	 *     wp inpost-vh sync-orders
	 *     wp inpost-vh sync-orders --dry-run
	 *
	 * @param array<int, string>   $args       Positional args.
	 * @param array<string, mixed> $assoc_args Named args.
	 */
	public function __invoke( array $args, array $assoc_args ): void {
		// WP-CLI validates the synopsis, but this guard also covers direct calls: an option the command does not
		// know must never fall through to a real import (it used to, for --dry-run).
		if ( 0 < count( $args ) || array() !== array_diff( array_keys( $assoc_args ), array( 'dry-run' ) ) ) {
			\WP_CLI::error( 'The sync-orders command accepts only the --dry-run option.' );
		}

		set_time_limit( 0 );

		if ( ! empty( $assoc_args['dry-run'] ) ) {
			$preview = $this->orders->preview();

			if ( $preview['job_disabled'] ) {
				\WP_CLI::warning( 'The order sync job is disabled in Settings → Schedules; a real run would fetch and import nothing.' );
			}

			\WP_CLI::log(
				sprintf(
					'fetched=%d batches=%d new=%d already_imported=%d would_import=%d not_importable=%d',
					$preview['fetched'],
					$preview['batches'],
					$preview['new'],
					$preview['already_imported'],
					$preview['would_import'],
					$preview['not_importable']
				)
			);
			\WP_CLI::success( 'Dry run: nothing was stored or imported.' );

			return;
		}

		$result = $this->orders->sync();

		\WP_CLI::log(
			sprintf(
				'fetched=%d stored=%d failed_to_store=%d imported=%d batches=%d',
				$result['fetched'],
				$result['stored'],
				$result['failed_to_store'],
				$result['imported'],
				$result['batches']
			)
		);

		if ( 0 === $result['batches'] && 0 === $result['fetched'] ) {
			\WP_CLI::warning( 'Nothing was fetched — check "wp inpost-vh status" for whether the integration is configured and enabled.' );
		}

		\WP_CLI::success(
			sprintf(
				'Order sync finished (%d fetched, %d imported). Run "wp inpost-vh sync-events --stream=order" to also catch up on order-status events.',
				$result['fetched'],
				$result['imported']
			)
		);
	}
}
