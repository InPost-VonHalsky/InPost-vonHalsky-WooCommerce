<?php
/**
 * Base class for SDK-backed services.
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Api;

use Inpost\VonHalsky\Auth\AuthException;
use Inpost\VonHalsky\Config\Settings;
use Inpost\VonHalsky\Log\Logger;

defined( 'ABSPATH' ) || exit;

/**
 * Shared plumbing for every service that talks to InPost.
 *
 * Ported from Magento's ApiServiceAbstract, which is one of the better-designed pieces of the source:
 * a single execute() that normalises the SDK's [$result, $status, $headers] tuple into one array shape
 * means ~35 call sites all handle results identically. Keeping that contract (here as ApiResponse, which
 * is ArrayAccess) is what makes the rest of the port mechanical.
 *
 * @phpstan-type SendResult array{0: mixed, 1: int, 2: array<string, array<int, string>>}
 */
abstract class ApiServiceAbstract {

	/**
	 * Constructor.
	 *
	 * @param Settings        $settings   Settings.
	 * @param SdkFactory      $sdk        SDK factory.
	 * @param ApiErrorHandler $errors     Error classifier.
	 * @param RateLimitGate   $rate_limit Rate-limit gate.
	 * @param Logger          $logger     Logger.
	 */
	public function __construct(
		protected Settings $settings,
		protected SdkFactory $sdk,
		protected ApiErrorHandler $errors,
		protected RateLimitGate $rate_limit,
		protected Logger $logger
	) {}

	/**
	 * The configured organization id.
	 *
	 * @throws \RuntimeException When unset or the integration is switched off.
	 */
	protected function organization_id(): string {
		if ( $this->settings->is_disabled() ) {
			throw new \RuntimeException( 'The InPost integration is switched off for this site.' );
		}

		$id = $this->settings->organization_id();

		if ( '' === $id ) {
			throw new \RuntimeException( 'No InPost organization is selected in the plugin settings.' );
		}

		return $id;
	}

	/**
	 * The language to send.
	 */
	protected function language(): string {
		return $this->settings->api_language();
	}

	/**
	 * Send a request the SDK built and return its decoded JSON body, skipping the SDK's model layer.
	 *
	 * The generated models are unfit for reading responses: their setters enforce the OpenAPI constraints,
	 * so one value InPost itself returns outside its own schema (a 12-character `delivery.address.flat` on
	 * a stage order, against maxLength 10 in 1.7) throws and loses the whole page. Raw JSON also preserves
	 * fields from newer API revisions instead of relying on generated model validation.
	 *
	 * Returns the [$result, $status, $headers] tuple shape used by the service layer. A non-2xx status throws
	 * the SDK's ApiException, exactly as the SDK would, so ApiErrorHandler sees the same failures.
	 *
	 * @param object $request         PSR-7 request from an SDK *Request builder.
	 * @param int    $timeout         Total timeout in seconds.
	 * @param int    $connect_timeout Connect timeout in seconds.
	 *
	 * @return SendResult
	 *
	 * @throws \RuntimeException When the SDK is absent; the SDK's ApiException on a non-2xx status.
	 */
	protected function send( object $request, int $timeout = HttpClient::TIMEOUT, int $connect_timeout = SdkFactory::CONNECT_TIMEOUT ): array {
		$response = $this->sdk->guzzle( $timeout, $connect_timeout )->send( $request, array( 'http_errors' => false ) );
		$status   = (int) $response->getStatusCode();
		$body     = (string) $response->getBody();
		$headers  = $response->getHeaders();

		if ( $status < 200 || $status > 299 ) {
			$message   = sprintf( '[%d] Error connecting to the API (%s)', $status, (string) $request->getUri() );
			$exception = $this->sdk->resolve( 'ApiException' );

			if ( null === $exception ) {
				throw new \RuntimeException( $message, $status );
			}

			throw new $exception( $message, $status, $headers, $body );
		}

		if ( '' === trim( $body ) ) {
			return array( null, $status, $headers );
		}

		$decoded = json_decode( $body, true );

		// A body that is not JSON is passed on as text rather than silently becoming null.
		return array( JSON_ERROR_NONE === json_last_error() ? $decoded : $body, $status, $headers );
	}

	/**
	 * Run an organization-scoped SDK call.
	 *
	 * @param string                       $operation Operation name, for logs.
	 * @param callable(string): SendResult $call      Receives the organization id.
	 * @param array<string, mixed>         $context   Extra log context.
	 */
	protected function execute( string $operation, callable $call, array $context = array() ): ApiResponse {
		try {
			$organization_id = $this->organization_id();
		} catch ( \RuntimeException $e ) {
			return ApiResponse::fail( $e->getMessage(), ApiErrorHandler::BAD_REQUEST );
		}

		return $this->run( $operation, static fn() => $call( $organization_id ), $context + array( 'organization_id' => $organization_id ) );
	}

	/**
	 * Run an SDK call that needs no organization id (categories, dictionaries).
	 *
	 * @param string                 $operation Operation name.
	 * @param callable(): SendResult $call     Returns send()'s tuple.
	 * @param array<string, mixed>   $context   Extra log context.
	 */
	protected function execute_without_org( string $operation, callable $call, array $context = array() ): ApiResponse {
		return $this->run( $operation, $call, $context );
	}

	/**
	 * Invoke a call and wrap its [$result, $status, $headers] tuple.
	 *
	 * @param string                 $operation Operation name.
	 * @param callable(): SendResult $call     Returns send()'s tuple.
	 * @param array<string, mixed>   $context   Extra log context.
	 */
	private function run( string $operation, callable $call, array $context ): ApiResponse {
		$host = RateLimitGate::host_of( $this->settings->api_url() );

		if ( ! $this->rate_limit->allows( $host ) ) {
			$resume = $this->rate_limit->resume_at( $host );

			$this->logger->info(
				'Skipping API call: rate-limit budget exhausted.',
				$context + array(
					'operation' => $operation,
					'resume_at' => $resume,
				)
			);

			$response              = ApiResponse::fail(
				$this->errors->user_message( ApiErrorHandler::RATE_LIMITED ),
				ApiErrorHandler::RATE_LIMITED,
				429,
				array(),
				array(),
				true
			);
			$response->retry_after = null !== $resume ? max( 1, $resume - time() ) : 60;

			return $response;
		}

		$started = microtime( true );

		try {
			[ $data, $status, $headers ] = $call();
		} catch ( AuthException $e ) {
			return ApiResponse::fail(
				$e->user_message(),
				$e->is_retryable() ? ApiErrorHandler::NETWORK_ERROR : ApiErrorHandler::UNAUTHORIZED,
				null,
				array(),
				array(),
				$e->is_retryable()
			);
		} catch ( \Throwable $e ) {
			$response = $this->errors->from_exception( $e, $operation, $context );
			$this->rate_limit->record( $host, $response );

			return $response;
		}

		$response = ApiResponse::ok( $data, $status, $headers );
		$this->rate_limit->record( $host, $response );

		$this->logger->debug(
			'API call completed.',
			$context + array(
				'operation'   => $operation,
				'status'      => $response->status_code,
				'duration_ms' => round( ( microtime( true ) - $started ) * 1000, 1 ),
				'items'       => is_array( $response->data ) ? count( $response->items() ) : null,
			)
		);

		return $response;
	}
}
