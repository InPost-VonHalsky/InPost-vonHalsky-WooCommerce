<?php
/**
 * Event persistence and deduplication (F12).
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Events;

use Inpost\VonHalsky\Db\Query;
use Inpost\VonHalsky\Db\Schema;

defined( 'ABSPATH' ) || exit;

/**
 * Records events, and answers "have I already handled this one?".
 *
 * Deduplication is done by `INSERT IGNORE` against the unique event id, not by SELECT-then-INSERT. The
 * difference matters because Action Scheduler can run two workers at once: with a check-then-write, both would
 * see the event as new and both would act on it. With `INSERT IGNORE`, MySQL decides, and the affected-row count
 * tells the caller which of them won.
 *
 * So `record()` returning true means "this worker is the one that should process this event" — a claim, not just
 * a save. That is the whole reason it returns a bool.
 */
final class EventStore {

	/**
	 * Offer event types InPost emits.
	 */
	public const OFFER_TYPES = array(
		'CREATED',
		'UPDATED',
		'PUBLISHED',
		'REOPENED',
		'CLOSED',
		'REJECTED',
		'VALIDATION_FAILED',
		'SOLDOUT',
		'EXPIRED',
	);

	/**
	 * Record an offer event.
	 *
	 * @param array<string, mixed> $event    Normalised event.
	 * @param string               $language Language.
	 *
	 * @return bool True when this call claimed the event; false when it was already recorded.
	 */
	public function record_offer_event( array $event, string $language ): bool {
		return $this->insert_ignore(
			Schema::table( Schema::OFFER_EVENT ),
			'inpost_offer_event_id',
			array(
				'inpost_offer_event_id' => (string) $event['event_id'],
				'offer_event_type'      => strtoupper( (string) ( $event['type'] ?? '' ) ),
				'occured_at'            => Query::to_utc( $event['occurred_at'] ?? null ),
				'inpost_offer_id'       => (string) ( $event['entity_id'] ?? '' ),
				'external_offer_id'     => '' !== (string) ( $event['external_id'] ?? '' ) ? (string) $event['external_id'] : null,
				'language'              => $language,
				'created_at'            => Query::now(),
			)
		);
	}

	/**
	 * Record an order event.
	 *
	 * @param array<string, mixed> $event       Normalised event.
	 * @param string               $language    Language.
	 * @param int|null             $wc_order_id Linked WooCommerce order, when known.
	 *
	 * @return bool True when this call claimed the event.
	 */
	public function record_order_event( array $event, string $language, ?int $wc_order_id = null ): bool {
		return $this->insert_ignore(
			Schema::table( Schema::ORDER_EVENT ),
			'inpost_order_event_id',
			array(
				'inpost_order_event_id' => (string) $event['event_id'],
				'order_event_type'      => strtoupper( (string) ( $event['type'] ?? '' ) ),
				'occured_at'            => Query::to_utc( $event['occurred_at'] ?? null ),
				'inpost_order_id'       => (string) ( $event['entity_id'] ?? '' ),
				'wc_order_id'           => ( null !== $wc_order_id && $wc_order_id > 0 ) ? $wc_order_id : null,
				'language'              => $language,
				'created_at'            => Query::now(),
			)
		);
	}

	/**
	 * Whether an offer event id is already recorded.
	 *
	 * Used to detect the previous cursor while walking, which is a read rather than a claim — so a plain SELECT
	 * is correct here.
	 *
	 * @param string $event_id Event id.
	 */
	public function has_offer_event( string $event_id ): bool {
		return $this->exists( Schema::table( Schema::OFFER_EVENT ), 'inpost_offer_event_id', $event_id );
	}

	/**
	 * Whether an order event id is already recorded.
	 *
	 * @param string $event_id Event id.
	 */
	public function has_order_event( string $event_id ): bool {
		return $this->exists( Schema::table( Schema::ORDER_EVENT ), 'inpost_order_event_id', $event_id );
	}

	/**
	 * Link an order event to a WooCommerce order once one exists.
	 *
	 * @param string $inpost_order_id InPost order id.
	 * @param int    $wc_order_id     WooCommerce order id.
	 *
	 * @return int Rows updated.
	 */
	public function link_order_events( string $inpost_order_id, int $wc_order_id ): int {
		global $wpdb;

		if ( '' === $inpost_order_id || $wc_order_id <= 0 ) {
			return 0;
		}

		$table = Schema::table( Schema::ORDER_EVENT );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to invalidate.
		$updated = $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET wc_order_id = %d WHERE inpost_order_id = %s AND wc_order_id IS NULL',
				$table,
				$wc_order_id,
				$inpost_order_id
			)
		);

		return is_numeric( $updated ) ? (int) $updated : 0;
	}

	/**
	 * Recent events for a stream, for the events screen.
	 *
	 * @param string $stream Stream key.
	 * @param int    $limit  Rows.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function recent( string $stream, int $limit = 50 ): array {
		global $wpdb;

		$limit = max( 1, min( $limit, 500 ) );

		if ( EventCursor::STREAM_ORDER === $stream ) {
			$table = Schema::table( Schema::ORDER_EVENT );

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to invalidate.
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					'SELECT inpost_order_event_id AS event_id, order_event_type AS type, occured_at,
					        inpost_order_id AS entity_id, wc_order_id, created_at
					   FROM %i ORDER BY entity_id DESC LIMIT %d',
					$table,
					$limit
				),
				ARRAY_A
			);

			return is_array( $rows ) ? $rows : array();
		}

		$table = Schema::table( Schema::OFFER_EVENT );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to invalidate.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT inpost_offer_event_id AS event_id, offer_event_type AS type, occured_at,
				        inpost_offer_id AS entity_id, external_offer_id, created_at
				   FROM %i ORDER BY entity_id DESC LIMIT %d',
				$table,
				$limit
			),
			ARRAY_A
		);

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Counts per stream, for the status screen.
	 *
	 * @return array{offer:int, order:int}
	 */
	public function counts(): array {
		global $wpdb;

		$offers = Schema::table( Schema::OFFER_EVENT );
		$orders = Schema::table( Schema::ORDER_EVENT );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to invalidate.
		$offer_count = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $offers ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to invalidate.
		$order_count = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $orders ) );

		return array(
			'offer' => $offer_count,
			'order' => $order_count,
		);
	}

	/**
	 * Delete events older than a cut-off.
	 *
	 * Events are a diagnostic trail once acted upon, so they do not need to be kept forever. Retention is
	 * generous because they are the only record of why a status changed.
	 *
	 * @param int $days Retention in days.
	 *
	 * @return int Rows deleted.
	 */
	public function purge_older_than( int $days = 90 ): int {
		global $wpdb;

		$cutoff  = Query::now_offset( -1 * max( 1, $days ) * DAY_IN_SECONDS );
		$deleted = 0;

		foreach ( array( Schema::OFFER_EVENT, Schema::ORDER_EVENT ) as $schema_key ) {
			$table = Schema::table( $schema_key );

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to invalidate.
			$rows = $wpdb->query(
				$wpdb->prepare( 'DELETE FROM %i WHERE created_at IS NOT NULL AND created_at < %s', $table, $cutoff )
			);

			$deleted += is_numeric( $rows ) ? (int) $rows : 0;
		}

		return $deleted;
	}

	/**
	 * Insert a row, ignoring a duplicate-key collision.
	 *
	 * @param string               $table     Table name.
	 * @param string               $id_column The unique event-id column.
	 * @param array<string, mixed> $row       Row.
	 *
	 * @return bool Whether a row was actually inserted.
	 */
	private function insert_ignore( string $table, string $id_column, array $row ): bool {
		global $wpdb;

		// Named explicitly rather than taken as the first element: relying on key order would mean a harmless
		// reordering of the array above silently moved this guard onto a different field.
		$event_id = trim( (string) ( $row[ $id_column ] ?? '' ) );

		if ( '' === $event_id ) {
			// An event with no id cannot be deduplicated, so recording it would risk acting on it repeatedly.
			return false;
		}

		$columns      = array();
		$placeholders = array();
		$values       = array();

		foreach ( $row as $column => $value ) {
			$columns[] = "`{$column}`";

			if ( null === $value ) {
				$placeholders[] = 'NULL';
				continue;
			}

			if ( is_int( $value ) ) {
				$placeholders[] = '%d';
				$values[]       = $value;
				continue;
			}

			$placeholders[] = '%s';
			$values[]       = (string) $value;
		}

		$sql = sprintf(
			'INSERT IGNORE INTO `%s` (%s) VALUES (%s)',
			$table,
			implode( ',', $columns ),
			implode( ',', $placeholders )
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- table from Schema::table(); values bound.
		$wpdb->query( array() === $values ? $sql : $wpdb->prepare( $sql, ...$values ) );

		// 1 means inserted, 0 means the unique key rejected it — which is exactly the answer the caller needs.
		return 1 === (int) $wpdb->rows_affected;
	}

	/**
	 * Whether a row with a given id exists.
	 *
	 * @param string $table  Table.
	 * @param string $column Column.
	 * @param string $value  Value.
	 */
	private function exists( string $table, string $column, string $value ): bool {
		global $wpdb;

		if ( '' === $value ) {
			return false;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to invalidate.
		return null !== $wpdb->get_var(
			$wpdb->prepare( 'SELECT 1 FROM %i WHERE %i = %s LIMIT 1', $table, $column, $value )
		);
	}
}
