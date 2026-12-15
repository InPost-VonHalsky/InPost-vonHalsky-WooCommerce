<?php
/**
 * Organization table access.
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Organization;

use Inpost\VonHalsky\Db\Query;
use Inpost\VonHalsky\Db\Schema;

defined( 'ABSPATH' ) || exit;

/**
 * The organization table: cache tier 2, and the durable record of what the account can access.
 */
final class OrganizationRepository {

	/**
	 * One organization.
	 *
	 * @param string $organization_id Organization id.
	 *
	 * @return array<string, mixed>|null
	 */
	public function find( string $organization_id ): ?array {
		global $wpdb;

		if ( '' === $organization_id ) {
			return null;
		}

		$table = Schema::table( Schema::ORGANIZATION );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table; caching handled by OrganizationService.
		$row = $wpdb->get_row(
			$wpdb->prepare( 'SELECT * FROM %i WHERE organization_id = %s LIMIT 1', $table, $organization_id ),
			ARRAY_A
		);

		return is_array( $row ) ? $row : null;
	}

	/**
	 * Active organizations, ordered by name.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function all_active(): array {
		global $wpdb;

		$table = Schema::table( Schema::ORGANIZATION );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table; caching handled by OrganizationService.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE is_active = 1 ORDER BY name ASC', $table ), ARRAY_A );

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Every organization, active or not.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function all(): array {
		global $wpdb;

		$table = Schema::table( Schema::ORGANIZATION );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table; caching handled by OrganizationService.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY is_active DESC, name ASC', $table ), ARRAY_A );

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * How many rows exist. Drives the self-heal in OrganizationService::active().
	 */
	public function count(): int {
		global $wpdb;

		$table = Schema::table( Schema::ORGANIZATION );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to invalidate.
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $table ) );
	}

	/**
	 * Insert or update one organization.
	 *
	 * @param array{organization_id:string, name:string, type:string, status:string, is_active:bool} $organization Row.
	 */
	public function upsert( array $organization ): int|false {
		return $this->upsert_many( array( $organization ) );
	}

	/**
	 * Insert or update many organizations in one statement.
	 *
	 * @param array<int, array<string, mixed>> $organizations Rows.
	 *
	 * @return int|false Affected rows as reported by MySQL, or false on database error.
	 */
	public function upsert_many( array $organizations ): int|false {
		if ( array() === $organizations ) {
			return 0;
		}

		$now  = Query::now();
		$rows = array();

		foreach ( $organizations as $organization ) {
			$id = isset( $organization['organization_id'] ) ? trim( (string) $organization['organization_id'] ) : '';

			if ( '' === $id ) {
				continue;
			}

			$rows[] = array(
				'organization_id' => $id,
				'name'            => (string) ( $organization['name'] ?? '' ),
				'type'            => (string) ( $organization['type'] ?? '' ),
				'status'          => (string) ( $organization['status'] ?? '' ),
				'is_active'       => ! empty( $organization['is_active'] ) ? 1 : 0,
				'cached_at'       => $now,
				'created_at'      => $now,
				'updated_at'      => $now,
			);
		}

		if ( array() === $rows ) {
			return 0;
		}

		// created_at is intentionally absent from the update list: it records first discovery.
		return Query::insert_on_duplicate(
			Schema::table( Schema::ORGANIZATION ),
			$rows,
			array( 'name', 'type', 'status', 'is_active', 'cached_at', 'updated_at' )
		);
	}

	/**
	 * Deactivate organizations that were not in the latest listing.
	 *
	 * Soft, never a DELETE: an offer row may still reference an organization the account has lost access
	 * to, and deleting it would strand those offers with a dangling id. Deactivating keeps the name
	 * available for display while removing it from the picker.
	 *
	 * @param string[] $seen_ids Organization ids present in the latest listing.
	 *
	 * @return int Rows deactivated.
	 */
	public function deactivate_missing( array $seen_ids ): int {
		global $wpdb;

		$table = Schema::table( Schema::ORGANIZATION );

		$seen_ids = array_values( array_filter( array_map( 'strval', $seen_ids ) ) );

		if ( array() === $seen_ids ) {
			// An empty listing is ambiguous — it can mean "no access" or "the call failed upstream and we
			// normalised to nothing". Refuse to deactivate everything on that basis.
			return 0;
		}

		$placeholders = Query::placeholders( count( $seen_ids ) );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- {$placeholders} is a generated list of %s markers from Query::placeholders(); every id is bound below.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to invalidate.
		$updated = $wpdb->query(
			$wpdb->prepare(
				"UPDATE %i SET is_active = 0, updated_at = %s
				  WHERE is_active = 1 AND organization_id NOT IN ({$placeholders})",
				$table,
				...array_merge( array( Query::now() ), $seen_ids )
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		return is_numeric( $updated ) ? (int) $updated : 0;
	}

	/**
	 * Options for a select control.
	 *
	 * @return array<string, string> id => label.
	 */
	public function select_options(): array {
		$options = array();

		foreach ( $this->all_active() as $row ) {
			$id = (string) ( $row['organization_id'] ?? '' );

			if ( '' === $id ) {
				continue;
			}

			// Same labelling as the picker in OrganizationService, from the one shared implementation.
			$options[ $id ] = OrganizationOptions::label( $id, (string) ( $row['name'] ?? '' ) );
		}

		return $options;
	}

	/**
	 * When the organizations were last refreshed from the API.
	 */
	public function last_cached_at(): string {
		global $wpdb;

		$table = Schema::table( Schema::ORGANIZATION );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to invalidate.
		return (string) $wpdb->get_var( $wpdb->prepare( 'SELECT MAX(cached_at) FROM %i', $table ) );
	}
}
