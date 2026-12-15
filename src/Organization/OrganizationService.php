<?php
/**
 * Organization access with caching.
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Organization;

use Inpost\VonHalsky\Config\Settings;
use Inpost\VonHalsky\Log\Logger;
use Inpost\VonHalsky\Support\Hash;

defined( 'ABSPATH' ) || exit;

/**
 * Three-tier organization lookup: object cache / transient -> table -> API.
 *
 * Tier 1 is deliberately both wp_cache_* AND a transient. On a site without a persistent object cache,
 * wp_cache_* is request-scoped and buys nothing across requests, so the transient is the durable tier
 * and honours the admin/front TTL split. On a site with Redis, both are cheap.
 *
 * cached_at on the row is written and displayed as "last refreshed", but is NOT used as an expiry gate —
 * the transient TTL is the gate. (Magento also writes cached_at without ever reading it as an expiry;
 * keeping the column but stating its purpose avoids the next reader assuming otherwise.)
 */
final class OrganizationService {

	public const CACHE_GROUP = 'inpost_vh';

	/**
	 * Front-end/background TTL.
	 */
	public const TTL_DEFAULT = DAY_IN_SECONDS;

	/**
	 * Admin TTL — shorter, because a merchant who just gained access to a new organization expects to see
	 * it without waiting a day.
	 */
	public const TTL_ADMIN = 2 * HOUR_IN_SECONDS;

	private const TRANSIENT_PREFIX = 'inpost_vh_org_';

	/**
	 * Guards the self-heal in active() against recursing when a sync yields nothing.
	 *
	 * @var bool
	 */
	private bool $healing = false;

	/**
	 * Constructor.
	 *
	 * @param Settings               $settings   Settings.
	 * @param OrganizationApiClient  $api        API client.
	 * @param OrganizationRepository $repository Repository.
	 * @param Logger                 $logger     Logger.
	 */
	public function __construct(
		private Settings $settings,
		private OrganizationApiClient $api,
		private OrganizationRepository $repository,
		private Logger $logger
	) {}

	/**
	 * One organization, checking every tier.
	 *
	 * @param string $organization_id Organization id.
	 * @param bool   $admin_context   Use the shorter TTL.
	 *
	 * @return array<string, mixed>|null
	 */
	public function get( string $organization_id, bool $admin_context = false ): ?array {
		if ( '' === $organization_id ) {
			return null;
		}

		$cache_key = self::TRANSIENT_PREFIX . Hash::key( $organization_id, 32 );

		$cached = wp_cache_get( $cache_key, self::CACHE_GROUP );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		$cached = get_transient( $cache_key );
		if ( is_array( $cached ) ) {
			wp_cache_set( $cache_key, $cached, self::CACHE_GROUP, $this->ttl( $admin_context ) );

			return $cached;
		}

		$row = $this->repository->find( $organization_id );

		if ( null === $row ) {
			// Not known locally: try a targeted fetch before a full sync.
			$fetched = $this->api->get( $organization_id );

			if ( null !== $fetched ) {
				if ( false === $this->repository->upsert( $fetched ) ) {
					$this->logger->error( 'Organization lookup could not be stored.', array( 'organization_id' => $organization_id ) );

					return null;
				}

				$row = $this->repository->find( $organization_id );
			}
		}

		if ( null === $row ) {
			return null;
		}

		$this->store( $cache_key, $row, $admin_context );

		return $row;
	}

	/**
	 * Active organizations, syncing once if the table is empty.
	 *
	 * The self-heal is ported from Magento: a merchant who has just connected expects a populated
	 * dropdown without pressing anything.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function active(): array {
		$rows = $this->repository->all_active();

		if ( array() !== $rows || $this->healing ) {
			return $rows;
		}

		if ( 0 === $this->repository->count() && $this->settings->is_configured() ) {
			$this->healing = true;

			try {
				$this->sync_all();
				$rows = $this->repository->all_active();
			} finally {
				$this->healing = false;
			}
		}

		return $rows;
	}

	/**
	 * Refresh every organization from the API.
	 *
	 * @return int|false How many organizations are now known, or false on database error.
	 */
	public function sync_all(): int|false {
		$organizations = $this->api->list_all();

		if ( array() === $organizations ) {
			$this->logger->info( 'Organization sync returned no organizations; keeping the existing rows.' );

			return $this->repository->count();
		}

		if ( false === $this->repository->upsert_many( $organizations ) ) {
			$this->logger->error( 'Organization sync could not store the API response.', array( 'count' => count( $organizations ) ) );

			return false;
		}

		$seen        = array_map( static fn( array $o ): string => (string) $o['organization_id'], $organizations );
		$deactivated = $this->repository->deactivate_missing( $seen );

		$this->flush_cache();

		$this->logger->info(
			'Organizations synced.',
			array(
				'count'       => count( $organizations ),
				'deactivated' => $deactivated,
			)
		);

		return count( $organizations );
	}

	/**
	 * Refresh a single organization.
	 *
	 * @param string $organization_id Organization id.
	 *
	 * @return array<string, mixed>|null
	 */
	public function refresh( string $organization_id ): ?array {
		$fetched = $this->api->get( $organization_id );

		if ( null === $fetched ) {
			return null;
		}

		if ( false === $this->repository->upsert( $fetched ) ) {
			$this->logger->error( 'Organization refresh could not be stored.', array( 'organization_id' => $organization_id ) );

			return null;
		}

		$this->flush_cache( $organization_id );

		return $this->repository->find( $organization_id );
	}

	/**
	 * Options for the settings dropdown.
	 *
	 * Includes the 'disabled' sentinel, which every service must treat as "not configured" rather than as
	 * a real organization id.
	 *
	 * The labelling itself lives in OrganizationOptions so it can be tested without WordPress; this method
	 * only supplies the rows, the translated strings and — when the selection has dropped out of the
	 * listing — the last locally known row for it.
	 *
	 * @return array<string, string>
	 */
	public function select_options(): array {
		$active   = $this->active();
		$selected = $this->settings->organization_id();

		// A previously selected organization the account has lost access to must remain selectable, or
		// saving the settings would silently switch the integration to a different organization. The row
		// is only looked up in that case: for the normal path it would be a query for nothing.
		$selected_row = '' !== $selected && ! OrganizationOptions::contains( $active, $selected )
			? $this->repository->find( $selected )
			: null;

		$options = array(
			''                          => __( '— wybierz organizację —', 'inpost-vonhalsky' ),
			Settings::DISABLED_SENTINEL => __( 'Wyłączone (integracja nieaktywna)', 'inpost-vonhalsky' ),
		);

		// Union, not array_merge(): merge renumbers numeric-looking organization ids.
		return $options + OrganizationOptions::build(
			$active,
			$selected,
			$selected_row,
			/* translators: %s: organization name, or its id when the name is unknown */
			__( '%s — brak dostępu', 'inpost-vonhalsky' )
		);
	}

	/**
	 * Whether the selected organization has dropped out of the active listing.
	 *
	 * True means the picker is showing it with the "brak dostępu" marker: the selection is kept, but the
	 * account can no longer act on that organization. Reported by the diagnostics so the loss is visible
	 * to anyone who never opens the settings form.
	 */
	public function selected_lost_access(): bool {
		$selected = $this->settings->organization_id();

		if ( '' === $selected ) {
			return false;
		}

		return ! OrganizationOptions::contains( $this->active(), $selected );
	}

	/**
	 * The name of the currently selected organization, for display.
	 */
	public function current_name(): string {
		$id = $this->settings->organization_id();

		if ( '' === $id ) {
			return '';
		}

		$row = $this->get( $id, true );

		return null !== $row ? (string) ( $row['name'] ?? '' ) : '';
	}

	/**
	 * When the organizations were last refreshed.
	 */
	public function last_refreshed_at(): string {
		return $this->repository->last_cached_at();
	}

	/**
	 * Drop cached organization data.
	 *
	 * @param string|null $organization_id Limit to one organization, or null for all.
	 */
	public function flush_cache( ?string $organization_id = null ): void {
		if ( null !== $organization_id ) {
			$key = self::TRANSIENT_PREFIX . Hash::key( $organization_id, 32 );
			delete_transient( $key );
			wp_cache_delete( $key, self::CACHE_GROUP );

			return;
		}

		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- bulk transient cleanup has no core API.
		$names = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s",
				$wpdb->esc_like( '_transient_' . self::TRANSIENT_PREFIX ) . '%'
			)
		);

		foreach ( (array) $names as $name ) {
			$key = substr( (string) $name, strlen( '_transient_' ) );
			delete_transient( $key );
			wp_cache_delete( $key, self::CACHE_GROUP );
		}

		wp_cache_flush_group( self::CACHE_GROUP );
	}

	/**
	 * Write a row into tiers 1a and 1b.
	 *
	 * @param string               $cache_key     Cache key.
	 * @param array<string, mixed> $row           Row.
	 * @param bool                 $admin_context Whether to use the shorter TTL.
	 */
	private function store( string $cache_key, array $row, bool $admin_context ): void {
		$ttl = $this->ttl( $admin_context );

		set_transient( $cache_key, $row, $ttl );
		wp_cache_set( $cache_key, $row, self::CACHE_GROUP, $ttl );
	}

	/**
	 * TTL for the current context.
	 *
	 * @param bool $admin_context Whether this is an admin request.
	 */
	private function ttl( bool $admin_context ): int {
		return $admin_context || is_admin() ? self::TTL_ADMIN : self::TTL_DEFAULT;
	}
}
