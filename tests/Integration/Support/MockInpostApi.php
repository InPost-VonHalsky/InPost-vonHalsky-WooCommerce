<?php
/**
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Tests\Integration\Support;

/**
 * Wires a Guzzle MockHandler into SdkFactory::guzzle() via the inpost_vh_http_handler filter (added
 * specifically for this), and seeds the plugin config/token store so a real ConnectionManager reaches the
 * fast path (a stored, unexpired access token) without ever making a real HTTP call for auth. Everything
 * except the network socket is real: SDK request building, Guzzle, ApiErrorHandler, RateLimitGate.
 */
final class MockInpostApi {

	/** @var array<int, \Inpost\VonHalsky\Vendor\GuzzleHttp\Psr7\Response> */
	private array $queue = array();

	/** @var \Inpost\VonHalsky\Vendor\GuzzleHttp\Handler\MockHandler|null */
	private $handler;

	/** @var array<int, array<string, mixed>> */
	private array $history = array();

	/**
	 * Queue a JSON response.
	 *
	 * @param array<string, mixed> $body Decoded JSON body.
	 */
	public function queue_json( int $status, array $body ): self {
		$this->queue[] = new \Inpost\VonHalsky\Vendor\GuzzleHttp\Psr7\Response(
			$status,
			array( 'Content-Type' => 'application/json' ),
			(string) wp_json_encode( $body )
		);

		return $this;
	}

	/**
	 * Install the handler and plugin configuration. Call once per test, before invoking the service under
	 * test.
	 */
	public function install(): void {
		$this->handler = new \Inpost\VonHalsky\Vendor\GuzzleHttp\Handler\MockHandler( $this->queue );
		$stack         = \Inpost\VonHalsky\Vendor\GuzzleHttp\HandlerStack::create( $this->handler );
		$stack->push( \Inpost\VonHalsky\Vendor\GuzzleHttp\Middleware::history( $this->history ), 'history' );

		add_filter( 'inpost_vh_http_handler', static fn() => $stack );

		update_option(
			\Inpost\VonHalsky\Config\Settings::OPTION,
			array(
				'client_id'        => 'test-client',
				'client_secret'    => 'test-secret',
				'organization_id'  => 'org-test-1',
			)
		);

		$token_store = new \Inpost\VonHalsky\Auth\TokenStore();
		$token_store->save(
			\Inpost\VonHalsky\Auth\TokenSet::from_response(
				array( 'access_token' => 'test-access-token', 'expires_in' => 3600, 'refresh_token' => 'test-refresh-token' ),
				time()
			)
		);
	}

	/**
	 * Requests actually sent through the mock handler, in order.
	 *
	 * @return array<int, \Inpost\VonHalsky\Vendor\GuzzleHttp\Psr7\Request>
	 */
	public function requests(): array {
		return array_map( static fn( array $t ) => $t['request'], $this->history );
	}

	/**
	 * Remove the filter. Call in tearDown() so later tests are not affected.
	 */
	public function uninstall(): void {
		remove_all_filters( 'inpost_vh_http_handler' );
	}
}
