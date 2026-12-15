<?php
/**
 * Storage engine and column introspection.
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Db;

defined( 'ABSPATH' ) || exit;

/**
 * Answers questions about what the database can actually do.
 *
 * Exists mainly because Transaction has to know whether transactions are real. $wpdb will happily
 * execute START TRANSACTION against a MyISAM table and silently give you no atomicity at all, so the
 * plugin has to detect that rather than assume.
 */
final class SchemaInspector {

	/**
	 * Option caching the InnoDB probe result.
	 */
	public const ENGINE_OPTION = 'inpost_vh_storage_engine';

	/**
	 * Request-scoped memo.
	 *
	 * @var bool|null
	 */
	private static ?bool $innodb = null;

	/**
	 * Whether our tables use InnoDB (and therefore support transactions).
	 *
	 * Cached in an option because SHOW TABLE STATUS is not free and the answer effectively never
	 * changes. Refreshed by refresh_engine() on activation and upgrade.
	 */
	public static function is_innodb(): bool {
		if ( null !== self::$innodb ) {
			return self::$innodb;
		}

		$stored = get_option( self::ENGINE_OPTION, null );
		if ( null !== $stored && '' !== $stored ) {
			self::$innodb = ( 'innodb' === strtolower( (string) $stored ) );
			return self::$innodb;
		}

		self::$innodb = ( 'innodb' === strtolower( self::refresh_engine() ) );

		return self::$innodb;
	}

	/**
	 * Probe the engine of the offer table and store it.
	 *
	 * @return string Engine name, or '' when the table does not exist yet.
	 */
	public static function refresh_engine(): string {
		global $wpdb;

		self::$innodb = null;

		$table = Schema::table( Schema::OFFER );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- schema probe, nothing to cache.
		$engine = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s',
				$table
			)
		);

		$engine = is_string( $engine ) ? $engine : '';

		if ( '' !== $engine ) {
			update_option( self::ENGINE_OPTION, $engine, false );
		}

		return $engine;
	}

	/**
	 * Column names of one of our tables.
	 *
	 * @param string $key Logical table key.
	 *
	 * @return string[]
	 */
	public static function columns( string $key ): array {
		global $wpdb;

		$table = Schema::table( $key );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to invalidate.
		$rows = $wpdb->get_col( $wpdb->prepare( 'SHOW COLUMNS FROM %i', $table ) );

		return is_array( $rows ) ? array_map( 'strval', $rows ) : array();
	}

	/**
	 * Whether a table has a given column.
	 *
	 * @param string $key    Logical table key.
	 * @param string $column Column name.
	 */
	public static function has_column( string $key, string $column ): bool {
		return in_array( $column, self::columns( $key ), true );
	}

	/**
	 * Approximate row counts for every table, for the status screen.
	 *
	 * Uses COUNT(*) rather than information_schema.TABLE_ROWS: the tables are small enough that
	 * accuracy is worth more than the microseconds, and InnoDB's TABLE_ROWS estimate can be off by
	 * an order of magnitude.
	 *
	 * @return array<string, int> Logical key => count. Missing tables are omitted.
	 */
	public static function row_counts(): array {
		global $wpdb;

		$missing = Schema::missing_tables();
		$counts  = array();

		foreach ( Schema::all() as $key ) {
			if ( in_array( $key, $missing, true ) ) {
				continue;
			}
			$table = Schema::table( $key );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to invalidate.
			$counts[ $key ] = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $table ) );
		}

		return $counts;
	}
}
