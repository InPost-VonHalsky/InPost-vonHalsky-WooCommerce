<?php
/**
 * Connection actions.
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Admin\Post;

use Inpost\VonHalsky\Admin\Menu;
use Inpost\VonHalsky\Auth\AuthException;
use Inpost\VonHalsky\Auth\ConnectionManager;
use Inpost\VonHalsky\Auth\OAuth2Service;
use Inpost\VonHalsky\Log\Logger;
use Inpost\VonHalsky\Organization\OrganizationService;
use Inpost\VonHalsky\Support\AdminNotices;
use Inpost\VonHalsky\Support\Security;

defined( 'ABSPATH' ) || exit;

/**
 * Handlers behind admin-post.php for connect / disconnect / refresh organizations.
 *
 * Every handler follows the same order, without exception: capability, nonce, work, redirect, exit.
 *
 * Connect is a redirect target rather than a link built into the page, which keeps the client_id and the
 * state value out of the settings HTML entirely — they only ever exist in a Location header.
 */
final class AuthActions {

	/**
	 * Constructor.
	 *
	 * @param OAuth2Service       $oauth      OAuth2 service.
	 * @param ConnectionManager   $connection Connection manager.
	 * @param OrganizationService $orgs       Organizations.
	 * @param Logger              $logger     Logger.
	 */
	public function __construct(
		private OAuth2Service $oauth,
		private ConnectionManager $connection,
		private OrganizationService $orgs,
		private Logger $logger
	) {}

	/**
	 * Register the handlers.
	 */
	public function register(): void {
		add_action( 'admin_post_inpost_vh_connect', array( $this, 'connect' ) );
		add_action( 'admin_post_inpost_vh_disconnect', array( $this, 'disconnect' ) );
		add_action( 'admin_post_inpost_vh_refresh_organizations', array( $this, 'refresh_organizations' ) );
	}

	/**
	 * Begin the OAuth2 flow.
	 */
	public function connect(): void {
		Security::require_cap();
		Security::verify_nonce( 'inpost_vh_connect' );

		try {
			$url = $this->oauth->begin_authorization( Menu::url( Menu::PAGE_SETTINGS ) );
		} catch ( AuthException $e ) {
			AdminNotices::error( $e->user_message() );
			$this->logger->warning( 'Could not start authorisation.', array( 'reason' => $e->getMessage() ) );

			$this->back();
		}

		// Off-site redirect, so wp_safe_redirect() would refuse it — wp_redirect() with a URL we built
		// ourselves from configuration is correct here.
		wp_redirect( $url ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- deliberate off-site redirect to the configured InPost authorisation service.
		exit;
	}

	/**
	 * Clear the stored tokens.
	 */
	public function disconnect(): void {
		Security::require_cap();
		Security::verify_nonce( 'inpost_vh_disconnect' );

		$this->connection->disconnect();

		AdminNotices::success(
			__( 'Rozłączono z InPost. Tokeny zostały usunięte lokalnie — autoryzacja po stronie InPost pozostaje aktywna.', 'inpost-vonhalsky' )
		);

		$this->back();
	}

	/**
	 * Re-read the organization list.
	 *
	 * Synchronous rather than queued: it is one ~1s call, and the merchant is looking at the dropdown
	 * they expect it to populate. Debounced so a double click does not double-call.
	 */
	public function refresh_organizations(): void {
		Security::require_cap();
		Security::verify_nonce( 'inpost_vh_refresh_organizations' );

		$debounce = 'inpost_vh_orgs_refresh_lock';

		if ( false !== get_transient( $debounce ) ) {
			AdminNotices::info( __( 'Lista organizacji była właśnie odświeżana.', 'inpost-vonhalsky' ) );

			$this->back();
		}

		set_transient( $debounce, '1', 10 );

		$count = $this->orgs->sync_all();

		if ( false === $count ) {
			AdminNotices::error( __( 'Nie udało się zapisać listy organizacji. Szczegóły znajdują się w logu WooCommerce.', 'inpost-vonhalsky' ) );
		} elseif ( 0 === $count ) {
			AdminNotices::warning(
				__( 'Nie udało się pobrać organizacji. Sprawdź połączenie i uprawnienia konta w InPost — szczegóły w logach WooCommerce.', 'inpost-vonhalsky' )
			);
		} else {
			AdminNotices::success(
				sprintf(
					/* translators: %d: number of organizations */
					_n( 'Pobrano %d organizację.', 'Pobrano %d organizacji.', $count, 'inpost-vonhalsky' ),
					$count
				)
			);
		}

		$this->back();
	}

	/**
	 * Redirect back to the settings screen and stop.
	 *
	 * @param array<string, mixed> $args Extra query args.
	 */
	private function back( array $args = array() ): never {
		wp_safe_redirect( Menu::url( Menu::PAGE_SETTINGS, $args ) );
		exit;
	}
}
