<?php
/**
 * OAuth2 Authorization Code + PKCE.
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Auth;

use Inpost\VonHalsky\Config\Settings;
use Inpost\VonHalsky\Log\Logger;
use Inpost\VonHalsky\Log\Sanitizer;

defined( 'ABSPATH' ) || exit;

/**
 * Builds the authorisation URL and performs the token calls.
 *
 * Implementation notes
 * --------------------
 * PKCE (S256) is generated here rather than via league/oauth2-client. Both source modules pull in that
 * library and then use almost none of it — they build the authorize URL with it, pass clientSecret as
 * '' so it cannot perform the token call, and then issue the token request by hand anyway. The parts
 * actually needed are a random verifier and one sha256, so implementing them directly removes a
 * dependency that would otherwise have to be bundled and PHP-Scoper-prefixed for ~15 lines of value.
 *
 * The token calls use wp_remote_post() rather than the plugin's own HttpClient, deliberately: HttpClient
 * attaches a bearer token from this class, so depending on it here would be circular.
 *
 * Both calls authenticate with HTTP Basic (client_id:client_secret) and send the credentials in the
 * header, never in the body — matching what the InPost token endpoint expects and what both source
 * modules do.
 */
final class OAuth2Service {

	/**
	 * Scopes requested. Copied verbatim from the Magento module.
	 */
	public const SCOPES = 'api:categories:read api:offers:read api:offers:write api:orders:read api:orders:write';

	/**
	 * Constructor.
	 *
	 * @param Settings   $settings   Settings.
	 * @param TokenStore $tokens    Token store.
	 * @param PkceStore  $pkce       PKCE store.
	 * @param Logger     $logger     Logger.
	 */
	public function __construct(
		private Settings $settings,
		private TokenStore $tokens,
		private PkceStore $pkce,
		private Logger $logger
	) {}

	/**
	 * The redirect URI registered with InPost.
	 *
	 * A REST route, so it works without an admin session, without a nonce, and without depending on the
	 * admin being reachable at a particular path. This must match the registered URI byte for byte.
	 */
	public function redirect_uri(): string {
		/**
		 * Filter the OAuth2 redirect URI.
		 *
		 * Useful when the site is reached through a tunnel or a reverse proxy whose external hostname
		 * differs from home_url().
		 *
		 * @param string $uri Redirect URI.
		 */
		return (string) apply_filters(
			'inpost_vh_oauth_redirect_uri',
			rest_url( 'inpost-vonhalsky/v1/oauth/callback' )
		);
	}

	/**
	 * Start an authorisation.
	 *
	 * @param string $return_url Admin URL to return to when postMessage is unavailable.
	 *
	 * @return string The URL to send the browser to.
	 *
	 * @throws NotConnectedException When the client credentials or the authorisation URL are not configured.
	 * @throws TransientAuthException When the PKCE state cannot be persisted.
	 */
	public function begin_authorization( string $return_url ): string {
		$client_id = $this->settings->client_id();
		$secret    = $this->settings->client_secret();

		if ( '' === $client_id || '' === $secret ) {
			throw new NotConnectedException( 'client_id or client_secret is not configured' );
		}

		if ( '' === $this->settings->auth_url() ) {
			throw new NotConnectedException( 'authorization service URL is not configured' );
		}

		$verifier  = self::generate_code_verifier();
		$challenge = self::code_challenge( $verifier );
		$state     = self::generate_state();

		if ( ! $this->pkce->put( $state, $verifier, $return_url, get_current_user_id() ) ) {
			throw new TransientAuthException( 'could not persist PKCE state' );
		}

		$url = add_query_arg(
			array(
				'response_type'         => 'code',
				'client_id'             => rawurlencode( $client_id ),
				'redirect_uri'          => rawurlencode( $this->redirect_uri() ),
				'scope'                 => rawurlencode( self::SCOPES ),
				'state'                 => rawurlencode( $state ),
				'code_challenge'        => rawurlencode( $challenge ),
				'code_challenge_method' => 'S256',
			),
			$this->settings->auth_url()
		);

		$this->logger->info(
			'Starting OAuth2 authorisation.',
			array(
				'redirect_uri'         => $this->redirect_uri(),
				'state_preview'        => substr( $state, 0, 8 ),
				'code_verifier_length' => strlen( $verifier ),
			)
		);

		return $url;
	}

	/**
	 * Exchange an authorisation code for tokens.
	 *
	 * Failures of the token call itself propagate out of request_tokens() as AuthException subclasses.
	 *
	 * @param string $code  Authorisation code.
	 * @param string $state State from the callback.
	 *
	 * @return array{return_url:string, user_id:int} Context recorded when the flow began.
	 *
	 * @throws NotConnectedException When the state is unknown, expired or already spent.
	 */
	public function exchange_code( string $code, string $state ): array {
		$context = $this->pkce->take( $state );

		if ( null === $context ) {
			// Unknown, expired or replayed state. Deliberately indistinguishable to the caller: telling
			// an attacker which of those it was is free information.
			$this->logger->warning(
				'OAuth2 callback rejected: unknown or expired state.',
				array( 'state_preview' => substr( $state, 0, 8 ) )
			);

			throw new NotConnectedException( 'invalid or expired OAuth2 state' );
		}

		$tokens = $this->request_tokens(
			array(
				'grant_type'    => 'authorization_code',
				'code'          => $code,
				'redirect_uri'  => $this->redirect_uri(),
				'code_verifier' => $context['code_verifier'],
			)
		);

		$this->tokens->save( $tokens );

		$this->logger->info(
			'OAuth2 authorisation completed.',
			array(
				'expires_in'        => $tokens->expires_in(),
				'has_refresh_token' => $tokens->has_refresh_token(),
				'scope'             => $tokens->scope,
			)
		);

		/**
		 * Fires after a successful connection.
		 */
		do_action( 'inpost_vh_connected' );

		return array(
			'return_url' => $context['return_url'],
			'user_id'    => $context['user_id'],
		);
	}

	/**
	 * Refresh the access token.
	 *
	 * A permanent rejection or an unavailable service surfaces as ReauthRequiredException or
	 * TransientAuthException out of request_tokens(), not from here.
	 *
	 * @param string $refresh_token The refresh token to spend.
	 *
	 * @return TokenSet New tokens.
	 *
	 * @throws NotConnectedException When there is no refresh token to spend.
	 */
	public function refresh( string $refresh_token ): TokenSet {
		if ( '' === $refresh_token ) {
			throw new NotConnectedException( 'no refresh token available' );
		}

		$tokens = $this->request_tokens(
			array(
				'grant_type'    => 'refresh_token',
				'refresh_token' => $refresh_token,
			)
		);

		// InPost rotates refresh tokens, but a response that omits one means "keep using the current
		// one". Carrying it forward here is what stops the next refresh from failing.
		if ( ! $tokens->has_refresh_token() ) {
			$tokens = $tokens->with_refresh_token( $refresh_token );
		}

		$this->tokens->save( $tokens );

		return $tokens;
	}

	/**
	 * Perform a token-endpoint call.
	 *
	 * @param array<string, string> $body Form fields.
	 *
	 * @return TokenSet
	 *
	 * @throws NotConnectedException When the client credentials are not configured.
	 * @throws ReauthRequiredException When the endpoint rejects the credentials permanently.
	 * @throws TransientAuthException When the endpoint is unreachable or fails temporarily.
	 */
	private function request_tokens( array $body ): TokenSet {
		$client_id = $this->settings->client_id();
		$secret    = $this->settings->client_secret();
		$url       = $this->settings->token_url();

		if ( '' === $client_id || '' === $secret ) {
			throw new NotConnectedException( 'client credentials are not configured' );
		}

		$args = array(
			'timeout'     => 20,
			'redirection' => 0,
			'sslverify'   => true,
			'headers'     => array(
				'Authorization' => 'Basic ' . base64_encode( $client_id . ':' . $secret ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- RFC 7617 HTTP Basic auth encoding, not obfuscating code.
				'Content-Type'  => 'application/x-www-form-urlencoded',
				'Accept'        => 'application/json',
				'User-Agent'    => $this->user_agent(),
			),
			'body'        => $body,
		);

		$response = wp_remote_post( $url, $args );

		if ( is_wp_error( $response ) ) {
			$this->logger->warning(
				'Token endpoint unreachable.',
				array(
					'grant_type' => $body['grant_type'] ?? '',
					'wp_error'   => $response->get_error_message(),
				)
			);

			throw new TransientAuthException( 'token endpoint unreachable: ' . $response->get_error_message() );
		}

		$status = (int) wp_remote_retrieve_response_code( $response );
		$raw    = (string) wp_remote_retrieve_body( $response );
		$json   = json_decode( $raw, true );
		$json   = is_array( $json ) ? $json : array();

		if ( 200 === $status ) {
			$tokens = TokenSet::from_response( $json );

			if ( null === $tokens ) {
				$this->logger->error(
					'Token endpoint returned 200 without an access token.',
					array( 'keys' => array_keys( $json ) )
				);

				throw new TransientAuthException( 'token response contained no access_token' );
			}

			return $tokens;
		}

		$error       = isset( $json['error'] ) && is_scalar( $json['error'] ) ? (string) $json['error'] : '';
		$description = isset( $json['error_description'] ) && is_scalar( $json['error_description'] )
			? (string) $json['error_description']
			: '';

		/*
		 * Only the structured error fields are logged, truncated. Magento logs the full raw response
		 * body AND the client_id on this exact path, which puts a credential-adjacent value into a log
		 * file that any shop manager can download.
		 */
		$log_context = array(
			'grant_type'        => $body['grant_type'] ?? '',
			'status'            => $status,
			'error'             => $error,
			'error_description' => Sanitizer::truncate( $description, 200 ),
		);

		// invalid_grant and 401 are permanent: the credential itself is rejected, and retrying spends
		// nothing but time. Anything else may be transient.
		$permanent = ( 'invalid_grant' === $error ) || ( 401 === $status );

		if ( $permanent ) {
			$this->logger->error( 'Token endpoint permanently rejected the credentials.', $log_context );

			// Wipe first: InPost has already invalidated the rotated token, so keeping it guarantees
			// every subsequent request repeats a call that cannot succeed.
			$this->tokens->clear( '' !== $error ? $error : 'http_' . $status );

			/**
			 * Fires when the merchant must reconnect.
			 *
			 * @param string $reason Machine-readable reason.
			 */
			do_action( 'inpost_vh_reauth_required', $error );

			throw new ReauthRequiredException( 'refresh rejected: ' . ( '' !== $error ? $error : 'HTTP ' . $status ) );
		}

		$this->logger->warning( 'Token endpoint returned an error.', $log_context );

		throw new TransientAuthException( 'token endpoint error: HTTP ' . $status . ' ' . $error );
	}

	/**
	 * Generate a PKCE code verifier.
	 *
	 * RFC 7636: 43-128 characters from the unreserved set. 32 random bytes base64url-encoded gives 43.
	 */
	public static function generate_code_verifier(): string {
		return self::base64url( random_bytes( 32 ) );
	}

	/**
	 * S256 code challenge for a verifier.
	 *
	 * @param string $verifier Code verifier.
	 */
	public static function code_challenge( string $verifier ): string {
		return self::base64url( hash( 'sha256', $verifier, true ) );
	}

	/**
	 * Generate a state value.
	 */
	public static function generate_state(): string {
		return self::base64url( random_bytes( 24 ) );
	}

	/**
	 * Base64url encoding without padding, as required by RFC 7636.
	 *
	 * @param string $raw Raw bytes.
	 */
	private static function base64url( string $raw ): string {
		return rtrim( strtr( base64_encode( $raw ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- RFC 7636 PKCE code-challenge encoding, not obfuscating code.
	}

	/**
	 * User agent for auth calls.
	 */
	private function user_agent(): string {
		$agent = 'WooCommerce-InPost-VonHalsky/' . INPOST_VH_VERSION;

		return $this->settings->is_test_mode() ? $agent . ' (test-mode)' : $agent;
	}
}
