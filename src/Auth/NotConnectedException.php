<?php
/**
 * Not connected.
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Auth;

defined( 'ABSPATH' ) || exit;

/**
 * No usable credentials: never connected, or explicitly disconnected.
 */
final class NotConnectedException extends AuthException {

	/**
	 * Merchant-facing message.
	 */
	public function user_message(): string {
		return __( 'Brak połączenia z InPost. Przejdź do ustawień i użyj przycisku „Połącz z InPost”.', 'inpost-vonhalsky' );
	}
}
