<?php
/**
 * Readiness checks that gate the admin screens.
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Api;

use Inpost\VonHalsky\Auth\ConnectionManager;
use Inpost\VonHalsky\Config\Settings;
use Inpost\VonHalsky\Db\Schema;

defined( 'ABSPATH' ) || exit;

/**
 * Answers "is there any point rendering this screen yet?".
 *
 * The mapping and offer screens are useless before the category tree has been imported, and showing an
 * empty tree with no explanation is the single most common source of "the plugin is broken" reports.
 * Ported from Magento's ApiConnectionValidator, which exists for exactly that reason.
 */
final class ApiConnectionValidator {

	public const STATUS_NOT_CONFIGURED = 'not_configured';
	public const STATUS_UNAVAILABLE    = 'api_unavailable';
	public const STATUS_AWAITING       = 'awaiting_import';
	public const STATUS_READY          = 'ready';

	private const PROBE_TRANSIENT = 'inpost_vh_api_probe';
	private const PROBE_TTL       = 60;

	/**
	 * Constructor.
	 *
	 * @param Settings          $settings   Settings.
	 * @param ConnectionManager $auth       Connection manager.
	 * @param CategoriesService $categories Categories service.
	 */
	public function __construct(
		private Settings $settings,
		private ConnectionManager $auth,
		private CategoriesService $categories
	) {}

	/**
	 * Whether there is enough configuration to try an API call.
	 */
	public function is_configured(): bool {
		return $this->settings->is_configured();
	}

	/**
	 * Whether the API answers.
	 *
	 * Result is cached for a minute: this is called from screen renders, and an uncached probe would add
	 * a network round trip to every page load.
	 *
	 * @param bool $force Bypass the cache.
	 */
	public function can_connect( bool $force = false ): bool {
		if ( ! $force ) {
			$cached = get_transient( self::PROBE_TRANSIENT );
			if ( '1' === $cached ) {
				return true;
			}
			if ( '0' === $cached ) {
				return false;
			}
		}

		if ( ! $this->is_configured() || ! $this->auth->is_connected() ) {
			set_transient( self::PROBE_TRANSIENT, '0', self::PROBE_TTL );

			return false;
		}

		// Cheapest authenticated read available.
		$response = $this->categories->list_categories( null, 1, null, false );

		set_transient( self::PROBE_TRANSIENT, $response->success ? '1' : '0', self::PROBE_TTL );

		return $response->success;
	}

	/**
	 * Readiness of the catalogue data the mapping screens depend on.
	 */
	public function mapping_status(): string {
		if ( ! $this->is_configured() ) {
			return self::STATUS_NOT_CONFIGURED;
		}

		if ( $this->active_leaf_category_count() > 0 ) {
			// Data is present; whether the API is reachable right now does not stop the merchant mapping.
			return self::STATUS_READY;
		}

		if ( ! $this->can_connect() ) {
			return self::STATUS_UNAVAILABLE;
		}

		return self::STATUS_AWAITING;
	}

	/**
	 * A message explaining the current mapping status, or '' when ready.
	 */
	public function mapping_message(): string {
		switch ( $this->mapping_status() ) {
			case self::STATUS_NOT_CONFIGURED:
				return __( 'Uzupełnij dane dostępowe i wybierz organizację w ustawieniach InPost, aby rozpocząć.', 'inpost-vonhalsky' );

			case self::STATUS_UNAVAILABLE:
				return __( 'Nie udało się połączyć z API InPost, a katalog kategorii jest jeszcze pusty. Sprawdź połączenie w ustawieniach.', 'inpost-vonhalsky' );

			case self::STATUS_AWAITING:
				return __( 'Katalog kategorii InPost nie został jeszcze zaimportowany. Uruchom synchronizację kategorii — pierwszy przebieg może potrwać kilka minut.', 'inpost-vonhalsky' );

			default:
				return '';
		}
	}

	/**
	 * How many active leaf categories are available for mapping.
	 *
	 * This is the number that actually gates the mapping UI: only leaves are mappable, so a tree full of
	 * branches is still an empty catalogue from the merchant's point of view.
	 */
	public function active_leaf_category_count(): int {
		global $wpdb;

		if ( array() !== Schema::missing_tables() ) {
			return 0;
		}

		$table = Schema::table( Schema::CATEGORY_MAPPING );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to invalidate.
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM %i WHERE is_active = 1 AND is_leaf = 1 AND language = %s',
				$table,
				$this->settings->api_language()
			)
		);
	}

	/**
	 * Forget the cached probe result.
	 */
	public function flush_probe(): void {
		delete_transient( self::PROBE_TRANSIENT );
	}
}
