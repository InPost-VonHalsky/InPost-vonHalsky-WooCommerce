<?php
/**
 * Outbound HTTP.
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Api;

use Inpost\VonHalsky\Auth\AuthException;
use Inpost\VonHalsky\Auth\ConnectionManager;
use Inpost\VonHalsky\Config\Settings;
use Inpost\VonHalsky\Log\Logger;

defined( 'ABSPATH' ) || exit;

/**
 * Hand-rolled API calls on top of the WordPress HTTP API.
 *
 * The SDK covers most endpoints, but three calls cannot go through it, and each is a real defect in the
 * generated code rather than a preference:
 *
 *  1. `PATCH /offers/{id}` requires `Content-Type: application/merge-patch+json`. The generator can only
 *     emit application/json, so Magento bypasses its own SDK here. This is the single most
 *     failure-prone header in the integration: wp_remote_post() defaults to form encoding, and any
 *     helpful "if the body is an array, json_encode it and set application/json" shortcut silently
 *     breaks every offer update. patch_merge_json() therefore passes a pre-encoded string body through
 *     untouched and sets the header explicitly.
 *
 *  2. Attachment upload is multipart, and the SDK has a bug where the file content is never sent. Built
 *     by hand here, which fixes it by construction.
 *
 *  3. `/organizations` is not in the SDK at all.
 *
 * wp_remote_* rather than Guzzle for these: they need no streaming and no PSR-7, and using the site's
 * own HTTP stack means proxies, timeouts and filters configured for the site apply. Guzzle is reserved
 * for SdkFactory, where the SDK requires it.
 */
final class HttpClient {

	/**
	 * Default total timeout.
	 *
	 * Note: the WordPress HTTP API has no separate connect timeout, so Magento's connect_timeout = 10
	 * has no equivalent on this path. Documented rather than silently dropped; Guzzle keeps it for the
	 * SDK path.
	 */
	public const TIMEOUT = 30;

	/**
	 * Constructor.
	 *
	 * @param Settings          $settings Settings.
	 * @param ConnectionManager $auth     Token provider.
	 * @param ApiErrorHandler   $errors   Error classifier.
	 * @param Logger            $logger   Logger.
	 */
	public function __construct(
		private Settings $settings,
		private ConnectionManager $auth,
		private ApiErrorHandler $errors,
		private Logger $logger
	) {}

	/**
	 * GET.
	 *
	 * @param string               $url  URL.
	 * @param array<string, mixed> $args Options; see request().
	 */
	public function get( string $url, array $args = array() ): ApiResponse {
		return $this->request( 'GET', $url, $args );
	}

	/**
	 * GET through wp_safe_remote_* — for URLs that came from API data rather than from configuration.
	 *
	 * Uses WordPress's SSRF protections (no private ranges, no unexpected ports). Anything reached
	 * because a remote payload said so belongs here.
	 *
	 * @param string               $url  URL.
	 * @param array<string, mixed> $args Options.
	 */
	public function safe_get( string $url, array $args = array() ): ApiResponse {
		$args['_safe'] = true;

		return $this->request( 'GET', $url, $args );
	}

	/**
	 * POST a JSON body.
	 *
	 * @param string               $url  URL.
	 * @param array<mixed>         $body Body, JSON-encoded here.
	 * @param array<string, mixed> $args Options.
	 */
	public function post_json( string $url, array $body, array $args = array() ): ApiResponse {
		$args['body']         = (string) wp_json_encode( $body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		$args['content_type'] = 'application/json';

		return $this->request( 'POST', $url, $args );
	}

	/**
	 * PATCH with merge-patch semantics.
	 *
	 * @param string               $url  URL.
	 * @param array<mixed>         $body Patch document.
	 * @param array<string, mixed> $args Options.
	 */
	public function patch_merge_json( string $url, array $body, array $args = array() ): ApiResponse {
		$args['body'] = (string) wp_json_encode( $body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		// NOT application/json. The API rejects that for PATCH.
		$args['content_type'] = 'application/merge-patch+json';

		return $this->request( 'PATCH', $url, $args );
	}

	/**
	 * POST a form-encoded body.
	 *
	 * @param string                $url  URL.
	 * @param array<string, string> $form Fields.
	 * @param array<string, mixed>  $args Options.
	 */
	public function post_form( string $url, array $form, array $args = array() ): ApiResponse {
		$args['body']         = $form;
		$args['content_type'] = 'application/x-www-form-urlencoded';

		return $this->request( 'POST', $url, $args );
	}

	/**
	 * DELETE.
	 *
	 * @param string               $url  URL.
	 * @param array<string, mixed> $args Options.
	 */
	public function delete( string $url, array $args = array() ): ApiResponse {
		return $this->request( 'DELETE', $url, $args );
	}

	/**
	 * POST a multipart body with one or more files.
	 *
	 * @param string                                                                       $url    URL.
	 * @param array<string, string>                                                        $fields Plain fields.
	 * @param array<int, array{name:string, filename:string, content:string, type:string}> $files Files.
	 * @param array<string, mixed>                                                         $args   Options.
	 */
	public function post_multipart( string $url, array $fields, array $files, array $args = array() ): ApiResponse {
		$boundary = 'inpostvh' . wp_generate_password( 24, false, false );
		$eol      = "\r\n";
		$body     = '';

		foreach ( $fields as $name => $value ) {
			$body .= '--' . $boundary . $eol;
			$body .= 'Content-Disposition: form-data; name="' . $name . '"' . $eol . $eol;
			$body .= $value . $eol;
		}

		foreach ( $files as $file ) {
			$body .= '--' . $boundary . $eol;
			$body .= 'Content-Disposition: form-data; name="' . $file['name'] . '"; filename="'
				. str_replace( array( '"', "\r", "\n" ), '', $file['filename'] ) . '"' . $eol;
			$body .= 'Content-Type: ' . $file['type'] . $eol . $eol;
			$body .= $file['content'] . $eol;
		}

		$body .= '--' . $boundary . '--' . $eol;

		$args['body']         = $body;
		$args['content_type'] = 'multipart/form-data; boundary=' . $boundary;

		return $this->request( 'POST', $url, $args );
	}

	/**
	 * Perform a request.
	 *
	 * Options:
	 *   body          mixed   Pre-encoded string, or an array for form encoding.
	 *   content_type  string  Set explicitly; never overwritten.
	 *   query         array   Query args appended to the URL.
	 *   headers       array   Extra headers.
	 *   timeout       int     Seconds.
	 *   no_auth       bool    Skip the Authorization header.
	 *   operation     string  Name used in logs.
	 *   _safe         bool    Route through wp_safe_remote_request().
	 *
	 * @param string               $method HTTP method.
	 * @param string               $url    URL.
	 * @param array<string, mixed> $args   Options.
	 */
	public function request( string $method, string $url, array $args = array() ): ApiResponse {
		$operation = isset( $args['operation'] ) ? (string) $args['operation'] : strtolower( $method ) . ' ' . $url;

		if ( isset( $args['query'] ) && is_array( $args['query'] ) && array() !== $args['query'] ) {
			$url = add_query_arg( array_map( 'rawurlencode', array_filter( $args['query'], static fn( $v ) => null !== $v && '' !== $v ) ), $url );
		}

		$headers = array(
			'Accept'     => 'application/json',
			'User-Agent' => $this->user_agent(),
		);

		if ( empty( $args['no_auth'] ) ) {
			try {
				$headers['Authorization'] = 'Bearer ' . $this->auth->access_token();
			} catch ( AuthException $e ) {
				// Not a transport failure — surface it as a classified response so callers handle it the
				// same way as any other API problem.
				return ApiResponse::fail(
					$e->user_message(),
					$e->is_retryable() ? ApiErrorHandler::NETWORK_ERROR : ApiErrorHandler::UNAUTHORIZED,
					null,
					array(),
					array(),
					$e->is_retryable()
				);
			}
		}

		if ( isset( $args['content_type'] ) && '' !== $args['content_type'] ) {
			$headers['Content-Type'] = (string) $args['content_type'];
		}

		if ( isset( $args['language'] ) && '' !== $args['language'] ) {
			$headers['Accept-Language'] = (string) $args['language'];
		}

		// Test mode routes to InPost's mock service instead of real data.
		if ( $this->settings->is_test_mode() ) {
			$headers['X-Mock-Bypass'] = 'mock';
		}

		if ( isset( $args['headers'] ) && is_array( $args['headers'] ) ) {
			$headers = array_merge( $headers, $args['headers'] );
		}

		$request = array(
			'method'      => strtoupper( $method ),
			'timeout'     => isset( $args['timeout'] ) ? (int) $args['timeout'] : self::TIMEOUT,
			'redirection' => 0,
			'sslverify'   => true,
			'headers'     => $headers,
		);

		if ( isset( $args['body'] ) ) {
			$request['body'] = $args['body'];
		}

		/**
		 * Filter the arguments of every outbound InPost HTTP request.
		 *
		 * @param array<string, mixed> $request Request args.
		 * @param string               $url     URL.
		 * @param string               $method  HTTP method.
		 */
		$request = (array) apply_filters( 'inpost_vh_http_args', $request, $url, $method );

		$this->logger->api_request( $method, $url, is_string( $request['body'] ?? null ) ? $request['body'] : null );

		$started  = microtime( true );
		$response = empty( $args['_safe'] )
			? wp_remote_request( $url, $request )
			: wp_safe_remote_request( $url, $request );
		$elapsed  = ( microtime( true ) - $started ) * 1000;

		if ( is_wp_error( $response ) ) {
			return $this->errors->from_wp_error( $response, $operation );
		}

		$status  = (int) wp_remote_retrieve_response_code( $response );
		$raw     = (string) wp_remote_retrieve_body( $response );
		$headers = $this->flatten_headers( wp_remote_retrieve_headers( $response ) );

		$this->logger->api_response( $method, $url, $status, $elapsed, $raw );

		if ( $status >= 200 && $status < 300 ) {
			$decoded = '' === trim( $raw ) ? array() : json_decode( $raw, true );

			return ApiResponse::ok( is_array( $decoded ) ? $decoded : $raw, $status, $headers, $raw );
		}

		// A 401 means the token we just used is dead. Drop it so the next call refreshes instead of
		// repeating the failure with the same credential.
		if ( 401 === $status && empty( $args['no_auth'] ) ) {
			$this->auth->invalidate();
		}

		return $this->errors->from_status( $status, $raw, $headers, $operation );
	}

	/**
	 * Normalise the headers object into a plain array.
	 *
	 * @param mixed $headers Whatever wp_remote_retrieve_headers() returned.
	 *
	 * @return array<string, mixed>
	 */
	private function flatten_headers( mixed $headers ): array {
		if ( is_array( $headers ) ) {
			return $headers;
		}

		if ( is_object( $headers ) && method_exists( $headers, 'getAll' ) ) {
			$all = $headers->getAll();

			return is_array( $all ) ? $all : array();
		}

		if ( $headers instanceof \Traversable ) {
			return iterator_to_array( $headers );
		}

		return array();
	}

	/**
	 * User agent.
	 */
	private function user_agent(): string {
		global $wp_version;

		$agent = sprintf(
			'WooCommerce-InPost-VonHalsky/%s (WordPress/%s; WooCommerce/%s)',
			INPOST_VH_VERSION,
			isset( $wp_version ) ? (string) $wp_version : '?',
			defined( 'WC_VERSION' ) ? (string) WC_VERSION : '?'
		);

		return $this->settings->is_test_mode() ? $agent . ' (test-mode)' : $agent;
	}
}
