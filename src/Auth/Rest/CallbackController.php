<?php
/**
 * OAuth2 redirect endpoint.
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Auth\Rest;

use Inpost\VonHalsky\Auth\AuthException;
use Inpost\VonHalsky\Auth\OAuth2Service;
use Inpost\VonHalsky\Log\Logger;

defined( 'ABSPATH' ) || exit;

/**
 * The endpoint InPost redirects the browser back to.
 *
 * Why a REST route and why unauthenticated
 * ----------------------------------------
 * The request arrives from InPost's identity provider via a browser redirect, frequently in a popup.
 * It cannot be assumed to carry an admin session, and it certainly cannot carry a WordPress nonce
 * (nonces are user-session-bound). So permission_callback returns true and CSRF protection comes from
 * the single-use `state` row instead — which is the correct primitive for this flow, and what both the
 * Magento module (a frontend-area controller) and the PrestaShop port (a front-office controller)
 * independently settled on.
 *
 * The response is a tiny HTML page that postMessages the outcome to the opener and closes itself, with
 * a plain redirect fallback for when there is no opener (blocked popup, Safari ITP severing
 * window.opener, or a human pasting the URL).
 *
 * Security details that matter:
 *  - postMessage targets the admin's exact origin, never '*'. Both source modules use '*', which leaks
 *    the authorisation outcome to any page that could have opened the popup.
 *  - Neither `code` nor `state` nor any token is ever placed in the fallback redirect URL.
 */
final class CallbackController {

	public const NAMESPACE = 'inpost-vonhalsky/v1';
	public const ROUTE     = '/oauth/callback';

	/**
	 * Constructor.
	 *
	 * @param OAuth2Service $oauth  OAuth2 service.
	 * @param Logger        $logger Logger.
	 */
	public function __construct(
		private OAuth2Service $oauth,
		private Logger $logger
	) {}

	/**
	 * Register the route.
	 */
	public function register(): void {
		register_rest_route(
			self::NAMESPACE,
			self::ROUTE,
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'handle' ),
				// Unauthenticated by necessity; see the class docblock.
				'permission_callback' => '__return_true',
				'args'                => array(
					'code'  => array( 'type' => 'string' ),
					'state' => array( 'type' => 'string' ),
					'error' => array( 'type' => 'string' ),
				),
			)
		);
	}

	/**
	 * Handle the redirect.
	 *
	 * @param \WP_REST_Request $request Request.
	 *
	 * @return void Always terminates by emitting HTML or redirecting.
	 */
	public function handle( \WP_REST_Request $request ): void {
		$error = (string) $request->get_param( 'error' );
		$code  = (string) $request->get_param( 'code' );
		$state = (string) $request->get_param( 'state' );

		// The IdP can decline before we ever see a code, e.g. the user pressed cancel.
		if ( '' !== $error ) {
			$this->logger->warning( 'OAuth2 provider returned an error.', array( 'error' => $error ) );
			$this->finish( false, 'provider_error', '' );

			return;
		}

		if ( '' === $code || '' === $state ) {
			$this->finish( false, 'missing_parameters', '' );

			return;
		}

		try {
			$context = $this->oauth->exchange_code( $code, $state );
			$this->finish( true, '', (string) $context['return_url'] );
		} catch ( AuthException $e ) {
			$this->logger->warning(
				'OAuth2 code exchange failed.',
				array( 'reason' => $e->getMessage() )
			);
			$this->finish( false, 'exchange_failed', '' );
		} catch ( \Throwable $e ) {
			$this->logger->error(
				'Unexpected error during OAuth2 code exchange.',
				array( 'exception' => $e->getMessage() )
			);
			$this->finish( false, 'unexpected_error', '' );
		}
	}

	/**
	 * Emit the result page and stop.
	 *
	 * @param bool   $success    Whether the authorisation completed.
	 * @param string $reason     Machine-readable failure slug.
	 * @param string $return_url Admin URL recorded when the flow began.
	 */
	private function finish( bool $success, string $reason, string $return_url ): void {
		$target_origin = $this->admin_origin();

		$fallback = $this->fallback_url( $success, $reason, $return_url );

		$payload = wp_json_encode(
			array(
				'type'   => $success ? 'inpost_vh_oauth_success' : 'inpost_vh_oauth_error',
				'reason' => $reason,
			)
		);

		$title = $success
			? __( 'Połączono z InPost', 'inpost-vonhalsky' )
			: __( 'Nie udało się połączyć', 'inpost-vonhalsky' );

		$body = $success
			? __( 'Autoryzacja zakończona pomyślnie. To okno można zamknąć.', 'inpost-vonhalsky' )
			: __( 'Autoryzacja nie została zakończona. Wróć do ustawień wtyczki i spróbuj ponownie.', 'inpost-vonhalsky' );

		nocache_headers();
		header( 'Content-Type: text/html; charset=utf-8' );
		// Deny framing: this page reports an auth outcome and has no business being embedded.
		header( 'X-Frame-Options: SAMEORIGIN' );
		header( 'Referrer-Policy: no-referrer' );
		status_header( 200 );

		?>
<!DOCTYPE html>
<html lang="<?php echo esc_attr( str_replace( '_', '-', get_locale() ) ); ?>">
<head>
	<meta charset="utf-8">
	<meta name="viewport" content="width=device-width, initial-scale=1">
	<meta name="robots" content="noindex,nofollow">
	<title><?php echo esc_html( $title ); ?></title>
	<style>
		body { font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
				margin: 0; padding: 3em 1.5em; text-align: center; color: #1d2327; background: #f0f0f1; }
		.box { max-width: 30em; margin: 0 auto; background: #fff; padding: 2em;
				border: 1px solid #c3c4c7; border-radius: 4px; }
		h1 { font-size: 1.3em; margin: 0 0 .75em; }
		p { margin: 0 0 1em; line-height: 1.6; }
		a { color: #2271b1; }
	</style>
</head>
<body>
	<div class="box">
		<h1><?php echo esc_html( $title ); ?></h1>
		<p><?php echo esc_html( $body ); ?></p>
		<p><a href="<?php echo esc_url( $fallback ); ?>"><?php esc_html_e( 'Wróć do ustawień', 'inpost-vonhalsky' ); ?></a></p>
	</div>
	<script>
	(function () {
		var payload = <?php echo $payload ? $payload : '{}'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- wp_json_encode output, inserted as a JS literal. ?>;
		var targetOrigin = <?php echo wp_json_encode( $target_origin ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- wp_json_encode output. ?>;
		var fallback = <?php echo wp_json_encode( $fallback ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- wp_json_encode output. ?>;

		var opener = null;
		try { opener = window.opener; } catch ( e ) { opener = null; }

		if ( opener && targetOrigin ) {
			try {
				// Exact origin, never '*'.
				opener.postMessage( payload, targetOrigin );
				window.setTimeout( function () { window.close(); }, 400 );
				return;
			} catch ( e ) { /* fall through to the redirect */ }
		}

		// No usable opener: navigate this window back to the admin.
		window.location.replace( fallback );
	}());
	</script>
</body>
</html>
		<?php

		exit;
	}

	/**
	 * The admin's origin, for postMessage targeting.
	 */
	private function admin_origin(): string {
		$parts = wp_parse_url( admin_url() );

		if ( ! is_array( $parts ) || ! isset( $parts['host'] ) ) {
			return '';
		}

		$origin = ( $parts['scheme'] ?? 'https' ) . '://' . $parts['host'];
		if ( isset( $parts['port'] ) ) {
			$origin .= ':' . $parts['port'];
		}

		return $origin;
	}

	/**
	 * Where to send the browser when postMessage is unavailable.
	 *
	 * Carries only an outcome flag and a slug — never a code, state or token.
	 *
	 * @param bool   $success    Outcome.
	 * @param string $reason     Failure slug.
	 * @param string $return_url Recorded admin URL.
	 */
	private function fallback_url( bool $success, string $reason, string $return_url ): string {
		$base = '' !== $return_url ? $return_url : admin_url( 'admin.php?page=inpost-vh-settings' );

		// Only ever redirect within this site.
		$base = wp_validate_redirect( $base, admin_url( 'admin.php?page=inpost-vh-settings' ) );

		$args = array( 'inpost_vh_oauth' => $success ? 'success' : 'error' );
		if ( ! $success && '' !== $reason ) {
			$args['inpost_vh_reason'] = $reason;
		}

		return add_query_arg( $args, $base );
	}
}
