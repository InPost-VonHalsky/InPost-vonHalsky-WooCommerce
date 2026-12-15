<?php
/**
 * Admin notices.
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Deferred, per-user admin notices.
 *
 * The WordPress admin has no session, and every state-changing handler here ends in a redirect, so a
 * notice queued during the POST has to survive to the following GET. A per-user transient is the
 * standard answer; notices are consumed on first render so they cannot repeat.
 */
final class AdminNotices {

	private const TRANSIENT_PREFIX = 'inpost_vh_notices_';
	private const TTL              = 120;

	/**
	 * Queue a success notice.
	 *
	 * @param string $message Already-translated message.
	 */
	public static function success( string $message ): void {
		self::add( $message, 'success' );
	}

	/**
	 * Queue a warning notice.
	 *
	 * @param string $message Already-translated message.
	 */
	public static function warning( string $message ): void {
		self::add( $message, 'warning' );
	}

	/**
	 * Queue an error notice.
	 *
	 * @param string $message Already-translated message.
	 */
	public static function error( string $message ): void {
		self::add( $message, 'error' );
	}

	/**
	 * Queue an informational notice.
	 *
	 * @param string $message Already-translated message.
	 */
	public static function info( string $message ): void {
		self::add( $message, 'info' );
	}

	/**
	 * Queue a notice.
	 *
	 * @param string   $message Already-translated message. Limited HTML is allowed.
	 * @param string   $type    success|warning|error|info.
	 * @param string[] $details Optional bullet list.
	 */
	public static function add( string $message, string $type = 'info', array $details = array() ): void {
		$user_id = get_current_user_id();
		if ( 0 === $user_id ) {
			return;
		}

		$key      = self::TRANSIENT_PREFIX . $user_id;
		$existing = get_transient( $key );
		$existing = is_array( $existing ) ? $existing : array();

		$existing[] = array(
			'message' => $message,
			'type'    => in_array( $type, array( 'success', 'warning', 'error', 'info' ), true ) ? $type : 'info',
			'details' => array_values( array_map( 'strval', $details ) ),
		);

		set_transient( $key, $existing, self::TTL );
	}

	/**
	 * Render and clear queued notices.
	 */
	public function render(): void {
		$user_id = get_current_user_id();
		if ( 0 === $user_id ) {
			return;
		}

		$key     = self::TRANSIENT_PREFIX . $user_id;
		$notices = get_transient( $key );

		if ( ! is_array( $notices ) || array() === $notices ) {
			return;
		}

		delete_transient( $key );

		foreach ( $notices as $notice ) {
			if ( ! is_array( $notice ) || ! isset( $notice['message'] ) ) {
				continue;
			}

			printf(
				'<div class="notice notice-%s is-dismissible"><p>%s</p>',
				esc_attr( (string) ( $notice['type'] ?? 'info' ) ),
				wp_kses_post( (string) $notice['message'] )
			);

			$details = isset( $notice['details'] ) && is_array( $notice['details'] ) ? $notice['details'] : array();
			if ( array() !== $details ) {
				echo '<ul style="list-style:disc;margin:0 0 .5em 2em">';
				foreach ( $details as $detail ) {
					echo '<li>' . wp_kses_post( (string) $detail ) . '</li>';
				}
				echo '</ul>';
			}

			echo '</div>';
		}
	}
}
