<?php
/**
 * Re-authorisation required.
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Auth;

defined( 'ABSPATH' ) || exit;

/**
 * The refresh token was permanently rejected.
 *
 * Thrown on error=invalid_grant or HTTP 401 from the token endpoint. Tokens have already been wiped by
 * the time this is thrown, because InPost rotates refresh tokens on use: keeping a token the server has
 * rejected would mean every subsequent request re-attempts a credential that can never work again.
 *
 * Never retryable. A human has to reconnect.
 */
final class ReauthRequiredException extends AuthException {

	/**
	 * Merchant-facing message.
	 */
	public function user_message(): string {
		return __( 'Autoryzacja InPost wygasła lub została unieważniona. Połącz się ponownie w ustawieniach wtyczki.', 'inpost-vonhalsky' );
	}
}
