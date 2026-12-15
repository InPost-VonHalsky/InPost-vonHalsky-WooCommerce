<?php
/**
 * Event cursor storage (F12).
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Events;

use Inpost\VonHalsky\Db\Query;
use Inpost\VonHalsky\Db\Schema;

defined( 'ABSPATH' ) || exit;

/**
 * Where each event stream last got to.
 *
 * One row per (stream, organization, language). The columns split into two groups, and the split is the point:
 *
 *   last_event_id      committed — the newest event we are certain we have processed everything above
 *   resume_until_id    provisional — where an interrupted sweep should pick up
 *   pending_newest_id  provisional — the newest event id seen on the FIRST run of the current sweep chain
 *
 * CursorAdvance decides which of those to write; this class only persists the decision. Keeping them separate is
 * what stops an interrupted run from declaring itself finished. pending_newest_id exists because a sweep that
 * needs several runs to close the gap resumes each run well below the top of the stream — without stashing the
 * very first run's newest id, the eventual commit would use a later run's much older "newest id" and silently
 * leave a range of already-processed events permanently re-walked by every future sweep.
 *
 * `lease_until` prevents two workers sweeping the same stream at once. Action Scheduler can run several workers
 * concurrently, and two sweeps interleaving on one stream would each see the other's events as already-seen and
 * both commit a cursor past a gap neither walked.
 */
final class EventCursor {

	public const STREAM_OFFER = 'offer_event';
	public const STREAM_ORDER = 'order_event';

	public const STATE_IDLE    = 'idle';
	public const STATE_RUNNING = 'running';
	public const STATE_PENDING = 'pending';

	/**
	 * How long a sweep may hold a stream.
	 */
	public const LEASE_SECONDS = 600;

	/**
	 * Load or create the cursor row for a stream.
	 *
	 * @param string $stream          Stream key.
	 * @param string $organization_id Organization id.
	 * @param string $language        Language.
	 *
	 * @return array<string, mixed>
	 */
	public function get( string $stream, string $organization_id, string $language ): array {
		global $wpdb;

		$key   = $this->key( $stream, $organization_id, $language );
		$table = Schema::table( Schema::SYNC_CURSOR );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to invalidate.
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE cursor_key = %s', $table, $key ), ARRAY_A );

		if ( is_array( $row ) ) {
			return $this->hydrate( $row );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table.
		$wpdb->insert(
			$table,
			array(
				'cursor_key'      => $key,
				'stream'          => $stream,
				'organization_id' => $organization_id,
				'language'        => $language,
				'state'           => self::STATE_IDLE,
			)
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to invalidate.
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE cursor_key = %s', $table, $key ), ARRAY_A );

		return is_array( $row ) ? $this->hydrate( $row ) : $this->blank( $stream, $organization_id, $language );
	}

	/**
	 * Take the lease on a stream.
	 *
	 * Conditional UPDATE rather than read-then-write: the WHERE clause is the mutual exclusion, so two workers
	 * racing here cannot both succeed.
	 *
	 * @param string $stream          Stream key.
	 * @param string $organization_id Organization id.
	 * @param string $language        Language.
	 *
	 * @return bool Whether the lease was acquired.
	 */
	public function acquire( string $stream, string $organization_id, string $language ): bool {
		global $wpdb;

		// Ensure the row exists before trying to lease it.
		$this->get( $stream, $organization_id, $language );

		$table = Schema::table( Schema::SYNC_CURSOR );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to invalidate.
		$updated = $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i
				    SET state = %s, lease_until = %s, last_run_at = %s
				  WHERE cursor_key = %s
				    AND (lease_until IS NULL OR lease_until < %s)',
				$table,
				self::STATE_RUNNING,
				Query::now_offset( self::LEASE_SECONDS ),
				Query::now(),
				$this->key( $stream, $organization_id, $language ),
				Query::now()
			)
		);

		return is_numeric( $updated ) && (int) $updated > 0;
	}

	/**
	 * Release the lease.
	 *
	 * @param string $stream          Stream key.
	 * @param string $organization_id Organization id.
	 * @param string $language        Language.
	 * @param string $state           Resulting state.
	 */
	public function release( string $stream, string $organization_id, string $language, string $state = self::STATE_IDLE ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table.
		$wpdb->update(
			Schema::table( Schema::SYNC_CURSOR ),
			array(
				'state'       => $state,
				'lease_until' => null,
			),
			array( 'cursor_key' => $this->key( $stream, $organization_id, $language ) )
		);
	}

	/**
	 * Apply a CursorAdvance decision.
	 *
	 * @param string               $stream          Stream key.
	 * @param string               $organization_id Organization id.
	 * @param string               $language        Language.
	 * @param array<string, mixed> $decision         Decision from CursorAdvance::decide().
	 * @param int                  $pages            Pages walked.
	 * @param int                  $events_seen      Events processed.
	 * @param string|null          $sweep_newest_id  The newest event id seen since this sweep chain started
	 *                                                (i.e. on its first, non-resumed run) — see sweep_newest_id()
	 *                                                on why a later resumed run's own newest id must not be
	 *                                                what eventually gets committed.
	 */
	public function apply( string $stream, string $organization_id, string $language, array $decision, int $pages, int $events_seen, ?string $sweep_newest_id = null ): void {
		global $wpdb;

		$action = (string) ( $decision['action'] ?? CursorAdvance::IDLE );

		$data = array(
			'pages_last_run' => max( 0, $pages ),
			'last_run_at'    => Query::now(),
			'state'          => $decision['complete'] ?? true ? self::STATE_IDLE : self::STATE_PENDING,
			'lease_until'    => null,
		);

		if ( CursorAdvance::COMMIT === $action ) {
			// A sweep that needed several runs to close the gap must commit the newest id seen on its FIRST
			// run, not this run's — a resumed run starts pagination well below the top of the stream, so its
			// own "newest id" understates how far the sweep actually got and would leave a permanent gap of
			// already-processed events silently re-walked by every future sweep.
			$data['last_event_id'] = (string) ( $sweep_newest_id ?? $decision['commit_id'] );
			// Clearing the resume point and the stashed sweep-newest-id is part of committing: leaving either
			// behind would make the next run start mid-stream, or commit a stale id, even though the gap is closed.
			$data['resume_until_id']   = null;
			$data['pending_newest_id'] = null;
			$data['last_success_at']   = Query::now();
			$data['last_error']        = null;
		}

		if ( CursorAdvance::RESUME === $action ) {
			// last_event_id is deliberately untouched. pending_newest_id is stashed (once) so the eventual
			// COMMIT above can still use the true sweep-wide newest id instead of a later run's local one.
			$data['resume_until_id']   = $decision['resume_until_id'] ?? null;
			$data['pending_newest_id'] = $sweep_newest_id;
		}

		if ( $events_seen > 0 ) {
			// Incremented in SQL: two streams share nothing, but a retry of the same stream should accumulate.
			$this->bump_events_seen( $stream, $organization_id, $language, $events_seen );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table.
		$wpdb->update(
			Schema::table( Schema::SYNC_CURSOR ),
			$data,
			array( 'cursor_key' => $this->key( $stream, $organization_id, $language ) )
		);
	}

	/**
	 * Record a failure without touching the cursor.
	 *
	 * @param string $stream          Stream key.
	 * @param string $organization_id Organization id.
	 * @param string $language        Language.
	 * @param string $error           Message.
	 */
	public function fail( string $stream, string $organization_id, string $language, string $error ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table.
		$wpdb->update(
			Schema::table( Schema::SYNC_CURSOR ),
			array(
				'state'       => self::STATE_PENDING,
				'lease_until' => null,
				'last_error'  => mb_substr( $error, 0, 2000 ),
				'last_run_at' => Query::now(),
			),
			array( 'cursor_key' => $this->key( $stream, $organization_id, $language ) )
		);
	}

	/**
	 * Every cursor, for the status screen.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function all(): array {
		global $wpdb;

		$table = Schema::table( Schema::SYNC_CURSOR );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to invalidate.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY stream ASC', $table ), ARRAY_A );

		return array_map( array( $this, 'hydrate' ), is_array( $rows ) ? $rows : array() );
	}

	/**
	 * Whether a stream has an unfinished sweep waiting.
	 *
	 * The status screen uses this to say "catching up" rather than implying everything is current.
	 *
	 * @param string $stream          Stream key.
	 * @param string $organization_id Organization id.
	 * @param string $language        Language.
	 */
	public function is_catching_up( string $stream, string $organization_id, string $language ): bool {
		$cursor = $this->get( $stream, $organization_id, $language );

		return null !== $cursor['resume_until_id'];
	}

	/**
	 * Reset a stream, discarding its cursor.
	 *
	 * Only for the CLI's explicit reset: the next run re-walks whatever the retention window still holds.
	 *
	 * @param string $stream          Stream key.
	 * @param string $organization_id Organization id.
	 * @param string $language        Language.
	 */
	public function reset( string $stream, string $organization_id, string $language ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table.
		$wpdb->update(
			Schema::table( Schema::SYNC_CURSOR ),
			array(
				'last_event_id'     => null,
				'pending_newest_id' => null,
				'resume_until_id'   => null,
				'state'             => self::STATE_IDLE,
				'lease_until'       => null,
				'last_error'        => null,
			),
			array( 'cursor_key' => $this->key( $stream, $organization_id, $language ) )
		);
	}

	/**
	 * Add to the events-seen counter.
	 *
	 * @param string $stream          Stream key.
	 * @param string $organization_id Organization id.
	 * @param string $language        Language.
	 * @param int    $count           Increment.
	 */
	private function bump_events_seen( string $stream, string $organization_id, string $language, int $count ): void {
		global $wpdb;

		$table = Schema::table( Schema::SYNC_CURSOR );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to invalidate.
		$wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET events_seen = events_seen + %d WHERE cursor_key = %s',
				$table,
				max( 0, $count ),
				$this->key( $stream, $organization_id, $language )
			)
		);
	}

	/**
	 * Build the cursor key.
	 *
	 * @param string $stream          Stream key.
	 * @param string $organization_id Organization id.
	 * @param string $language        Language.
	 */
	private function key( string $stream, string $organization_id, string $language ): string {
		return $stream . ':' . ( '' !== $organization_id ? $organization_id : '-' ) . ':' . $language;
	}

	/**
	 * Normalise a row.
	 *
	 * @param array<string, mixed> $row Raw row.
	 *
	 * @return array<string, mixed>
	 */
	private function hydrate( array $row ): array {
		foreach ( array( 'last_event_id', 'pending_newest_id', 'resume_until_id', 'last_error' ) as $column ) {
			$value          = $row[ $column ] ?? null;
			$row[ $column ] = ( null === $value || '' === $value ) ? null : (string) $value;
		}

		$row['pages_last_run'] = (int) ( $row['pages_last_run'] ?? 0 );
		$row['events_seen']    = (int) ( $row['events_seen'] ?? 0 );

		return $row;
	}

	/**
	 * A cursor shape for when the row could not be created.
	 *
	 * @param string $stream          Stream key.
	 * @param string $organization_id Organization id.
	 * @param string $language        Language.
	 *
	 * @return array<string, mixed>
	 */
	private function blank( string $stream, string $organization_id, string $language ): array {
		return array(
			'cursor_key'        => $this->key( $stream, $organization_id, $language ),
			'stream'            => $stream,
			'organization_id'   => $organization_id,
			'language'          => $language,
			'last_event_id'     => null,
			'pending_newest_id' => null,
			'resume_until_id'   => null,
			'state'             => self::STATE_IDLE,
			'lease_until'       => null,
			'pages_last_run'    => 0,
			'events_seen'       => 0,
			'last_run_at'       => null,
			'last_success_at'   => null,
			'last_error'        => null,
		);
	}
}
