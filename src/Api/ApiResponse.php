<?php
/**
 * Normalised API result.
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Api;

use Inpost\VonHalsky\Support\ModelData;

defined( 'ABSPATH' ) || exit;

/**
 * The single shape every API call returns.
 *
 * Magento's services all return ['success' => bool, 'data' => mixed, 'status_code' => int,
 * 'headers' => array] and roughly 35 call sites are written against it. Implementing ArrayAccess means
 * ported logic using $r['success'] / $r['data'] works unchanged while new code gets typed properties and
 * PHPStan coverage — which is why this is the most portability-relevant decision in the API layer.
 *
 * @implements \ArrayAccess<string, mixed>
 */
final class ApiResponse implements \ArrayAccess {

	/**
	 * Rate-limit information extracted from the response headers.
	 *
	 * @var array{limit:?int, remaining:?int, reset:?int, retry_after:?int}
	 */
	public array $rate_limit = array(
		'limit'       => null,
		'remaining'   => null,
		'reset'       => null,
		'retry_after' => null,
	);

	/**
	 * Constructor.
	 *
	 * @param bool                 $success       Whether the call succeeded.
	 * @param mixed                $data          Decoded payload or SDK model.
	 * @param int|null             $status_code   HTTP status.
	 * @param array<string, mixed> $headers       Response headers.
	 * @param string|null          $error         Human-readable error.
	 * @param string|null          $error_type    Machine-readable error category.
	 * @param array<mixed>         $error_details Field-level errors, when the API supplied them.
	 * @param bool                 $retryable     Whether retrying could plausibly succeed.
	 * @param int|null             $retry_after   Seconds to wait before retrying.
	 * @param string               $raw           Raw response body, truncated by the caller if needed.
	 */
	public function __construct(
		public bool $success,
		public mixed $data = null,
		public ?int $status_code = null,
		public array $headers = array(),
		public ?string $error = null,
		public ?string $error_type = null,
		public array $error_details = array(),
		public bool $retryable = false,
		public ?int $retry_after = null,
		public string $raw = ''
	) {}

	/**
	 * A success.
	 *
	 * @param mixed                $data    Payload.
	 * @param int|null             $status  HTTP status.
	 * @param array<string, mixed> $headers Headers.
	 * @param string               $raw     Raw body.
	 */
	public static function ok( mixed $data, ?int $status = 200, array $headers = array(), string $raw = '' ): self {
		$response = new self( true, $data, $status, $headers, null, null, array(), false, null, $raw );
		$response->extract_rate_limit();

		return $response;
	}

	/**
	 * A failure.
	 *
	 * @param string               $error      Human-readable error.
	 * @param string|null          $error_type Machine-readable category.
	 * @param int|null             $status     HTTP status.
	 * @param array<string, mixed> $headers    Headers.
	 * @param array<mixed>         $details    Field-level errors.
	 * @param bool                 $retryable  Whether a retry may help.
	 * @param string               $raw        Raw body.
	 */
	public static function fail(
		string $error,
		?string $error_type = null,
		?int $status = null,
		array $headers = array(),
		array $details = array(),
		bool $retryable = false,
		string $raw = ''
	): self {
		$response = new self( false, null, $status, $headers, $error, $error_type, $details, $retryable, null, $raw );
		$response->extract_rate_limit();
		$response->retry_after = $response->rate_limit['retry_after'];

		return $response;
	}

	/**
	 * Payload as an array, whatever came back.
	 *
	 * @return array<mixed>
	 */
	public function array_data(): array {

		if ( is_array( $this->data ) || is_object( $this->data ) ) {
			return ModelData::to_array( $this->data );
		}

		return array();
	}

	/**
	 * The `data` element of a paged envelope, or the payload itself when unwrapped.
	 *
	 * Both shapes occur across the API (orders are paged, events are not), so callers should not have
	 * to care.
	 *
	 * @return array<mixed>
	 */
	public function items(): array {
		$data = $this->array_data();

		if ( isset( $data['data'] ) && is_array( $data['data'] ) ) {
			return $data['data'];
		}

		return $data;
	}

	/**
	 * Total from a paged envelope, when present.
	 */
	public function total(): ?int {
		$data = $this->array_data();

		if ( isset( $data['page']['total'] ) && is_numeric( $data['page']['total'] ) ) {
			return (int) $data['page']['total'];
		}

		return null;
	}

	/**
	 * Whether a retry is worth attempting.
	 */
	public function is_retryable(): bool {
		return $this->retryable;
	}

	/**
	 * Legacy array shape, for anything that wants it verbatim.
	 *
	 * @return array<string, mixed>
	 */
	public function to_array(): array {
		return array(
			'success'       => $this->success,
			'data'          => $this->data,
			'status_code'   => $this->status_code,
			'headers'       => $this->headers,
			'error'         => $this->error,
			'error_type'    => $this->error_type,
			'error_details' => $this->error_details,
			'retryable'     => $this->retryable,
			'retry_after'   => $this->retry_after,
		);
	}

	/**
	 * Pull the rate-limit headers into $rate_limit.
	 *
	 * Header names are matched case-insensitively and values may arrive as arrays, because
	 * wp_remote_retrieve_headers() and Guzzle disagree about both.
	 */
	private function extract_rate_limit(): void {
		$map = array(
			'x-ratelimit-limit'     => 'limit',
			'x-ratelimit-remaining' => 'remaining',
			'x-ratelimit-reset'     => 'reset',
			'retry-after'           => 'retry_after',
		);

		foreach ( $this->headers as $name => $value ) {
			$key = strtolower( is_string( $name ) ? $name : (string) $name );

			if ( ! isset( $map[ $key ] ) ) {
				continue;
			}

			if ( is_array( $value ) ) {
				$value = reset( $value );
			}

			if ( is_numeric( $value ) ) {
				$this->rate_limit[ $map[ $key ] ] = (int) $value;
			}
		}
	}

	// ------------------------------------------------------------------ ArrayAccess

	/**
	 * Whether the decoded body has the given key.
	 *
	 * @param mixed $offset Key.
	 */
	public function offsetExists( mixed $offset ): bool {
		return array_key_exists( (string) $offset, $this->to_array() );
	}

	/**
	 * A value from the decoded body, or null when the key is absent.
	 *
	 * @param mixed $offset Key.
	 */
	public function offsetGet( mixed $offset ): mixed {
		return $this->to_array()[ (string) $offset ] ?? null;
	}

	/**
	 * Immutable.
	 *
	 * @param mixed $offset Key.
	 * @param mixed $value  Value.
	 *
	 * @throws \LogicException Always.
	 */
	public function offsetSet( mixed $offset, mixed $value ): void {
		throw new \LogicException( 'ApiResponse is immutable.' );
	}

	/**
	 * Immutable.
	 *
	 * @param mixed $offset Key.
	 *
	 * @throws \LogicException Always.
	 */
	public function offsetUnset( mixed $offset ): void {
		throw new \LogicException( 'ApiResponse is immutable.' );
	}
}
