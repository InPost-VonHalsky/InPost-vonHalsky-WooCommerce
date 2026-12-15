<?php
/**
 * Temporary authentication failure.
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Auth;

defined( 'ABSPATH' ) || exit;

/**
 * The authorisation service could not be reached, or returned a server error.
 *
 * Tokens are deliberately KEPT. Discarding a valid refresh token because the network blipped would
 * turn a 30-second outage into a manual reconnection.
 */
final class TransientAuthException extends AuthException {

	/**
	 * Merchant-facing message.
	 */
	public function user_message(): string {
		return __( 'Usługa autoryzacji InPost jest chwilowo niedostępna. Spróbuj ponownie za kilka minut.', 'inpost-vonhalsky' );
	}

	/**
	 * Retryable.
	 */
	public function is_retryable(): bool {
		return true;
	}
}
