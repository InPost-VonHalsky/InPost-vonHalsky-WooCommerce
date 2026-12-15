<?php
/**
 * API error classification.
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Api;

use Inpost\VonHalsky\Log\Logger;
use Inpost\VonHalsky\Log\Sanitizer;

defined( 'ABSPATH' ) || exit;

/**
 * Turns transport and HTTP failures into a classified ApiResponse.
 *
 * Ported from Magento's ApiErrorHandler with three fixes:
 *
 *  1. The status arms are ordered so none is dead. Magento tests `>= 500 && < 600` before its
 *     `502|503|504` arm, so the network branch is unreachable.
 *  2. Message-pattern classification only runs when there is no HTTP status to go on, and the DATA
 *     patterns no longer include the bare word "category" — which matched almost any message
 *     mentioning a category, including successful ones downgraded to warnings.
 *  3. `retryable` is derived from the category rather than from whether an exception happened to
 *     escape, so the send service's retry decision is driven by classification.
 */
final class ApiErrorHandler {

	public const BAD_REQUEST     = 'BAD_REQUEST';
	public const UNAUTHORIZED    = 'UNAUTHORIZED';
	public const FORBIDDEN       = 'FORBIDDEN';
	public const NOT_FOUND       = 'NOT_FOUND';
	public const CONFLICT        = 'CONFLICT';
	public const UNPROCESSABLE   = 'UNPROCESSABLE_ENTITY';
	public const RATE_LIMITED    = 'TOO_MANY_REQUESTS';
	public const SERVER_ERROR    = 'INTERNAL_SERVER_ERROR';
	public const BAD_GATEWAY     = 'BAD_GATEWAY';
	public const UNAVAILABLE     = 'SERVICE_UNAVAILABLE';
	public const GATEWAY_TIMEOUT = 'GATEWAY_TIMEOUT';
	public const NETWORK_ERROR   = 'NETWORK_ERROR';
	public const UNKNOWN         = 'UNKNOWN_ERROR';

	/**
	 * Statuses worth retrying.
	 */
	private const RETRYABLE_STATUSES = array( 408, 425, 429, 500, 502, 503, 504 );

	/**
	 * Constructor.
	 *
	 * @param Logger $logger Logger.
	 */
	public function __construct( private Logger $logger ) {}

	/**
	 * Classify an HTTP status.
	 *
	 * Ordered narrowest-first so every arm is reachable.
	 *
	 * @param int $status HTTP status.
	 */
	public function classify_status( int $status ): string {
		return match ( true ) {
			400 === $status                 => self::BAD_REQUEST,
			401 === $status                 => self::UNAUTHORIZED,
			403 === $status                 => self::FORBIDDEN,
			404 === $status                 => self::NOT_FOUND,
			409 === $status                 => self::CONFLICT,
			422 === $status                 => self::UNPROCESSABLE,
			429 === $status                 => self::RATE_LIMITED,
			408 === $status || 425 === $status => self::NETWORK_ERROR,
			502 === $status                 => self::BAD_GATEWAY,
			503 === $status                 => self::UNAVAILABLE,
			504 === $status                 => self::GATEWAY_TIMEOUT,
			$status >= 500 && $status < 600  => self::SERVER_ERROR,
			default                          => self::UNKNOWN,
		};
	}

	/**
	 * Build a failure response from an HTTP status and body.
	 *
	 * @param int                  $status    HTTP status.
	 * @param string|null          $body      Raw response body.
	 * @param array<string, mixed> $headers   Response headers.
	 * @param string               $operation Operation name, for the log.
	 * @param array<string, mixed> $context   Extra log context.
	 */
	public function from_status( int $status, ?string $body, array $headers, string $operation, array $context = array() ): ApiResponse {
		$type    = $this->classify_status( $status );
		$decoded = $this->decode( $body );

		$message = $this->extract_message( $decoded, $status );
		$details = $this->extract_details( $decoded );

		$response = ApiResponse::fail(
			$message,
			$type,
			$status,
			$headers,
			$details,
			in_array( $status, self::RETRYABLE_STATUSES, true ),
			Sanitizer::truncate( $body ?? '' )
		);

		$this->log( $status, $operation, $message, $type, $context, $details );

		return $response;
	}

	/**
	 * Build a failure response from a WP_Error (transport level).
	 *
	 * @param \WP_Error            $error     Error.
	 * @param string               $operation Operation name.
	 * @param array<string, mixed> $context   Extra log context.
	 */
	public function from_wp_error( \WP_Error $error, string $operation, array $context = array() ): ApiResponse {
		$message = $error->get_error_message();

		$this->logger->warning(
			sprintf( 'API transport failure during %s.', $operation ),
			array_merge(
				$context,
				array(
					'wp_error' => $message,
					'code'     => $error->get_error_code(),
				)
			)
		);

		// Transport failures are, by definition, worth retrying: nothing was learned about the request's
		// validity.
		return ApiResponse::fail( $message, self::NETWORK_ERROR, null, array(), array(), true );
	}

	/**
	 * Build a failure response from a thrown exception.
	 *
	 * Handles the scoped SDK's ApiException without importing it: the class name differs between a
	 * scoped build and a plain composer install, so it is probed structurally instead.
	 *
	 * @param \Throwable           $exception Exception.
	 * @param string               $operation Operation name.
	 * @param array<string, mixed> $context   Extra log context.
	 */
	public function from_exception( \Throwable $exception, string $operation, array $context = array() ): ApiResponse {
		$status  = 0;
		$body    = null;
		$headers = array();

		if ( method_exists( $exception, 'getCode' ) && is_numeric( $exception->getCode() ) ) {
			$status = (int) $exception->getCode();
		}

		if ( method_exists( $exception, 'getResponseBody' ) ) {
			$raw = $exception->getResponseBody();

			if ( is_scalar( $raw ) ) {
				$body = (string) $raw;
			} elseif ( is_array( $raw ) || is_object( $raw ) ) {
				$body = (string) wp_json_encode( $raw );
			}
		}

		if ( method_exists( $exception, 'getResponseHeaders' ) ) {
			$raw     = $exception->getResponseHeaders();
			$headers = is_array( $raw ) ? $raw : array();
		}

		if ( $status >= 100 && $status < 600 ) {
			return $this->from_status( $status, $body, $headers, $operation, $context );
		}

		// No usable status. This is the only place message patterns are consulted.
		$type = $this->classify_message( $exception->getMessage() );

		$this->logger->error(
			sprintf( 'API exception during %s.', $operation ),
			array_merge(
				$context,
				array(
					'exception' => get_class( $exception ),
					'message'   => Sanitizer::truncate( $exception->getMessage(), 500 ),
					'type'      => $type,
				)
			)
		);

		return ApiResponse::fail(
			$exception->getMessage(),
			$type,
			null,
			$headers,
			array(),
			self::NETWORK_ERROR === $type
		);
	}

	/**
	 * Classify by message, used only when there is no HTTP status.
	 *
	 * @param string $message Exception message.
	 */
	public function classify_message( string $message ): string {
		$lower = strtolower( $message );

		foreach ( array( 'timed out', 'timeout', 'could not resolve', 'connection refused', 'connection reset', 'ssl', 'network' ) as $needle ) {
			if ( str_contains( $lower, $needle ) ) {
				return self::NETWORK_ERROR;
			}
		}

		if ( str_contains( $lower, 'unauthor' ) || str_contains( $lower, 'invalid_token' ) ) {
			return self::UNAUTHORIZED;
		}

		return self::UNKNOWN;
	}

	/**
	 * A merchant-facing message for an error category.
	 *
	 * Built at call time, never at file scope, so translations load correctly.
	 *
	 * @param string $type Error category.
	 */
	public function user_message( string $type ): string {
		$messages = array(
			self::BAD_REQUEST     => __( 'InPost odrzucił żądanie jako nieprawidłowe. Sprawdź dane oferty.', 'inpost-vonhalsky' ),
			self::UNAUTHORIZED    => __( 'Brak autoryzacji w InPost. Połącz się ponownie w ustawieniach.', 'inpost-vonhalsky' ),
			self::FORBIDDEN       => __( 'Konto InPost nie ma uprawnień do tej operacji.', 'inpost-vonhalsky' ),
			self::NOT_FOUND       => __( 'Zasób nie został znaleziony w InPost.', 'inpost-vonhalsky' ),
			self::CONFLICT        => __( 'Konflikt danych po stronie InPost — zasób mógł zostać już zmieniony.', 'inpost-vonhalsky' ),
			self::UNPROCESSABLE   => __( 'InPost odrzucił dane — sprawdź listę błędów walidacji.', 'inpost-vonhalsky' ),
			self::RATE_LIMITED    => __( 'Przekroczono limit zapytań do InPost. Operacja zostanie ponowiona automatycznie.', 'inpost-vonhalsky' ),
			self::SERVER_ERROR    => __( 'Błąd serwera InPost. Operacja zostanie ponowiona automatycznie.', 'inpost-vonhalsky' ),
			self::BAD_GATEWAY     => __( 'InPost jest chwilowo niedostępny (502). Operacja zostanie ponowiona.', 'inpost-vonhalsky' ),
			self::UNAVAILABLE     => __( 'Usługa InPost jest chwilowo niedostępna (503). Operacja zostanie ponowiona.', 'inpost-vonhalsky' ),
			self::GATEWAY_TIMEOUT => __( 'Przekroczono czas oczekiwania na odpowiedź InPost. Operacja zostanie ponowiona.', 'inpost-vonhalsky' ),
			self::NETWORK_ERROR   => __( 'Nie udało się połączyć z InPost. Operacja zostanie ponowiona.', 'inpost-vonhalsky' ),
		);

		return $messages[ $type ] ?? __( 'Nieznany błąd komunikacji z InPost.', 'inpost-vonhalsky' );
	}

	/**
	 * Turn a dotted API field path into something readable.
	 *
	 * For example, product.dimension.width becomes "Product > Dimension > Width".
	 *
	 * @param string $path Dotted path.
	 */
	public static function format_field_name( string $path ): string {
		$split    = preg_split( '/[.\[\]]+/', $path );
		$segments = is_array( $split ) ? $split : array();
		$segments = array_values( array_filter( $segments, static fn( $s ) => '' !== $s ) );

		$pretty = array_map(
			static function ( string $segment ): string {
				$spaced = preg_replace( '/(?<!^)[A-Z]/', ' $0', $segment );
				$spaced = str_replace( '_', ' ', (string) $spaced );

				return ucfirst( trim( $spaced ) );
			},
			$segments
		);

		return implode( ' > ', $pretty );
	}

	/**
	 * Decode a JSON body.
	 *
	 * @param string|null $body Body.
	 *
	 * @return array<mixed>
	 */
	private function decode( ?string $body ): array {
		if ( null === $body || '' === trim( $body ) ) {
			return array();
		}

		$decoded = json_decode( $body, true );

		return is_array( $decoded ) ? $decoded : array();
	}

	/**
	 * Best available error message from a decoded body.
	 *
	 * InPost answers errors with an ErrorResponse, {"errorCode": ..., "errorMessage": ...}, so errorMessage
	 * comes first; the other keys cover OAuth and generic problem-detail bodies.
	 *
	 * @param array<mixed> $decoded Decoded body.
	 * @param int          $status  HTTP status.
	 */
	private function extract_message( array $decoded, int $status ): string {
		foreach ( array( 'errorMessage', 'message', 'error_description', 'error', 'detail', 'title' ) as $key ) {
			if ( isset( $decoded[ $key ] ) && is_scalar( $decoded[ $key ] ) && '' !== (string) $decoded[ $key ] ) {
				return (string) $decoded[ $key ];
			}
		}

		/* translators: %d: HTTP status code */
		return sprintf( __( 'InPost zwrócił błąd HTTP %d.', 'inpost-vonhalsky' ), $status );
	}

	/**
	 * Field-level errors from a decoded body.
	 *
	 * Normalised to [['field' => string, 'message' => string], ...] so the offer form can render API
	 * validation errors inline the same way it renders local ones. Magento flattens them into one
	 * string, which is why its API rejections are hard to act on.
	 *
	 * @param array<mixed> $decoded Decoded body.
	 *
	 * @return array<int, array{field:string, message:string}>
	 */
	private function extract_details( array $decoded ): array {
		$candidates = array();

		foreach ( array( 'details', 'errors', 'violations', 'fieldErrors' ) as $key ) {
			if ( isset( $decoded[ $key ] ) && is_array( $decoded[ $key ] ) ) {
				$candidates = $decoded[ $key ];
				break;
			}
		}

		$out = array();

		foreach ( $candidates as $key => $entry ) {
			if ( is_array( $entry ) ) {
				$field = '';
				foreach ( array( 'field', 'path', 'propertyPath', 'name', 'source' ) as $field_key ) {
					if ( isset( $entry[ $field_key ] ) && is_scalar( $entry[ $field_key ] ) ) {
						$field = (string) $entry[ $field_key ];
						break;
					}
				}

				$message = '';
				foreach ( array( 'message', 'description', 'detail', 'reason' ) as $message_key ) {
					if ( isset( $entry[ $message_key ] ) && is_scalar( $entry[ $message_key ] ) ) {
						$message = (string) $entry[ $message_key ];
						break;
					}
				}

				if ( '' !== $message ) {
					$out[] = array(
						'field'   => $field,
						'message' => $message,
					);
				}

				continue;
			}

			// Alternative shape: the key is the field path and the scalar value is the message.
			if ( is_scalar( $entry ) && is_string( $key ) ) {
				$out[] = array(
					'field'   => $key,
					'message' => (string) $entry,
				);
			}
		}

		return $out;
	}

	/**
	 * Log at a level appropriate to the status.
	 *
	 * Levels are Magento's: >=500 error, 429 warning, 401/403 error, other 4xx info (frequently
	 * expected, e.g. a 404 while probing).
	 *
	 * @param int                                             $status    HTTP status.
	 * @param string                                          $operation Operation name.
	 * @param string                                          $message   Error message.
	 * @param string                                          $type      Error category.
	 * @param array<string, mixed>                            $context   Extra context.
	 * @param array<int, array{field:string, message:string}> $details   Field errors.
	 */
	private function log( int $status, string $operation, string $message, string $type, array $context, array $details ): void {
		$payload = array_merge(
			$context,
			array(
				'operation' => $operation,
				'status'    => $status,
				'type'      => $type,
				'message'   => Sanitizer::truncate( $message, 500 ),
			)
		);

		if ( array() !== $details ) {
			$payload['field_errors'] = array_slice( $details, 0, 10 );
		}

		if ( $status >= 500 || 401 === $status || 403 === $status ) {
			$this->logger->error( 'InPost API error.', $payload );

			return;
		}

		if ( 429 === $status ) {
			$this->logger->warning( 'InPost API rate limit reached.', $payload );

			return;
		}

		$this->logger->info( 'InPost API returned a client error.', $payload );
	}
}
