<?php
/**
 * Authentication exceptions.
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Auth;

defined( 'ABSPATH' ) || exit;

/**
 * Base class for authentication failures.
 *
 * The subclasses exist because callers must react differently, and conflating them is how an
 * integration ends up either spamming a dead endpoint or silently discarding a working credential:
 *
 *  - NotConnectedException   — never connected, or disconnected. Ask the merchant to connect.
 *  - ReauthRequiredException — the refresh token is permanently rejected (invalid_grant / 401). Tokens
 *                              are wiped; only a human can fix it. Never retry.
 *  - TransientAuthException  — the auth service is unreachable or 5xx. Tokens are KEPT. Retry later.
 */
abstract class AuthException extends \RuntimeException {

	/**
	 * A message safe to show a merchant.
	 */
	abstract public function user_message(): string;

	/**
	 * Whether retrying later could plausibly succeed without human action.
	 */
	public function is_retryable(): bool {
		return false;
	}
}
