<?php
/**
 * WP-CLI: integration health checks and diagnostics.
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Cli;

use Inpost\VonHalsky\Config\Settings;
use Inpost\VonHalsky\Events\EventCursor;
use Inpost\VonHalsky\Scheduler\Scheduler;
use Inpost\VonHalsky\Sync\SyncRunRepository;
use Inpost\VonHalsky\Support\Health;

defined( 'ABSPATH' ) || exit;

/**
 * One command rather than separate "status" and "diagnose" commands: Health::checks() is already the
 * single source of truth Admin\Screen\StatusScreen renders from (its own docblock says as much — it exists
 * so the admin screen, this command and WooCommerce's Site Health panel can all present the same
 * findings), and --verbose gives the deeper detail a "diagnose" command would otherwise duplicate.
 */
final class StatusCommand {

	/**
	 * Constructor.
	 *
	 * @param Health            $health   Diagnostics.
	 * @param EventCursor       $cursors  Event cursor storage.
	 * @param SyncRunRepository $runs     Sync run bookkeeping.
	 * @param Scheduler         $scheduler Scheduler.
	 * @param Settings          $settings Settings.
	 */
	public function __construct(
		private Health $health,
		private EventCursor $cursors,
		private SyncRunRepository $runs,
		private Scheduler $scheduler,
		private Settings $settings
	) {}

	/**
	 * Print integration health checks.
	 *
	 * ## OPTIONS
	 *
	 * [--probe]
	 * : Also make a live API call to verify connectivity, not just token validity.
	 *
	 * [--verbose]
	 * : Also print event-cursor state, recent sync runs, and Action Scheduler queue counts.
	 *
	 * [--format=<format>]
	 * : Render as table, json, csv or yaml.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 *   - csv
	 *   - yaml
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp inpost-vh status
	 *     wp inpost-vh status --probe --verbose --format=json
	 *
	 * @param array<int, string>   $args       Positional args (unused).
	 * @param array<string, mixed> $assoc_args Named args.
	 */
	public function __invoke( array $args, array $assoc_args ): void {
		$probe  = ! empty( $assoc_args['probe'] );
		$format = isset( $assoc_args['format'] ) ? (string) $assoc_args['format'] : 'table';

		$checks = $this->health->checks( $probe );

		\WP_CLI\Utils\format_items( $format, $checks, array( 'id', 'label', 'status', 'message', 'detail' ) );

		if ( ! empty( $assoc_args['verbose'] ) ) {
			$this->print_verbose( $format );
		}

		$worst = $this->health->worst( $checks );

		if ( Health::ERROR === $worst ) {
			\WP_CLI::error( 'Integration is not ready — see the errors above.' );

			return;
		}

		if ( Health::WARNING === $worst ) {
			\WP_CLI::success( 'Integration is usable; see warnings above.' );

			return;
		}

		\WP_CLI::success( 'Integration is ready.' );
	}

	/**
	 * Print event-cursor state, recent sync runs, and queue counts.
	 *
	 * @param string $format Output format.
	 */
	private function print_verbose( string $format ): void {
		$organization_id = $this->settings->organization_id();
		$language        = $this->settings->api_language();

		\WP_CLI::log( '' );
		\WP_CLI::log( 'Event cursors:' );

		$cursors = array_map(
			function ( array $row ) use ( $organization_id, $language ): array {
				return array(
					'stream'        => (string) $row['stream'],
					'state'         => (string) $row['state'],
					'catching_up'   => $this->cursors->is_catching_up( (string) $row['stream'], $organization_id, $language ) ? 'yes' : 'no',
					'last_event_id' => (string) ( $row['last_event_id'] ?? '' ),
					'last_run_at'   => (string) ( $row['last_run_at'] ?? '' ),
					'last_error'    => (string) ( $row['last_error'] ?? '' ),
				);
			},
			$this->cursors->all()
		);

		\WP_CLI\Utils\format_items( $format, $cursors, array( 'stream', 'state', 'catching_up', 'last_event_id', 'last_run_at', 'last_error' ) );

		\WP_CLI::log( '' );
		\WP_CLI::log( 'Recent sync runs:' );

		$runs = array_map(
			static function ( array $row ): array {
				return array(
					'run_id'    => (string) $row['run_id'],
					'type'      => (string) $row['type'],
					'status'    => (string) $row['status'],
					'processed' => (string) $row['processed'],
					'errors'    => (string) $row['errors'],
					'message'   => (string) ( $row['message'] ?? '' ),
				);
			},
			$this->runs->recent( null, 12 )
		);

		\WP_CLI\Utils\format_items( $format, $runs, array( 'run_id', 'type', 'status', 'processed', 'errors', 'message' ) );

		\WP_CLI::log( '' );
		\WP_CLI::log( sprintf( 'Action Scheduler queue: %s', wp_json_encode( $this->scheduler->counts() ) ) );
	}
}
