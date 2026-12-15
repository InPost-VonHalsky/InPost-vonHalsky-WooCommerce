<?php
/**
 * OAuth2 token value object.
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Auth;

defined( 'ABSPATH' ) || exit;

/**
 * An access/refresh token pair with its expiry.
 *
 * Immutable and free of WordPress dependencies, so the parsing rules — which are where subtle bugs
 * live — are unit-testable in isolation.
 */
final class TokenSet {

	/**
	 * Access-token lifetime assumed when the server does not say.
	 *
	 * 540 seconds (9 minutes) is Magento's constant, and it matches what the InPost token endpoint
	 * issues in practice.
	 */
	public const DEFAULT_LIFETIME = 540;

	/**
	 * Seconds of slack applied when deciding whether a token is still usable.
	 *
	 * A token that expires during the request that used it produces a 401 that looks like a
	 * credential problem. 30 seconds covers a slow API call plus modest clock skew.
	 */
	public const EXPIRY_SKEW = 30;

	/**
	 * Nominal refresh-token lifetime, for display only. The server is authoritative.
	 */
	public const REFRESH_LIFETIME = 30 * DAY_IN_SECONDS;

	/**
	 * Constructor.
	 *
	 * @param string $access_token  Access token.
	 * @param int    $expires_at    Unix timestamp of expiry.
	 * @param string $refresh_token Refresh token; may be empty if the server did not rotate it.
	 * @param string $scope         Granted scope.
	 * @param string $token_type    Token type, normally "Bearer".
	 */
	public function __construct(
		public readonly string $access_token,
		public readonly int $expires_at,
		public readonly string $refresh_token = '',
		public readonly string $scope = '',
		public readonly string $token_type = 'Bearer'
	) {}

	/**
	 * Build from a decoded token-endpoint response.
	 *
	 * @param array<string, mixed> $response Decoded JSON.
	 * @param int                  $now      Current time, injectable for tests.
	 *
	 * @return self|null Null when the response carries no access token.
	 */
	public static function from_response( array $response, int $now = 0 ): ?self {
		$now = $now > 0 ? $now : time();

		$access = isset( $response['access_token'] ) && is_scalar( $response['access_token'] )
			? trim( (string) $response['access_token'] )
			: '';

		if ( '' === $access ) {
			return null;
		}

		$expires_in = isset( $response['expires_in'] ) && is_numeric( $response['expires_in'] )
			? (int) $response['expires_in']
			: self::DEFAULT_LIFETIME;

		// Guard both ends. A zero or negative value would make the token instantly stale and cause a
		// refresh storm; an absurdly large one would keep a dead token in play for days.
		if ( $expires_in <= 0 || $expires_in > 30 * DAY_IN_SECONDS ) {
			$expires_in = self::DEFAULT_LIFETIME;
		}

		$refresh = isset( $response['refresh_token'] ) && is_scalar( $response['refresh_token'] )
			? trim( (string) $response['refresh_token'] )
			: '';

		return new self(
			$access,
			$now + $expires_in,
			$refresh,
			isset( $response['scope'] ) && is_scalar( $response['scope'] ) ? (string) $response['scope'] : '',
			isset( $response['token_type'] ) && is_scalar( $response['token_type'] ) ? (string) $response['token_type'] : 'Bearer'
		);
	}

	/**
	 * Whether the access token is still usable, accounting for skew.
	 *
	 * @param int $now Current time, injectable for tests.
	 */
	public function is_valid( int $now = 0 ): bool {
		$now = $now > 0 ? $now : time();

		return '' !== $this->access_token && $this->expires_at - self::EXPIRY_SKEW > $now;
	}

	/**
	 * Seconds until expiry; negative once expired.
	 *
	 * @param int $now Current time, injectable for tests.
	 */
	public function expires_in( int $now = 0 ): int {
		$now = $now > 0 ? $now : time();

		return $this->expires_at - $now;
	}

	/**
	 * Whether the server rotated the refresh token in this response.
	 */
	public function has_refresh_token(): bool {
		return '' !== $this->refresh_token;
	}

	/**
	 * Copy with a different refresh token.
	 *
	 * Used when the server omits refresh_token on a refresh response, meaning "keep using the one you
	 * have". Silently dropping it in that case would break the next refresh.
	 *
	 * @param string $refresh_token Refresh token to carry forward.
	 */
	public function with_refresh_token( string $refresh_token ): self {
		return new self( $this->access_token, $this->expires_at, $refresh_token, $this->scope, $this->token_type );
	}
}
