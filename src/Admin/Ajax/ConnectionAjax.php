<?php
/**
 * Connection test endpoints.
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Admin\Ajax;

use Inpost\VonHalsky\Api\ApiConnectionValidator;
use Inpost\VonHalsky\Api\CategoriesService;
use Inpost\VonHalsky\Auth\ConnectionManager;
use Inpost\VonHalsky\Support\Security;

defined( 'ABSPATH' ) || exit;

/**
 * Two deliberately separate tests.
 *
 * "Test connection" only asks whether a usable access token can be obtained — that is what both source
 * modules do. But a check that never touches the API is a known source of false confidence: it reports
 * success while every actual call 403s because the account lacks a scope, or the organization is wrong,
 * or the API host is unreachable from this server.
 *
 * So there is a second button, "Test API", which performs the cheapest real authenticated read. Keeping
 * them separate means a failure tells you *which* half is broken.
 *
 * Neither response ever contains a token, not even a preview.
 */
final class ConnectionAjax {

	/**
	 * Constructor.
	 *
	 * @param ConnectionManager      $connection Connection manager.
	 * @param CategoriesService      $categories Categories service.
	 * @param ApiConnectionValidator $validator  Readiness checks.
	 */
	public function __construct(
		private ConnectionManager $connection,
		private CategoriesService $categories,
		private ApiConnectionValidator $validator
	) {}

	/**
	 * Register the endpoints.
	 */
	public function register(): void {
		add_action( 'wp_ajax_inpost_vh_test_connection', array( $this, 'test_connection' ) );
		add_action( 'wp_ajax_inpost_vh_test_api', array( $this, 'test_api' ) );
	}

	/**
	 * Can we obtain an access token?
	 */
	public function test_connection(): void {
		Security::verify_ajax_nonce();
		Security::require_cap();

		$status = $this->connection->status();

		wp_send_json_success(
			array(
				'connected' => (bool) $status['connected'],
				'message'   => (string) $status['message'],
			)
		);
	}

	/**
	 * Does the API actually answer an authenticated read?
	 */
	public function test_api(): void {
		Security::verify_ajax_nonce();
		Security::require_cap();

		$this->validator->flush_probe();

		// depth=1, uncached: the cheapest authenticated call the API offers.
		$response = $this->categories->list_categories( null, 1, null, false );

		if ( ! $response->success ) {
			wp_send_json_success(
				array(
					'connected' => false,
					'message'   => sprintf(
						/* translators: 1: HTTP status or dash, 2: error message */
						__( 'API odpowiedziało błędem (%1$s): %2$s', 'inpost-vonhalsky' ),
						null !== $response->status_code ? (string) $response->status_code : '—',
						(string) $response->error
					),
				)
			);
		}

		$count = count( $response->items() );

		wp_send_json_success(
			array(
				'connected' => true,
				'message'   => sprintf(
					/* translators: %d: number of top-level categories returned */
					_n(
						'API działa — pobrano %d kategorię najwyższego poziomu.',
						'API działa — pobrano %d kategorii najwyższego poziomu.',
						$count,
						'inpost-vonhalsky'
					),
					$count
				),
			)
		);
	}
}
