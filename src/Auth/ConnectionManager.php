<?php
/**
 * Access-token acquisition.
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Auth;

use Inpost\VonHalsky\Config\Settings;
use Inpost\VonHalsky\Log\Logger;
use Inpost\VonHalsky\Log\Sanitizer;
use Inpost\VonHalsky\Support\Lock;

defined( 'ABSPATH' ) || exit;

/**
 * The single entry point for "give me a usable access token".
 *
 * Everything that calls the API goes through access_token(). The interesting part is what happens when
 * the token has expired, because InPost rotates refresh tokens (spending one invalidates it and returns
 * a replacement). Two workers refreshing concurrently is therefore not a wasted request — it is a
 * broken integration: the loser presents a token the server has already retired, gets invalid_grant,
 * and the naive response to that is to wipe the credentials of a shop whose setup was fine.
 *
 * WordPress makes concurrent refreshes likely rather than exotic: Action Scheduler runs several
 * batches, admin-ajax fires alongside them, WP-CLI may be running, and each is a separate PHP process
 * with its own option cache.
 *
 * The sequence:
 *
 *   1. Fast path — a cached token that is still valid (minus 30s skew) is returned immediately.
 *   2. Acquire the refresh lock (atomic INSERT into wp_options; see Support\Lock for why not flock).
 *      A caller that cannot get it waits briefly and re-reads, because the holder is about to publish
 *      a fresh token.
 *   3. Having got the lock, RE-READ from the database uncached. Another worker may have refreshed
 *      while we queued, in which case there is nothing to do. Skipping this step is what makes the
 *      lock necessary but not sufficient.
 *   4. Refresh, using the refresh token read uncached.
 *   5. Release.
 */
final class ConnectionManager {

	/**
	 * Lock name for the refresh critical section.
	 */
	private const LOCK = 'oauth_refresh';

	/**
	 * How long the lock may be held before it is considered abandoned.
	 *
	 * Comfortably longer than the 20s token-request timeout, short enough that a killed worker does not
	 * block refreshes for long.
	 */
	private const LOCK_TTL = 60;

	/**
	 * How long to wait for another worker's refresh, and how often to look.
	 */
	private const WAIT_TOTAL_MS = 10000;
	private const WAIT_STEP_MS  = 200;

	/**
	 * Request-scoped memo, so one request never refreshes twice.
	 *
	 * @var TokenSet|null
	 */
	private ?TokenSet $memo = null;

	/**
	 * Constructor.
	 *
	 * @param Settings      $settings Settings.
	 * @param TokenStore    $tokens   Token store.
	 * @param OAuth2Service $oauth    OAuth2 service.
	 * @param Lock          $lock     Mutex.
	 * @param Logger        $logger   Logger.
	 */
	public function __construct(
		private Settings $settings,
		private TokenStore $tokens,
		private OAuth2Service $oauth,
		private Lock $lock,
		private Logger $logger
	) {}

	/**
	 * A usable access token.
	 *
	 * @throws NotConnectedException When there are no credentials at all.
	 * @throws ReauthRequiredException When the refresh token is permanently rejected.
	 * @throws TransientAuthException When refreshing failed for a recoverable reason.
	 */
	public function access_token(): string {
		if ( null !== $this->memo && $this->memo->is_valid() ) {
			return $this->memo->access_token;
		}

		if ( $this->settings->is_disabled() ) {
			throw new NotConnectedException( 'integration is switched off (organization_id = disabled)' );
		}

		if ( $this->tokens->reauth_required() ) {
			throw new ReauthRequiredException( 'a previous refresh was permanently rejected' );
		}

		// 1. Fast path.
		$current = $this->tokens->get();
		if ( null !== $current && $current->is_valid() ) {
			$this->memo = $current;

			return $current->access_token;
		}

		if ( $this->tokens->is_undecryptable() ) {
			throw new ReauthRequiredException( 'stored tokens cannot be decrypted with the current key' );
		}

		// 2. Serialise the refresh.
		if ( ! $this->lock->acquire( self::LOCK, self::LOCK_TTL ) ) {
			$waited = $this->wait_for_other_worker();

			if ( null !== $waited ) {
				$this->memo = $waited;

				return $waited->access_token;
			}

			// The holder neither published a token nor released in time. Reporting this as transient is
			// correct: the caller should retry rather than start a competing refresh.
			throw new TransientAuthException( 'another process is refreshing the token and did not finish in time' );
		}

		try {
			// 3. Re-read uncached — the whole reason the lock is not sufficient on its own.
			$fresh = $this->tokens->get_uncached();
			if ( null !== $fresh && $fresh->is_valid() ) {
				$this->memo = $fresh;

				return $fresh->access_token;
			}

			// 4. Refresh with the uncached refresh token.
			$refresh_token = $this->tokens->refresh_token_uncached();

			if ( '' === $refresh_token ) {
				throw new NotConnectedException( 'no refresh token stored' );
			}

			$this->logger->info(
				'Refreshing the InPost access token.',
				array( 'refresh_token' => Sanitizer::mask_token( $refresh_token ) )
			);

			$tokens     = $this->oauth->refresh( $refresh_token );
			$this->memo = $tokens;

			return $tokens->access_token;
		} finally {
			// 5. Always release, including on the exception paths above.
			$this->lock->release( self::LOCK );
		}
	}

	/**
	 * A usable access token, or null instead of an exception.
	 *
	 * For callers that only want to know whether the integration is live — a status screen must not
	 * explode because a shop is not connected yet.
	 */
	public function try_access_token(): ?string {
		try {
			return $this->access_token();
		} catch ( AuthException $e ) {
			return null;
		}
	}

	/**
	 * Whether the integration currently has usable credentials.
	 */
	public function is_connected(): bool {
		return null !== $this->try_access_token();
	}

	/**
	 * A summary safe to render in the admin or return over AJAX.
	 *
	 * Deliberately never includes a token, not even a preview: Magento's equivalent returns the full
	 * access token plus a refresh-token preview, the organization id and the client_id to the browser.
	 *
	 * @return array<string, mixed>
	 */
	public function status(): array {
		$configured = '' !== $this->settings->client_id() && '' !== $this->settings->client_secret();
		$stored     = $this->tokens->get();

		$status = array(
			'configured'        => $configured,
			'connected'         => false,
			'expires_in'        => null,
			'has_refresh_token' => $this->tokens->has_refresh_token(),
			'reauth_required'   => $this->tokens->reauth_required(),
			'undecryptable'     => $this->tokens->is_undecryptable(),
			'connected_at'      => $this->tokens->connected_at(),
			'scope'             => null !== $stored ? $stored->scope : '',
			'message'           => '',
		);

		if ( ! $configured ) {
			$status['message'] = __( 'Uzupełnij Client ID i Client Secret, następnie połącz się z InPost.', 'inpost-vonhalsky' );

			return $status;
		}

		if ( $status['undecryptable'] ) {
			$status['message'] = __( 'Zapisane dane logowania nie mogą zostać odszyfrowane — najprawdopodobniej zmieniły się klucze bezpieczeństwa WordPressa (salts). Połącz się ponownie.', 'inpost-vonhalsky' );

			return $status;
		}

		if ( $status['reauth_required'] ) {
			$status['message'] = __( 'Autoryzacja została unieważniona przez InPost. Połącz się ponownie.', 'inpost-vonhalsky' );

			return $status;
		}

		try {
			$this->access_token();
			$token = $this->tokens->get();

			$status['connected']  = true;
			$status['expires_in'] = null !== $token ? $token->expires_in() : null;
			$status['message']    = __( 'Połączono z InPost.', 'inpost-vonhalsky' );
		} catch ( AuthException $e ) {
			$status['message'] = $e->user_message();
			$this->logger->info( 'Connection status check failed.', array( 'reason' => $e->getMessage() ) );
		}

		return $status;
	}

	/**
	 * Disconnect.
	 *
	 * There is no token-revocation endpoint, so this is local only — the UI says so rather than
	 * implying the authorisation was withdrawn at InPost.
	 */
	public function disconnect(): void {
		$this->tokens->clear( 'manual' );
		$this->memo = null;

		$this->logger->info( 'Disconnected from InPost (local tokens cleared).' );

		/**
		 * Fires after the merchant disconnects.
		 */
		do_action( 'inpost_vh_disconnected' );
	}

	/**
	 * Forget the memoised token. Used after a 401 so the next call refreshes.
	 */
	public function invalidate(): void {
		$this->memo = null;
		$this->tokens->clear_access_token();
	}

	/**
	 * Wait for the lock holder to publish a fresh token.
	 *
	 * Polls the database uncached, because the point is to observe another process's write.
	 *
	 * @return TokenSet|null Null when nothing usable appeared in time.
	 */
	private function wait_for_other_worker(): ?TokenSet {
		$deadline = microtime( true ) + ( self::WAIT_TOTAL_MS / 1000 );

		while ( microtime( true ) < $deadline ) {
			usleep( self::WAIT_STEP_MS * 1000 );

			$tokens = $this->tokens->get_uncached();
			if ( null !== $tokens && $tokens->is_valid() ) {
				return $tokens;
			}

			// If the holder finished without producing a token (e.g. it hit invalid_grant), stop waiting
			// and let the caller see the real state rather than burning the full timeout.
			if ( $this->tokens->reauth_required() ) {
				return null;
			}
		}

		return null;
	}
}
