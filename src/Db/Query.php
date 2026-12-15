<?php
/**
 * Low-level query helpers.
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Db;

defined( 'ABSPATH' ) || exit;

/**
 * Shared $wpdb helpers: UTC timestamps, bulk upserts, safe ordering.
 *
 * Every repository funnels through here so the two easiest things to get catastrophically wrong —
 * timezone handling and unprepared SQL — live in one reviewable place.
 */
final class Query {

	/**
	 * Rows per INSERT statement in bulk upserts.
	 *
	 * 500 keeps the statement well inside a default max_allowed_packet even with long descriptions,
	 * while turning a 1000-row write into 2 queries instead of 1000.
	 */
	public const CHUNK = 500;

	/**
	 * Current time, UTC, MySQL datetime format.
	 *
	 * The ONLY sanctioned way to produce a timestamp for our tables. Never MySQL NOW(), never
	 * current_time('mysql') without the gmt flag.
	 *
	 * Why this matters beyond tidiness: orphan detection compares a row's synced_at against a sync
	 * run's started_at. Magento writes NOW() (MySQL server timezone) and compares against a PHP
	 * DateTime, so an hour of clock skew between PHP and MySQL deactivates the entire category tree.
	 */
	public static function now(): string {
		return gmdate( 'Y-m-d H:i:s' );
	}

	/**
	 * UTC timestamp offset by a number of seconds.
	 *
	 * @param int $seconds Offset; negative for the past.
	 */
	public static function now_offset( int $seconds ): string {
		return gmdate( 'Y-m-d H:i:s', time() + $seconds );
	}

	/**
	 * Normalise an incoming date-ish string to a UTC MySQL datetime, or null.
	 *
	 * API payloads carry ISO 8601 with offsets; storing those verbatim in a datetime column silently
	 * drops the offset and shifts the value.
	 *
	 * @param mixed $value Raw value.
	 */
	public static function to_utc( mixed $value ): ?string {
		if ( ! is_string( $value ) || '' === trim( $value ) ) {
			return null;
		}

		try {
			$date = new \DateTimeImmutable( $value );
		} catch ( \Exception $e ) {
			return null;
		}

		return $date->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
	}

	/**
	 * Multi-row INSERT ... ON DUPLICATE KEY UPDATE.
	 *
	 * @param string                           $table         Table name, from Schema::table().
	 * @param array<int, array<string, mixed>> $rows   Rows; every row must have identical keys.
	 * @param string[]                         $update_columns Columns to overwrite on duplicate. Columns NOT listed keep
	 *                                                         their existing value — which is how parent_id is protected
	 *                                                         (see the note below).
	 * @param int                              $chunk         Rows per statement.
	 *
	 * @return int|false Total affected rows (inserts count 1, real updates count 2), or false on database error.
	 */
	public static function insert_on_duplicate( string $table, array $rows, array $update_columns, int $chunk = self::CHUNK ): int|false {
		global $wpdb;

		$rows = array_values( array_filter( $rows, static fn( $r ) => is_array( $r ) && array() !== $r ) );
		if ( array() === $rows ) {
			return 0;
		}

		$columns = array_keys( $rows[0] );
		self::assert_identifiers( $columns );
		self::assert_identifiers( $update_columns );

		$affected = 0;

		foreach ( array_chunk( $rows, max( 1, $chunk ) ) as $batch ) {
			$placeholders = array();
			$values       = array();

			foreach ( $batch as $row ) {
				$cells = array();
				foreach ( $columns as $column ) {
					$value = $row[ $column ] ?? null;
					if ( null === $value ) {
						// Inline NULL rather than binding it: %s would bind the empty string, which
						// turns a NULL date into '0000-00-00' and a NULL uuid into ''.
						$cells[] = 'NULL';
						continue;
					}
					if ( is_bool( $value ) ) {
						$cells[]  = '%d';
						$values[] = $value ? 1 : 0;
						continue;
					}
					if ( is_int( $value ) ) {
						$cells[]  = '%d';
						$values[] = $value;
						continue;
					}
					if ( is_float( $value ) ) {
						$cells[]  = '%f';
						$values[] = $value;
						continue;
					}
					$cells[]  = '%s';
					$values[] = is_scalar( $value ) ? (string) $value : (string) wp_json_encode( $value );
				}
				$placeholders[] = '(' . implode( ',', $cells ) . ')';
			}

			$column_sql = implode( ',', array_map( static fn( $c ) => "`{$c}`", $columns ) );

			$updates = array();
			foreach ( $update_columns as $column ) {
				$updates[] = "`{$column}` = VALUES(`{$column}`)";
			}
			// A no-op assignment keeps the statement valid while making duplicates cost nothing and
			// report rows_affected = 0, which callers use as an "already existed" signal.
			$update_sql = array() === $updates ? '`' . $columns[0] . '` = `' . $columns[0] . '`' : implode( ', ', $updates );

			$sql = "INSERT INTO `{$table}` ({$column_sql}) VALUES " . implode( ',', $placeholders )
				. " ON DUPLICATE KEY UPDATE {$update_sql}";

			if ( array() !== $values ) {
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- placeholders generated above, values bound here.
				$sql = $wpdb->prepare( $sql, ...$values );
			}

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- identifiers are validated above and every value placeholder is prepared before execution.
			$result = $wpdb->query( $sql );
			if ( false === $result ) {
				return false;
			}

			$affected += (int) $wpdb->rows_affected;
		}

		return $affected;
	}

	/**
	 * Build a prepared `IN (...)` fragment for a list of integers.
	 *
	 * @param int[] $ids Ids.
	 *
	 * @return string Comma-separated integers, or '0' when the list is empty so the SQL stays valid
	 *                and matches nothing.
	 */
	public static function id_list( array $ids ): string {
		$ids = array_values( array_unique( array_map( 'absint', $ids ) ) );
		$ids = array_filter( $ids );

		return array() === $ids ? '0' : implode( ',', $ids );
	}

	/**
	 * Build a prepared placeholder list for strings, e.g. "%s,%s,%s".
	 *
	 * @param int $count How many.
	 */
	public static function placeholders( int $count ): string {
		return implode( ',', array_fill( 0, max( 0, $count ), '%s' ) );
	}

	/**
	 * Resolve an untrusted orderby/order pair against a whitelist.
	 *
	 * @param string                $orderby   Requested column key.
	 * @param string                $order     Requested direction.
	 * @param array<string, string> $whitelist Map of accepted key => real SQL expression.
	 * @param string                $default_key Default key; must exist in the whitelist.
	 *
	 * @return string A safe "ORDER BY expr DIR" fragment.
	 */
	public static function order_by( string $orderby, string $order, array $whitelist, string $default_key ): string {
		$key        = isset( $whitelist[ $orderby ] ) ? $orderby : $default_key;
		$expression = $whitelist[ $key ] ?? reset( $whitelist );
		$direction  = 'asc' === strtolower( $order ) ? 'ASC' : 'DESC';

		return "ORDER BY {$expression} {$direction}";
	}

	/**
	 * Prepare a query only when there is something to bind.
	 *
	 * The list screens build their WHERE clause from optional filters, so with no filter applied the
	 * parameter list is empty and the clause is the constant `1=1`. Calling $wpdb->prepare() in that state
	 * hands it a query with no placeholders and no arguments, which makes WordPress emit
	 * _doing_it_wrong( 'wpdb::prepare', 'must have a placeholder' ) — a visible notice under WP_DEBUG on the
	 * two screens a merchant opens most often. The query itself is correct either way; this only stops the
	 * pointless prepare() call.
	 *
	 * Passing $sql through unprepared is safe precisely because there is nothing to interpolate: the clause
	 * is assembled from literal fragments and whitelisted identifiers, never from request data. Every value
	 * that comes from a request arrives as a %s/%d placeholder, and that path always has parameters.
	 *
	 * @param string            $sql    SQL with placeholders for each parameter.
	 * @param array<int, mixed> $params Values to bind.
	 */
	public static function maybe_prepare( string $sql, array $params ): string {
		global $wpdb;

		if ( array() === $params ) {
			return $sql;
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sql carries one placeholder per parameter by construction.
		return (string) $wpdb->prepare( $sql, ...$params );
	}

	/**
	 * Escape a value for a LIKE comparison.
	 *
	 * @param string $value Raw value.
	 */
	public static function like( string $value ): string {
		global $wpdb;

		return '%' . $wpdb->esc_like( $value ) . '%';
	}

	/**
	 * Guard against identifiers that could carry SQL.
	 *
	 * A column list of variable length cannot be expressed as %i placeholders, so column names are
	 * interpolated by insert_on_duplicate(). They always originate in our own code; this asserts that
	 * assumption rather than trusting it.
	 *
	 * @param string[] $identifiers Column names.
	 *
	 * @throws \InvalidArgumentException On anything that is not a plain identifier.
	 */
	private static function assert_identifiers( array $identifiers ): void {
		foreach ( $identifiers as $identifier ) {
			if ( ! is_string( $identifier ) || 1 !== preg_match( '/^[a-z_][a-z0-9_]*$/i', $identifier ) ) {
				throw new \InvalidArgumentException(
					sprintf( 'Refusing to interpolate unsafe identifier "%s".', is_string( $identifier ) ? $identifier : gettype( $identifier ) )
				);
			}
		}
	}
}
