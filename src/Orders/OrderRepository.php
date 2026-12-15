<?php
/**
 * Marketplace order storage (F13).
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Orders;

use Inpost\VonHalsky\Db\Query;
use Inpost\VonHalsky\Db\Schema;

defined( 'ABSPATH' ) || exit;

/**
 * The local record of marketplace orders, and the gate that stops one being imported twice.
 *
 * `claim_for_conversion()` is the important method. Duplicate orders are the worst failure this plugin can
 * produce — a shop that ships twice loses money — and "check whether wc_order_id is set, then create" is not
 * enough when Action Scheduler runs concurrent workers and a merchant can press Import at the same moment.
 *
 * So the claim is a conditional UPDATE. The WHERE clause is the mutual exclusion: MySQL decides who wins, and
 * the affected-row count tells the loser to stand down. Magento guards with an if-statement, the PrestaShop port
 * with an early return; both are correct only single-threaded.
 */
final class OrderRepository {

	public const CONVERSION_RUNNING = 'running';
	public const CONVERSION_DONE    = 'done';
	public const CONVERSION_FAILED  = 'failed';
	public const CONVERSION_SKIPPED = 'skipped';

	/**
	 * A claim older than this is presumed abandoned.
	 *
	 * Without a stale-claim rule a worker killed mid-conversion would leave the order unimportable forever.
	 */
	public const CLAIM_TIMEOUT = 600;

	/**
	 * Insert or update an order from a normalised payload.
	 *
	 * Deliberately does NOT touch wc_order_id or the conversion columns: those describe our side of the
	 * relationship, and a re-sync of the marketplace order must not disturb them.
	 *
	 * @param array<string, mixed> $order           Normalised order.
	 * @param string               $organization_id Organization id.
	 * @param string               $language        Language.
	 *
	 * @return int|false Rows affected, or false on database error.
	 */
	public function save( array $order, string $organization_id, string $language ): int|false {
		$inpost_order_id = trim( (string) ( $order['inpost_order_id'] ?? '' ) );

		if ( '' === $inpost_order_id ) {
			return 0;
		}

		$now      = Query::now();
		$currency = strtoupper( (string) ( $order['total_currency'] ?? '' ) );
		// The list shows when the buyer placed the order, not when this shop first fetched it: a backlog
		// imported in one sync otherwise reads as orders all placed in the same second.
		$placed = Query::to_utc( $order['created_at'] ?? null );

		$row = array(
			'inpost_order_id' => $inpost_order_id,
			'organization_id' => $organization_id,
			'status'          => strtoupper( (string) ( $order['status'] ?? '' ) ),
			'language'        => $language,
			'buyer_email'     => (string) ( $order['buyer_email'] ?? '' ),
			'buyer_name'      => (string) ( $order['buyer_name'] ?? '' ),
			// Written as a string so the decimal column receives the exact value the marketplace sent.
			'total_amount'    => (string) ( $order['total_amount'] ?? '0' ),
			'total_currency'  => $currency ? $currency : 'PLN',
			'items_count'     => (int) ( $order['items_count'] ?? 0 ),
			'order_data'      => (string) wp_json_encode( $order['raw'] ?? $order ),
			'synced_at'       => $now,
			'created_at'      => $placed ?? $now,
			'updated_at'      => $now,
		);

		return Query::insert_on_duplicate(
			Schema::table( Schema::ORDER ),
			array( $row ),
			array_merge(
				array(
					'organization_id',
					'status',
					'language',
					'buyer_email',
					'buyer_name',
					'total_amount',
					'total_currency',
					'items_count',
					'order_data',
					'synced_at',
					'updated_at',
				),
				// Re-syncing corrects rows stored with the fetch time; without an API date the first one stays.
				null !== $placed ? array( 'created_at' ) : array()
			)
		);
	}

	/**
	 * One order by its InPost id.
	 *
	 * @param string $inpost_order_id InPost order id.
	 *
	 * @return array<string, mixed>|null
	 */
	public function find( string $inpost_order_id ): ?array {
		global $wpdb;

		if ( '' === $inpost_order_id ) {
			return null;
		}

		$table = Schema::table( Schema::ORDER );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to invalidate.
		$row = $wpdb->get_row(
			$wpdb->prepare( 'SELECT * FROM %i WHERE inpost_order_id = %s LIMIT 1', $table, $inpost_order_id ),
			ARRAY_A
		);

		return is_array( $row ) ? $this->hydrate( $row ) : null;
	}

	/**
	 * One order by the WooCommerce order it produced.
	 *
	 * @param int $wc_order_id WooCommerce order id.
	 *
	 * @return array<string, mixed>|null
	 */
	public function find_by_wc_order( int $wc_order_id ): ?array {
		global $wpdb;

		if ( $wc_order_id <= 0 ) {
			return null;
		}

		$table = Schema::table( Schema::ORDER );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to invalidate.
		$row = $wpdb->get_row(
			$wpdb->prepare( 'SELECT * FROM %i WHERE wc_order_id = %d LIMIT 1', $table, $wc_order_id ),
			ARRAY_A
		);

		return is_array( $row ) ? $this->hydrate( $row ) : null;
	}

	/**
	 * Take exclusive responsibility for converting an order.
	 *
	 * The atomic guard against duplicate WooCommerce orders. Returns true for exactly one caller.
	 *
	 * The WHERE clause admits an order only when:
	 *   - no WooCommerce order exists for it yet, AND
	 *   - nobody else is converting it (no claim, a finished-but-failed claim, or a claim old enough to be dead)
	 *
	 * @param string $inpost_order_id InPost order id.
	 *
	 * @return bool Whether this caller may proceed.
	 */
	public function claim_for_conversion( string $inpost_order_id ): bool {
		global $wpdb;

		if ( '' === $inpost_order_id ) {
			return false;
		}

		$table = Schema::table( Schema::ORDER );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to invalidate.
		$claimed = $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i
				    SET conversion_state = %s,
				        conversion_started_at = %s,
				        conversion_error = NULL,
				        updated_at = %s
				  WHERE inpost_order_id = %s
				    AND wc_order_id IS NULL
				    AND (
				          conversion_state IS NULL
				       OR conversion_state IN ( %s, %s )
				       OR ( conversion_state = %s AND ( conversion_started_at IS NULL OR conversion_started_at < %s ) )
				    )',
				$table,
				self::CONVERSION_RUNNING,
				Query::now(),
				Query::now(),
				$inpost_order_id,
				self::CONVERSION_FAILED,
				self::CONVERSION_SKIPPED,
				self::CONVERSION_RUNNING,
				Query::now_offset( -1 * self::CLAIM_TIMEOUT )
			)
		);

		return is_numeric( $claimed ) && (int) $claimed > 0;
	}

	/**
	 * Record a successful conversion.
	 *
	 * @param string $inpost_order_id InPost order id.
	 * @param int    $wc_order_id     WooCommerce order id.
	 */
	public function mark_converted( string $inpost_order_id, int $wc_order_id ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table.
		$wpdb->update(
			Schema::table( Schema::ORDER ),
			array(
				'wc_order_id'      => $wc_order_id,
				'conversion_state' => self::CONVERSION_DONE,
				'conversion_error' => null,
				'updated_at'       => Query::now(),
			),
			array( 'inpost_order_id' => $inpost_order_id )
		);
	}

	/**
	 * Record a failed conversion, releasing the claim.
	 *
	 * @param string $inpost_order_id InPost order id.
	 * @param string $error           Reason.
	 */
	public function mark_failed( string $inpost_order_id, string $error ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table.
		$wpdb->update(
			Schema::table( Schema::ORDER ),
			array(
				'conversion_state' => self::CONVERSION_FAILED,
				'conversion_error' => mb_substr( $error, 0, 2000 ),
				'updated_at'       => Query::now(),
			),
			array( 'inpost_order_id' => $inpost_order_id )
		);
	}

	/**
	 * Record that an order will not be converted.
	 *
	 * Distinct from failed: a cancelled or refused order is not a problem to retry.
	 *
	 * @param string $inpost_order_id InPost order id.
	 * @param string $reason          Reason.
	 * @return bool Whether the database write succeeded.
	 */
	public function mark_skipped( string $inpost_order_id, string $reason ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table.
		$updated = $wpdb->update(
			Schema::table( Schema::ORDER ),
			array(
				'conversion_state' => self::CONVERSION_SKIPPED,
				'conversion_error' => mb_substr( $reason, 0, 2000 ),
				'updated_at'       => Query::now(),
			),
			array( 'inpost_order_id' => $inpost_order_id )
		);

		return false !== $updated;
	}

	/**
	 * Orders awaiting conversion.
	 *
	 * @param int $limit Batch size.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function pending_conversion( int $limit = 20 ): array {
		global $wpdb;

		$table = Schema::table( Schema::ORDER );
		$limit = max( 1, $limit );

		// Failed conversions are included so a transient problem is retried; skipped ones are not.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to invalidate.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM %i
				  WHERE wc_order_id IS NULL
				    AND ( conversion_state IS NULL OR conversion_state = %s )
			   ORDER BY created_at ASC, entity_id ASC
				  LIMIT %d',
				$table,
				self::CONVERSION_FAILED,
				$limit
			),
			ARRAY_A
		);

		return array_map( array( $this, 'hydrate' ), is_array( $rows ) ? $rows : array() );
	}

	/**
	 * Store the order lines that link WooCommerce items back to offers.
	 *
	 * Callers must resolve `order_item_id` before calling: the table is UNIQUE on that column, so rows that
	 * still carry 0 would collapse into one and silently overwrite each other's offer id. They are dropped
	 * instead of written. OrderImporter saves each item as it adds it for that reason.
	 *
	 * @param string                           $inpost_order_id InPost order id.
	 * @param array<int, array<string, mixed>> $lines           Rows with order_item_id, inpost_offer_id, quantity, price.
	 *
	 * @return int|false Rows written, or false on database error.
	 */
	public function save_lines( string $inpost_order_id, array $lines ): int|false {
		if ( array() === $lines ) {
			return 0;
		}

		$now  = Query::now();
		$rows = array();

		foreach ( $lines as $line ) {
			$order_item_id = (int) ( $line['order_item_id'] ?? 0 );

			if ( $order_item_id <= 0 ) {
				continue;
			}

			$rows[] = array(
				'order_item_id'   => $order_item_id,
				'inpost_offer_id' => (string) ( $line['inpost_offer_id'] ?? '' ),
				'inpost_order_id' => $inpost_order_id,
				'quantity'        => (int) ( $line['quantity'] ?? 0 ),
				'price'           => (string) ( $line['price'] ?? '0' ),
				'created_at'      => $now,
			);
		}

		if ( array() === $rows ) {
			return 0;
		}

		$written = Query::insert_on_duplicate(
			Schema::table( Schema::ORDER_LINES ),
			$rows,
			array( 'inpost_offer_id', 'inpost_order_id', 'quantity', 'price' )
		);

		// MySQL counts an updated row twice, so report the lines stored rather than the affected-row figure.
		return false === $written ? false : count( $rows );
	}

	/**
	 * Paginated list for the admin screen.
	 *
	 * @param array<string, mixed> $args status, search, converted, per_page, page.
	 *
	 * @return array{rows:array<int, array<string, mixed>>, total:int}
	 */
	public function paginate( array $args = array() ): array {
		global $wpdb;

		$table = Schema::table( Schema::ORDER );

		$per_page = max( 1, min( (int) ( $args['per_page'] ?? 20 ), 200 ) );
		$page     = max( 1, (int) ( $args['page'] ?? 1 ) );
		$offset   = ( $page - 1 ) * $per_page;

		$where  = array( '1=1' );
		$params = array();

		$status = strtoupper( trim( (string) ( $args['status'] ?? '' ) ) );

		if ( '' !== $status ) {
			$where[]  = 'status = %s';
			$params[] = $status;
		}

		$search = trim( (string) ( $args['search'] ?? '' ) );

		if ( '' !== $search ) {
			$like     = '%' . $wpdb->esc_like( $search ) . '%';
			$where[]  = '(inpost_order_id LIKE %s OR buyer_email LIKE %s OR buyer_name LIKE %s)';
			$params[] = $like;
			$params[] = $like;
			$params[] = $like;
		}

		$converted = $args['converted'] ?? null;

		if ( true === $converted ) {
			$where[] = 'wc_order_id IS NOT NULL';
		} elseif ( false === $converted ) {
			$where[] = 'wc_order_id IS NULL';
		}

		$where_sql = implode( ' AND ', $where );

		/*
		 * $where_sql is assembled from the literal fragments above and carries one %s/%d marker per value
		 * in $params, so the "interpolated" complaint is about a string this method built itself. The
		 * values are bound by prepare(), which the sniff cannot follow through Query::maybe_prepare().
		 */
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- the sniff only counts the %i/%d markers it can see textually and cannot evaluate the spread array_merge() call, so it undercounts against the %s markers folded in via {$where_sql}.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM %i WHERE {$where_sql} ORDER BY created_at DESC, entity_id DESC LIMIT %d OFFSET %d",
				...array_merge( array( $table ), $params, array( $per_page, $offset ) )
			),
			ARRAY_A
		);

		$total = (int) $wpdb->get_var(
			Query::maybe_prepare( "SELECT COUNT(*) FROM %i WHERE {$where_sql}", array_merge( array( $table ), $params ) )
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

		return array(
			'rows'  => array_map( array( $this, 'hydrate' ), is_array( $rows ) ? $rows : array() ),
			'total' => $total,
		);
	}

	/**
	 * Counts for the status screen.
	 *
	 * @return array{total:int, converted:int, pending:int, failed:int, skipped:int}
	 */
	public function stats(): array {
		global $wpdb;

		$table = Schema::table( Schema::ORDER );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to invalidate.
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT COUNT(*) AS total,
				        SUM(wc_order_id IS NOT NULL) AS converted,
				        SUM(wc_order_id IS NULL AND (conversion_state IS NULL OR conversion_state = %s)) AS pending,
				        SUM(conversion_state = %s) AS failed,
				        SUM(conversion_state = %s) AS skipped
				   FROM %i',
				self::CONVERSION_FAILED,
				self::CONVERSION_FAILED,
				self::CONVERSION_SKIPPED,
				$table
			),
			ARRAY_A
		);

		return array(
			'total'     => (int) ( $row['total'] ?? 0 ),
			'converted' => (int) ( $row['converted'] ?? 0 ),
			'pending'   => (int) ( $row['pending'] ?? 0 ),
			'failed'    => (int) ( $row['failed'] ?? 0 ),
			'skipped'   => (int) ( $row['skipped'] ?? 0 ),
		);
	}

	/**
	 * Decode a row.
	 *
	 * @param array<string, mixed> $row Raw row.
	 *
	 * @return array<string, mixed>
	 */
	private function hydrate( array $row ): array {
		$row['entity_id']   = (int) ( $row['entity_id'] ?? 0 );
		$row['items_count'] = (int) ( $row['items_count'] ?? 0 );
		$row['wc_order_id'] = isset( $row['wc_order_id'] ) && null !== $row['wc_order_id']
			? (int) $row['wc_order_id']
			: null;

		$decoded           = json_decode( (string) ( $row['order_data'] ?? '' ), true );
		$row['order_data'] = is_array( $decoded ) ? $decoded : array();

		return $row;
	}
}
