<?php
/**
 * InPost SDK construction.
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Api;

use Inpost\VonHalsky\Auth\ConnectionManager;
use Inpost\VonHalsky\Config\Settings;
use Inpost\VonHalsky\Log\Logger;
use Inpost\VonHalsky\Log\Sanitizer;

defined( 'ABSPATH' ) || exit;

/**
 * Builds configured SDK API clients.
 *
 * Class names are resolved at runtime rather than imported, because the SDK lives under two different
 * namespaces depending on how the tree was built:
 *
 *   Inpost\VonHalsky\Vendor\InpostApi\...   after `composer build` (PHP-Scoper), which is what ships
 *   InpostApi\...                           after a plain `composer install`, which is what a developer
 *                                           gets before running the build
 *
 * Importing either one directly would make the plugin fatal in the other configuration. resolve() picks
 * whichever is present and caches the answer.
 *
 * A configuration object is built fresh for every call: it carries the bearer token, and the token can
 * rotate between two calls in the same request. Caching an Api instance across that boundary is how you
 * get a 401 that looks like a credentials problem.
 */
final class SdkFactory {

	/**
	 * Default connect timeout.
	 */
	public const CONNECT_TIMEOUT = 10;

	/**
	 * Resolved fully-qualified names, keyed by the unprefixed SDK class.
	 *
	 * @var array<string, string|null>
	 */
	private array $resolved = array();

	/**
	 * Constructor.
	 *
	 * @param Settings          $settings Settings.
	 * @param ConnectionManager $auth     Token provider.
	 * @param Logger            $logger   Logger.
	 */
	public function __construct(
		private Settings $settings,
		private ConnectionManager $auth,
		private Logger $logger
	) {}

	/**
	 * Whether the SDK is installed at all.
	 */
	public function available(): bool {
		return null !== $this->resolve( 'Configuration' );
	}

	/**
	 * Which namespace the SDK was loaded from, for the status screen.
	 *
	 * @return string 'scoped', 'plain' or 'missing'.
	 */
	public function flavour(): string {
		if ( class_exists( '\\Inpost\\VonHalsky\\Vendor\\InpostApi\\Configuration' ) ) {
			return 'scoped';
		}

		if ( class_exists( '\\InpostApi\\Configuration' ) ) {
			return 'plain';
		}

		return 'missing';
	}

	/**
	 * Resolve an SDK class name.
	 *
	 * @param string $relative Class name relative to the InpostApi namespace, e.g. 'Api\OffersApi'.
	 *
	 * @return string|null Fully-qualified name, or null when the SDK is absent.
	 */
	public function resolve( string $relative ): ?string {
		if ( array_key_exists( $relative, $this->resolved ) ) {
			return $this->resolved[ $relative ];
		}

		foreach ( array( '\\Inpost\\VonHalsky\\Vendor\\InpostApi\\', '\\InpostApi\\' ) as $prefix ) {
			$candidate = $prefix . str_replace( '/', '\\', $relative );
			if ( class_exists( $candidate ) ) {
				$this->resolved[ $relative ] = $candidate;

				return $candidate;
			}
		}

		$this->resolved[ $relative ] = null;

		return null;
	}

	/**
	 * A fresh Configuration carrying the current access token.
	 *
	 * @throws \RuntimeException When the SDK is not installed.
	 */
	public function configuration(): object {
		$class = $this->resolve( 'Configuration' );

		if ( null === $class ) {
			throw new \RuntimeException(
				'The InPost SDK is not installed. Run "composer install" and then "composer build" in the plugin directory.'
			);
		}

		/**
		 * The SDK class name is resolved at runtime, so only "object" is statically known.
		 *
		 * @var object $configuration
		 */
		$configuration = new $class();

		if ( method_exists( $configuration, 'setHost' ) ) {
			$configuration->setHost( $this->settings->api_url() );
		}

		if ( method_exists( $configuration, 'setAccessToken' ) ) {
			$configuration->setAccessToken( $this->auth->access_token() );
		}

		if ( method_exists( $configuration, 'setUserAgent' ) ) {
			$configuration->setUserAgent( $this->user_agent() );
		}

		return $configuration;
	}

	/**
	 * A Guzzle client for the SDK.
	 *
	 * Guzzle is used only here, because the generated SDK requires a Guzzle-compatible client. Two
	 * middlewares are attached, and the logging one is not even constructed unless verbose logging is
	 * on — matching Magento, and avoiding the PrestaShop port's eight log writes per API call.
	 *
	 * @param int $timeout         Total timeout in seconds.
	 * @param int $connect_timeout Connect timeout in seconds.
	 *
	 * @throws \RuntimeException When Guzzle is absent, or the site forbids the API host.
	 */
	public function guzzle( int $timeout = HttpClient::TIMEOUT, int $connect_timeout = self::CONNECT_TIMEOUT ): object {
		$this->assert_host_allowed();

		$client_class = null;
		foreach ( array( '\\Inpost\\VonHalsky\\Vendor\\GuzzleHttp\\Client', '\\GuzzleHttp\\Client' ) as $candidate ) {
			if ( class_exists( $candidate ) ) {
				$client_class = $candidate;
				break;
			}
		}

		if ( null === $client_class ) {
			throw new \RuntimeException( 'Guzzle is not installed; run "composer install" and "composer build".' );
		}

		$config = array(
			'timeout'         => $timeout,
			// Guzzle, unlike the WordPress HTTP API, does support a separate connect timeout.
			'connect_timeout' => $connect_timeout,
			'headers'         => array(
				'Accept'     => 'application/json',
				'User-Agent' => $this->user_agent(),
			),
		);

		if ( $this->settings->is_test_mode() ) {
			$config['headers']['X-Mock-Bypass'] = 'mock';
		}

		$stack = $this->handler_stack();
		if ( null !== $stack ) {
			$config['handler'] = $stack;
		}

		/**
		 * Filter the Guzzle handler used for InPost API requests.
		 *
		 * Internal extension point: lets the integration test suite substitute a Guzzle MockHandler so
		 * the SDK, auth and retry code all run for real while the network call itself returns a canned
		 * response. Not used in production.
		 *
		 * @param object|null $handler Guzzle handler/handler stack to use instead, or null for the default.
		 */
		$override = apply_filters( 'inpost_vh_http_handler', null );
		if ( null !== $override ) {
			$config['handler'] = $override;
		}

		return new $client_class( $config );
	}

	/**
	 * Categories API client.
	 *
	 * @throws \RuntimeException When the SDK is absent.
	 */
	public function categories(): object {
		return $this->api( 'Api\\CategoriesApi' );
	}

	/**
	 * Offers API client.
	 *
	 * @throws \RuntimeException When the SDK is absent.
	 */
	public function offers(): object {
		return $this->api( 'Api\\OffersApi' );
	}

	/**
	 * Orders API client.
	 *
	 * @throws \RuntimeException When the SDK is absent.
	 */
	public function orders(): object {
		return $this->api( 'Api\\OrdersApi' );
	}

	/**
	 * Offer attachments API client.
	 *
	 * @throws \RuntimeException When the SDK is absent.
	 */
	public function attachments(): object {
		return $this->api( 'Api\\OfferAttachmentsApi' );
	}

	/**
	 * Instantiate an SDK Api class.
	 *
	 * @param string $relative Relative class name.
	 *
	 * @throws \RuntimeException When the class is absent.
	 */
	private function api( string $relative ): object {
		$class = $this->resolve( $relative );

		if ( null === $class ) {
			throw new \RuntimeException( sprintf( 'InPost SDK class %s is not available.', $relative ) );
		}

		return new $class( $this->guzzle(), $this->configuration() );
	}

	/**
	 * Build the Guzzle handler stack, or null when Guzzle's helpers are unavailable.
	 */
	private function handler_stack(): ?object {
		$stack_class      = null;
		$middleware_class = null;

		foreach ( array( '\\Inpost\\VonHalsky\\Vendor\\GuzzleHttp\\HandlerStack', '\\GuzzleHttp\\HandlerStack' ) as $candidate ) {
			if ( class_exists( $candidate ) ) {
				$stack_class = $candidate;
				break;
			}
		}

		foreach ( array( '\\Inpost\\VonHalsky\\Vendor\\GuzzleHttp\\Middleware', '\\GuzzleHttp\\Middleware' ) as $candidate ) {
			if ( class_exists( $candidate ) ) {
				$middleware_class = $candidate;
				break;
			}
		}

		if ( null === $stack_class || ! method_exists( $stack_class, 'create' ) ) {
			return null;
		}

		$stack = $stack_class::create();

		if ( ! $this->logger->is_verbose() || null === $middleware_class || ! method_exists( $middleware_class, 'mapResponse' ) ) {
			return $stack;
		}

		$logger = $this->logger;

		// Response-only logging: the request body is already covered by the services that build it, and
		// mapRequest on a streamed body would consume it.
		$stack->push(
			$middleware_class::mapResponse(
				static function ( $response ) use ( $logger ) {
					if ( is_object( $response ) && method_exists( $response, 'getStatusCode' ) ) {
						$body = '';
						if ( method_exists( $response, 'getBody' ) ) {
							$stream = $response->getBody();
							if ( is_object( $stream ) && method_exists( $stream, '__toString' ) ) {
								$body = (string) $stream;
								// Rewind so the SDK can still read it.
								if ( method_exists( $stream, 'rewind' ) ) {
									$stream->rewind();
								}
							}
						}

						$logger->debug(
							'SDK response.',
							array_merge(
								array( 'status' => (int) $response->getStatusCode() ),
								Sanitizer::response_metadata( $body )
							)
						);
					}

					return $response;
				}
			),
			'inpost_vh_api_logging'
		);

		return $stack;
	}

	/**
	 * Refuse to call out when the site has explicitly blocked external requests.
	 *
	 * Guzzle bypasses WordPress's HTTP policy entirely, so honouring WP_HTTP_BLOCK_EXTERNAL here is our
	 * obligation rather than a courtesy. Neither source module has an equivalent, because neither runs
	 * inside a host that offers the setting.
	 *
	 * @throws \RuntimeException When the API host is not permitted.
	 */
	private function assert_host_allowed(): void {
		if ( ! defined( 'WP_HTTP_BLOCK_EXTERNAL' ) || ! constant( 'WP_HTTP_BLOCK_EXTERNAL' ) ) {
			return;
		}

		$host = RateLimitGate::host_of( $this->settings->api_url() );

		$accessible = defined( 'WP_ACCESSIBLE_HOSTS' ) ? (string) constant( 'WP_ACCESSIBLE_HOSTS' ) : '';
		$allowed    = array_filter( array_map( 'trim', explode( ',', $accessible ) ) );

		foreach ( $allowed as $pattern ) {
			// WordPress allows a leading wildcard in each host pattern, so translate it to a regex.
			$regex = '/^' . str_replace( '\*', '.*', preg_quote( $pattern, '/' ) ) . '$/i';
			if ( 1 === preg_match( $regex, $host ) ) {
				return;
			}
		}

		throw new \RuntimeException(
			sprintf(
				'External HTTP requests are blocked by WP_HTTP_BLOCK_EXTERNAL and %s is not listed in WP_ACCESSIBLE_HOSTS.',
				$host
			)
		);
	}

	/**
	 * User agent for SDK calls.
	 */
	private function user_agent(): string {
		$agent = 'WooCommerce-InPost-VonHalsky/' . INPOST_VH_VERSION;

		return $this->settings->is_test_mode() ? $agent . ' (test-mode)' : $agent;
	}
}
