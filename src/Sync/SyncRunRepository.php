<?php
/**
 * Sync run bookkeeping.
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Sync;

use Inpost\VonHalsky\Db\Query;
use Inpost\VonHalsky\Db\Schema;

defined( 'ABSPATH' ) || exit;

/**
 * Tracks a multi-batch sync as one durable run.
 *
 * This table is what makes asynchronous orphan detection possible at all. Magento compares each row's
 * `synced_at` against an in-memory `$syncStartTime` local variable — which works only because its sync is
 * one long-running process. Spread the same work across forty Action Scheduler batches and that variable
 * is gone at the end of the first one, so "rows not touched by this run" becomes uncomputable and
 * timestamp-based soft deletion silently degrades into deactivating everything or nothing.
 *
 * Persisting `started_at` restores it: the final batch can still ask "which rows predate the moment this
 * run began?", forty batches and several minutes later.
 *
 * The run row doubles as the progress record the admin screen reads, and as the mutex that stops a manual
 * "Sync now" from racing the scheduled job.
 */
final class SyncRunRepository {

	public const STATUS_RUNNING   = 'running';
	public const STATUS_COMPLETED = 'completed';
	public const STATUS_FAILED    = 'failed';
	public const STATUS_CANCELLED = 'cancelled';

	public const TYPE_CATEGORIES = 'categories';
	public const TYPE_ATTRIBUTES = 'attributes';
	public const TYPE_EVENTS     = 'events';
	public const TYPE_ORDERS     = 'orders';

	/**
	 * A run whose heartbeat is older than this is presumed dead.
	 *
	 * Generous, because a single batch may legitimately spend a while waiting on the API. The point is to
	 * eventually release the mutex after a fatal error or an OOM kill, not to police slow batches.
	 */
	public const STALE_AFTER = 900;

	/**
	 * Begin a run, unless one of the same kind is already alive.
	 *
	 * @param string               $type     Run type.
	 * @param string|null          $language Language.
	 * @param string               $phase    Opening phase.
	 * @param array<string, mixed> $stats    Initial stats.
	 *
	 * @return int|null Run id, or null when a live run already holds the slot.
	 */
	public function start( string $type, ?string $language, string $phase = 'starting', array $stats = array() ): ?int {
		global $wpdb;

		$this->reclaim_stale();

		if ( null !== $this->current( $type, $language ) ) {
			return null;
		}

		$now = Query::now();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table.
		$inserted = $wpdb->insert(
			Schema::table( Schema::SYNC_RUN ),
			array(
				'run_key'       => $this->run_key( $type, $language ),
				'type'          => $type,
				'language'      => $language,
				'phase'         => $phase,
				'current_level' => 0,
				'status'        => self::STATUS_RUNNING,
				'processed'     => 0,
				'errors'        => 0,
				'stats'         => (string) wp_json_encode( $stats ),
				'started_at'    => $now,
				'heartbeat_at'  => $now,
			),
			array( '%s', '%s', '%s', '%s', '%d', '%s', '%d', '%d', '%s', '%s', '%s' )
		);

		if ( ! $inserted ) {
			return null;
		}

		return (int) $wpdb->insert_id;
	}

	/**
	 * The live run of a given type, if any.
	 *
	 * @param string      $type     Run type.
	 * @param string|null $language Language, or null to match any.
	 *
	 * @return array<string, mixed>|null
	 */
	public function current( string $type, ?string $language = null ): ?array {
		global $wpdb;

		$table = Schema::table( Schema::SYNC_RUN );

		if ( null === $language ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to invalidate.
			$row = $wpdb->get_row(
				$wpdb->prepare(
					'SELECT * FROM %i WHERE type = %s AND status = %s ORDER BY run_id DESC LIMIT 1',
					$table,
					$type,
					self::STATUS_RUNNING
				),
				ARRAY_A
			);
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to invalidate.
			$row = $wpdb->get_row(
				$wpdb->prepare(
					'SELECT * FROM %i WHERE type = %s AND language = %s AND status = %s ORDER BY run_id DESC LIMIT 1',
					$table,
					$type,
					$language,
					self::STATUS_RUNNING
				),
				ARRAY_A
			);
		}

		return is_array( $row ) ? $this->hydrate( $row ) : null;
	}

	/**
	 * One run by id.
	 *
	 * @param int $run_id Run id.
	 *
	 * @return array<string, mixed>|null
	 */
	public function find( int $run_id ): ?array {
		global $wpdb;

		if ( $run_id <= 0 ) {
			return null;
		}

		$table = Schema::table( Schema::SYNC_RUN );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to invalidate.
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE run_id = %d', $table, $run_id ), ARRAY_A );

		return is_array( $row ) ? $this->hydrate( $row ) : null;
	}

	/**
	 * Whether a run is still the live one.
	 *
	 * Every batch checks this before doing work, so cancelling a run stops it at the next batch boundary
	 * rather than requiring the queue to be purged.
	 *
	 * @param int $run_id Run id.
	 */
	public function is_running( int $run_id ): bool {
		$run = $this->find( $run_id );

		return null !== $run && self::STATUS_RUNNING === $run['status'];
	}

	/**
	 * The orphan cut-off for a run.
	 *
	 * @param int $run_id Run id.
	 *
	 * @return string|null MySQL datetime, or null when the run is unknown.
	 */
	public function started_at( int $run_id ): ?string {
		$run = $this->find( $run_id );

		return null !== $run ? (string) $run['started_at'] : null;
	}

	/**
	 * Record progress and refresh the heartbeat.
	 *
	 * @param int                  $run_id    Run id.
	 * @param array<string, mixed> $changes   phase, current_level, message.
	 * @param int                  $processed Increment for processed.
	 * @param int                  $errors    Increment for errors.
	 */
	public function progress( int $run_id, array $changes = array(), int $processed = 0, int $errors = 0 ): void {
		global $wpdb;

		if ( $run_id <= 0 ) {
			return;
		}

		$table = Schema::table( Schema::SYNC_RUN );

		$sets   = array( 'heartbeat_at = %s' );
		$params = array( $table, Query::now() );

		foreach ( array(
			'phase'         => '%s',
			'message'       => '%s',
			'current_level' => '%d',
		) as $column => $format ) {
			if ( array_key_exists( $column, $changes ) ) {
				$sets[]   = "`{$column}` = {$format}";
				$params[] = '%d' === $format ? (int) $changes[ $column ] : (string) $changes[ $column ];
			}
		}

		// Increments rather than assignments: batches run concurrently, and a read-modify-write here would
		// lose counts.
		if ( 0 !== $processed ) {
			$sets[]   = 'processed = processed + %d';
			$params[] = max( 0, $processed );
		}

		if ( 0 !== $errors ) {
			$sets[]   = 'errors = errors + %d';
			$params[] = max( 0, $errors );
		}

		$params[] = $run_id;

		$sql = 'UPDATE %i SET ' . implode( ', ', $sets ) . ' WHERE run_id = %d';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- custom table, no object cache to invalidate; $sql is literal SQL with %i/%s/%d placeholders, bound here by prepare().
		$wpdb->query( $wpdb->prepare( $sql, ...$params ) );
	}

	/**
	 * Merge values into the run's stats blob.
	 *
	 * Read-modify-write, so it is only for counters that no two batches touch at once (per-phase totals),
	 * not for hot counters — those are `processed` and `errors`, which increment in SQL.
	 *
	 * @param int                  $run_id Run id.
	 * @param array<string, mixed> $stats  Values to merge.
	 */
	public function merge_stats( int $run_id, array $stats ): void {
		global $wpdb;

		$run = $this->find( $run_id );

		if ( null === $run ) {
			return;
		}

		$existing = is_array( $run['stats'] ) ? $run['stats'] : array();

		foreach ( $stats as $key => $value ) {
			if ( is_numeric( $value ) && isset( $existing[ $key ] ) && is_numeric( $existing[ $key ] ) ) {
				$existing[ $key ] = $existing[ $key ] + $value;
				continue;
			}

			$existing[ $key ] = $value;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table.
		$wpdb->update(
			Schema::table( Schema::SYNC_RUN ),
			array(
				'stats'        => (string) wp_json_encode( $existing ),
				'heartbeat_at' => Query::now(),
			),
			array( 'run_id' => $run_id ),
			array( '%s', '%s' ),
			array( '%d' )
		);
	}

	/**
	 * Close a run.
	 *
	 * @param int    $run_id  Run id.
	 * @param string $status  Terminal status.
	 * @param string $message Closing message.
	 */
	public function finish( int $run_id, string $status = self::STATUS_COMPLETED, string $message = '' ): void {
		global $wpdb;

		if ( $run_id <= 0 ) {
			return;
		}

		$now = Query::now();

		$data = array(
			'status'       => $status,
			'finished_at'  => $now,
			'heartbeat_at' => $now,
		);

		if ( '' !== $message ) {
			$data['message'] = $message;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table.
		$wpdb->update(
			Schema::table( Schema::SYNC_RUN ),
			$data,
			array( 'run_id' => $run_id ),
			array_fill( 0, count( $data ), '%s' ),
			array( '%d' )
		);
	}

	/**
	 * Close a run as failed.
	 *
	 * @param int    $run_id  Run id.
	 * @param string $message Reason.
	 */
	public function fail( int $run_id, string $message ): void {
		$this->finish( $run_id, self::STATUS_FAILED, $message );
	}

	/**
	 * Request cancellation.
	 *
	 * Cooperative: the run stops when its next batch sees the status change. Nothing is killed mid-write.
	 *
	 * @param int $run_id Run id.
	 */
	public function cancel( int $run_id ): void {
		$this->finish( $run_id, self::STATUS_CANCELLED, __( 'Anulowano z panelu.', 'inpost-vonhalsky' ) );
	}

	/**
	 * Close out runs whose heartbeat has gone quiet.
	 *
	 * Without this a run killed by a fatal error would hold its mutex forever and every later sync would
	 * silently decline to start — which reads exactly like "the plugin stopped working".
	 *
	 * @return int Runs reclaimed.
	 */
	public function reclaim_stale(): int {
		global $wpdb;

		$table = Schema::table( Schema::SYNC_RUN );

		$cutoff = Query::now_offset( -1 * self::STALE_AFTER );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to invalidate.
		$reclaimed = $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i
				    SET status = %s,
				        finished_at = %s,
				        message = CONCAT(COALESCE(message, \'\'), %s)
				  WHERE status = %s
				    AND (heartbeat_at IS NULL OR heartbeat_at < %s)',
				$table,
				self::STATUS_FAILED,
				Query::now(),
				' ' . __( 'Przebieg przerwany — brak sygnału życia.', 'inpost-vonhalsky' ),
				self::STATUS_RUNNING,
				$cutoff
			)
		);

		return is_numeric( $reclaimed ) ? (int) $reclaimed : 0;
	}

	/**
	 * Recent runs, for the status screen.
	 *
	 * @param string|null $type  Limit to a type.
	 * @param int         $limit Rows.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function recent( ?string $type = null, int $limit = 20 ): array {
		global $wpdb;

		$table = Schema::table( Schema::SYNC_RUN );
		$limit = max( 1, min( $limit, 200 ) );

		if ( null === $type ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to invalidate.
			$rows = $wpdb->get_results(
				$wpdb->prepare( 'SELECT * FROM %i ORDER BY run_id DESC LIMIT %d', $table, $limit ),
				ARRAY_A
			);
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to invalidate.
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					'SELECT * FROM %i WHERE type = %s ORDER BY run_id DESC LIMIT %d',
					$table,
					$type,
					$limit
				),
				ARRAY_A
			);
		}

		return array_map( array( $this, 'hydrate' ), is_array( $rows ) ? $rows : array() );
	}

	/**
	 * The last completed run of a type.
	 *
	 * @param string $type Run type.
	 *
	 * @return array<string, mixed>|null
	 */
	public function last_success( string $type ): ?array {
		global $wpdb;

		$table = Schema::table( Schema::SYNC_RUN );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to invalidate.
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE type = %s AND status = %s ORDER BY run_id DESC LIMIT 1',
				$table,
				$type,
				self::STATUS_COMPLETED
			),
			ARRAY_A
		);

		return is_array( $row ) ? $this->hydrate( $row ) : null;
	}

	/**
	 * Delete finished runs older than a cut-off.
	 *
	 * @param int $days Retention in days.
	 *
	 * @return int Rows deleted.
	 */
	public function purge_older_than( int $days = 30 ): int {
		global $wpdb;

		$table = Schema::table( Schema::SYNC_RUN );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to invalidate.
		$deleted = $wpdb->query(
			$wpdb->prepare(
				'DELETE FROM %i WHERE status <> %s AND finished_at IS NOT NULL AND finished_at < %s',
				$table,
				self::STATUS_RUNNING,
				Query::now_offset( -1 * max( 1, $days ) * DAY_IN_SECONDS )
			)
		);

		return is_numeric( $deleted ) ? (int) $deleted : 0;
	}

	/**
	 * Decode a row.
	 *
	 * @param array<string, mixed> $row Raw row.
	 *
	 * @return array<string, mixed>
	 */
	private function hydrate( array $row ): array {
		$row['run_id']        = (int) ( $row['run_id'] ?? 0 );
		$row['processed']     = (int) ( $row['processed'] ?? 0 );
		$row['errors']        = (int) ( $row['errors'] ?? 0 );
		$row['current_level'] = (int) ( $row['current_level'] ?? 0 );

		$stats        = json_decode( (string) ( $row['stats'] ?? '' ), true );
		$row['stats'] = is_array( $stats ) ? $stats : array();

		return $row;
	}

	/**
	 * Build a run key.
	 *
	 * @param string      $type     Run type.
	 * @param string|null $language Language.
	 */
	private function run_key( string $type, ?string $language ): string {
		return $type . ':' . ( $language ?? '-' );
	}
}
