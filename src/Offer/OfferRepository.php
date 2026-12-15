<?php
/**
 * Offer aggregate persistence.
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Offer;

use Inpost\VonHalsky\Db\Query;
use Inpost\VonHalsky\Db\Schema;
use Inpost\VonHalsky\Db\Transaction;

defined( 'ABSPATH' ) || exit;

/**
 * Reads and writes the offer aggregate: the offer row plus its seven satellite tables.
 *
 * The important design decision here is that there are **two separate write paths**, and they must never be
 * merged:
 *
 *   save_local()    the merchant's data — product fields, price, stock, GPSR, policies, draft flag
 *   save_remote()   InPost's data — status, inpost_offer_id, command state, rejection reasons, synced_at
 *
 * Magento arrives at the same split but expresses it as raw SQL scattered through a 989-line service, with a
 * comment explaining that using the ORM there "would clobber InPost-managed columns". That is the right
 * instinct and the wrong mechanism: the constraint lives in a comment, so the next person to add a field has
 * to know about it. Here it is enforced by the method signatures — save_local() physically cannot write
 * `status`, and save_remote() physically cannot write `ean`.
 *
 * Why it matters concretely: a merchant editing a price while a sync is refreshing the status must not have
 * their edit overwrite the fresh status, and the sync must not overwrite their price with the stale value it
 * read a second ago.
 */
final class OfferRepository {

	/**
	 * Columns owned by the merchant.
	 */
	private const LOCAL_COLUMNS = array(
		'product_id',
		'organization_id',
		'is_draft',
		'language',
		'inpost_category_id',
		'shipping_time',
		'affiliation_product_url',
		'post_sale_return_policy',
		'post_sale_complaint_policy',
		'external_id',
		'store_id',
		// Shop-side state: the product was trashed, deleted or unpublished (GOKINT-1146).
		'product_removed',
	);

	/**
	 * Columns owned by the API and the send pipeline.
	 */
	private const REMOTE_COLUMNS = array(
		'inpost_offer_id',
		'status',
		'inpost_validation',
		'inpost_validation_status',
		'inpost_rejection_reasons',
		'last_api_error',
		'require_api_sync',
		'inpost_command_id',
		'command_status',
		'command_retry_count',
		'last_api_sync_at',
		'synced_at',
	);

	/**
	 * Satellite tables keyed by their Schema constant, each joined on offer_id.
	 */
	private const SATELLITES = array(
		'product'      => Schema::OFFER_PRODUCT,
		'price'        => Schema::OFFER_PRICE,
		'stock'        => Schema::OFFER_STOCK,
		'manufacturer' => Schema::OFFER_MANUFACTURER,
		'gpsr'         => Schema::OFFER_GPSR,
	);

	/**
	 * Maximum number of manuals accepted by the InPost offer contract.
	 */
	public const MAX_MANUALS = 20;

	/**
	 * Maximum number of submitted manuals retained locally for validation before sending.
	 */
	private const MAX_STORED_MANUALS = 100;

	/**
	 * Constructor.
	 *
	 * @param Transaction $transaction Transaction helper.
	 */
	public function __construct( private Transaction $transaction ) {}

	/**
	 * One offer row.
	 *
	 * @param int $offer_id Offer id.
	 *
	 * @return array<string, mixed>|null
	 */
	public function find( int $offer_id ): ?array {
		global $wpdb;

		if ( $offer_id <= 0 ) {
			return null;
		}

		$table = Schema::table( Schema::OFFER );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to invalidate.
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE entity_id = %d', $table, $offer_id ), ARRAY_A );

		return is_array( $row ) ? $this->hydrate( $row ) : null;
	}

	/**
	 * One offer by its InPost id.
	 *
	 * @param string $inpost_offer_id InPost offer id.
	 *
	 * @return array<string, mixed>|null
	 */
	public function find_by_inpost_id( string $inpost_offer_id ): ?array {
		global $wpdb;

		if ( '' === $inpost_offer_id ) {
			return null;
		}

		$table = Schema::table( Schema::OFFER );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to invalidate.
		$row = $wpdb->get_row(
			$wpdb->prepare( 'SELECT * FROM %i WHERE inpost_offer_id = %s LIMIT 1', $table, $inpost_offer_id ),
			ARRAY_A
		);

		return is_array( $row ) ? $this->hydrate( $row ) : null;
	}

	/**
	 * Offers for a WooCommerce product.
	 *
	 * @param int $product_id Product id.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function find_by_product( int $product_id ): array {
		global $wpdb;

		if ( $product_id <= 0 ) {
			return array();
		}

		$table = Schema::table( Schema::OFFER );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to invalidate.
		$rows = $wpdb->get_results(
			$wpdb->prepare( 'SELECT * FROM %i WHERE product_id = %d ORDER BY entity_id DESC', $table, $product_id ),
			ARRAY_A
		);

		return array_map( array( $this, 'hydrate' ), is_array( $rows ) ? $rows : array() );
	}

	/**
	 * Offers for several products in one query, newest first - a variable product's variations, for example.
	 *
	 * @param int[] $product_ids Product or variation ids.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function find_by_products( array $product_ids ): array {
		global $wpdb;

		$ids = array_values( array_filter( array_map( 'intval', $product_ids ), static fn( int $id ): bool => $id > 0 ) );

		if ( array() === $ids ) {
			return array();
		}

		$table   = Schema::table( Schema::OFFER );
		$id_list = Query::id_list( $ids );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to invalidate.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- {$id_list} is built by Query::id_list(), which absint()s every element.
				"SELECT * FROM %i WHERE product_id IN ({$id_list}) ORDER BY entity_id DESC",
				$table
			),
			ARRAY_A
		);

		return array_map( array( $this, 'hydrate' ), is_array( $rows ) ? $rows : array() );
	}

	/**
	 * The full aggregate: offer plus satellites plus attributes.
	 *
	 * @param int $offer_id Offer id.
	 *
	 * @return array<string, mixed>|null
	 */
	public function load_aggregate( int $offer_id ): ?array {
		global $wpdb;

		$offer = $this->find( $offer_id );

		if ( null === $offer ) {
			return null;
		}

		foreach ( self::SATELLITES as $key => $schema_key ) {
			$table = Schema::table( $schema_key );

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to invalidate.
			$row = $wpdb->get_row(
				$wpdb->prepare( 'SELECT * FROM %i WHERE offer_id = %d LIMIT 1', $table, $offer_id ),
				ARRAY_A
			);

			$offer[ $key ] = is_array( $row ) ? $row : array();
		}

		// Manuals are the one satellite with many rows per offer.
		$manuals = Schema::table( Schema::OFFER_MANUAL );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to invalidate.
		$offer['manuals'] = (array) $wpdb->get_results(
			$wpdb->prepare( 'SELECT * FROM %i WHERE offer_id = %d ORDER BY entity_id ASC', $manuals, $offer_id ),
			ARRAY_A
		);

		$offer['attributes'] = $this->load_attributes( $offer_id );

		return $offer;
	}

	/**
	 * Replace all manuals belonging to an offer.
	 *
	 * The delete and inserts are one unit so an interrupted form save cannot leave a mixture of old and new
	 * ordering. The caller supplies already-sanitized values; the repository still caps the row count because
	 * this is the last boundary before custom-table writes.
	 *
	 * @param int                              $offer_id Offer id.
	 * @param array<int, array<string, mixed>> $manuals  Rows with title, url and optional sort_order.
	 *
	 * @return int|false Number of rows saved, or false on database error.
	 */
	public function replace_manuals( int $offer_id, array $manuals ): int|false {
		global $wpdb;

		if ( $offer_id <= 0 ) {
			return false;
		}

		$table = Schema::table( Schema::OFFER_MANUAL );
		$rows  = array_slice( $manuals, 0, self::MAX_STORED_MANUALS );

		try {
			return $this->transaction->run(
				static function () use ( $wpdb, $table, $offer_id, $rows ): int {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table.
					$deleted = $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE offer_id = %d', $table, $offer_id ) );

					if ( false === $deleted ) {
						throw new \RuntimeException( 'Could not delete existing offer manuals.' );
					}

					foreach ( $rows as $index => $manual ) {
						$title = (string) ( $manual['title'] ?? '' );
						$url   = (string) ( $manual['url'] ?? '' );

						// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table.
						$inserted = $wpdb->query(
							$wpdb->prepare(
								'INSERT INTO %i (offer_id, title, url, sort_order) VALUES (%d, %s, %s, %d)',
								$table,
								$offer_id,
								$title,
								$url,
								(int) ( $manual['sort_order'] ?? $index )
							)
						);

						if ( false === $inserted ) {
							throw new \RuntimeException( 'Could not insert offer manual.' );
						}
					}

					return count( $rows );
				}
			);
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	/**
	 * Create an offer row.
	 *
	 * @param array<string, mixed> $data Local columns only.
	 *
	 * @return int New offer id, or 0 on failure.
	 */
	public function create( array $data ): int {
		global $wpdb;

		$now = Query::now();

		$row = array_merge(
			array(
				'status'                   => OfferStatus::DRAFT,
				'is_draft'                 => 1,
				'inpost_validation_status' => OfferStatus::VALIDATION_PENDING,
				'require_api_sync'         => 0,
				'command_retry_count'      => 0,
				'created_at'               => $now,
				'updated_at'               => $now,
			),
			$this->filter_columns( $data, self::LOCAL_COLUMNS )
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table.
		$inserted = $wpdb->insert( Schema::table( Schema::OFFER ), $row );

		return $inserted ? (int) $wpdb->insert_id : 0;
	}

	/**
	 * Write merchant-owned fields.
	 *
	 * Cannot touch status, command state or validation results — see the class docblock.
	 *
	 * @param int                  $offer_id Offer id.
	 * @param array<string, mixed> $data     Local columns.
	 *
	 * @return bool Whether anything was written.
	 */
	public function save_local( int $offer_id, array $data ): bool {
		global $wpdb;

		if ( $offer_id <= 0 ) {
			return false;
		}

		$row = $this->filter_columns( $data, self::LOCAL_COLUMNS );

		if ( array() === $row ) {
			return false;
		}

		$row['updated_at'] = Query::now();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table.
		return false !== $wpdb->update( Schema::table( Schema::OFFER ), $row, array( 'entity_id' => $offer_id ) );
	}

	/**
	 * Write API-owned fields.
	 *
	 * @param int                  $offer_id Offer id.
	 * @param array<string, mixed> $data     Remote columns.
	 *
	 * @return bool Whether anything was written.
	 */
	public function save_remote( int $offer_id, array $data ): bool {
		global $wpdb;

		if ( $offer_id <= 0 ) {
			return false;
		}

		$row = $this->filter_columns( $data, self::REMOTE_COLUMNS, true );

		if ( array() === $row ) {
			return false;
		}

		$row['updated_at'] = Query::now();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table.
		return false !== $wpdb->update( Schema::table( Schema::OFFER ), $row, array( 'entity_id' => $offer_id ) );
	}

	/**
	 * Persist a validation result.
	 *
	 * The verdict is derived from the issues rather than accepted from the caller, so the two can never
	 * disagree.
	 *
	 * @param int                              $offer_id Offer id.
	 * @param array<int, array<string, mixed>> $issues   Validation issues.
	 */
	public function save_validation( int $offer_id, array $issues ): bool {
		return $this->save_remote(
			$offer_id,
			array(
				'inpost_validation'        => wp_json_encode( $issues ),
				'inpost_validation_status' => OfferStatus::validation_verdict( $issues ),
			)
		);
	}

	/**
	 * Write a satellite row.
	 *
	 * Every satellite is unique on offer_id, so this is an upsert.
	 *
	 * @param int                  $offer_id Offer id.
	 * @param string               $key      Satellite key from SATELLITES.
	 * @param array<string, mixed> $data     Row data.
	 */
	public function save_satellite( int $offer_id, string $key, array $data ): bool {
		if ( $offer_id <= 0 || ! isset( self::SATELLITES[ $key ] ) || array() === $data ) {
			return false;
		}

		$row = array_merge(
			$data,
			array(
				'offer_id'   => $offer_id,
				'updated_at' => Query::now(),
			)
		);

		// Only the product table has a created_at column among these satellites.
		if ( 'product' === $key ) {
			$row['created_at'] = Query::now();
		} elseif ( 'gpsr' === $key ) {
			unset( $row['created_at'] );
		}

		$update = array_values(
			array_diff( array_keys( $row ), array( 'offer_id', 'created_at' ) )
		);

		return false !== Query::insert_on_duplicate( Schema::table( self::SATELLITES[ $key ] ), array( $row ), $update );
	}

	/**
	 * An offer's stored price row (gross_price_amount, tax_rate_info, price_mode, manual_price, shop_price).
	 *
	 * @param int $offer_id Offer id.
	 *
	 * @return array<string, mixed>|null Null when the offer has no price row yet.
	 */
	public function price_row( int $offer_id ): ?array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to invalidate.
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT gross_price_amount, gross_price_currency, tax_rate_info, price_mode, manual_price, shop_price FROM %i WHERE offer_id = %d',
				Schema::table( Schema::OFFER_PRICE ),
				$offer_id
			),
			ARRAY_A
		);

		return is_array( $row ) ? $row : null;
	}

	/**
	 * Replace an offer's attribute values.
	 *
	 * @param int                              $offer_id   Offer id.
	 * @param string                           $category_id InPost category id.
	 * @param array<int, array<string, mixed>> $attributes  Rows with inpost_attribute_id, attribute_id, values and
	 *                                                      value_source (product|manual|hint, default manual).
	 * @param string                           $language    Language.
	 * @return int|false Number of rows saved, or false on database error.
	 */
	public function replace_attributes( int $offer_id, string $category_id, array $attributes, string $language ): int|false {
		global $wpdb;

		$product = $this->offer_product_id( $offer_id );

		if ( 0 === $product ) {
			return 0;
		}

		$table = Schema::table( Schema::OFFER_ATTRIBUTES );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to invalidate.
		$deleted = $wpdb->query(
			$wpdb->prepare(
				'DELETE FROM %i WHERE offer_product_id = %d AND inpost_category_id = %s',
				$table,
				$product,
				$category_id
			)
		);
		if ( false === $deleted ) {
			return false;
		}

		if ( array() === $attributes ) {
			return 0;
		}

		$now  = Query::now();
		$rows = array();

		foreach ( $attributes as $attribute ) {
			$uuid = (string) ( $attribute['inpost_attribute_id'] ?? '' );

			if ( '' === $uuid ) {
				continue;
			}

			$rows[] = array(
				'offer_product_id'    => $product,
				'inpost_category_id'  => $category_id,
				'inpost_attribute_id' => $uuid,
				'attribute_id'        => (int) ( $attribute['attribute_id'] ?? 0 ),
				'attribute_values'    => wp_json_encode( array_values( (array) ( $attribute['values'] ?? array() ) ) ),
				'value_source'        => in_array( $attribute['value_source'] ?? '', array( 'product', 'manual', 'hint' ), true )
					? (string) $attribute['value_source']
					: 'manual',
				'lang'                => $language,
				'created_at'          => $now,
				'updated_at'          => $now,
			);
		}

		if ( array() === $rows ) {
			return 0;
		}

		$inserted = Query::insert_on_duplicate(
			$table,
			$rows,
			array( 'attribute_id', 'attribute_values', 'value_source', 'updated_at' )
		);

		return false === $inserted ? false : count( $rows );
	}

	/**
	 * An offer's stored attribute values.
	 *
	 * @param int $offer_id Offer id.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function load_attributes( int $offer_id ): array {
		global $wpdb;

		$product = $this->offer_product_id( $offer_id );

		if ( 0 === $product ) {
			return array();
		}

		$table = Schema::table( Schema::OFFER_ATTRIBUTES );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to invalidate.
		$rows = $wpdb->get_results(
			$wpdb->prepare( 'SELECT * FROM %i WHERE offer_product_id = %d', $table, $product ),
			ARRAY_A
		);

		return array_map(
			static function ( array $row ): array {
				$values              = json_decode( (string) ( $row['attribute_values'] ?? '' ), true );
				$row['values']       = is_array( $values ) ? $values : array();
				$row['attribute_id'] = (int) ( $row['attribute_id'] ?? 0 );

				return $row;
			},
			is_array( $rows ) ? $rows : array()
		);
	}

	/**
	 * Flag offers for resend.
	 *
	 * @param int[] $offer_ids Offer ids.
	 *
	 * @return int Rows flagged.
	 */
	public function flag_for_sync( array $offer_ids ): int {
		global $wpdb;

		$ids = array_values( array_filter( array_map( 'intval', $offer_ids ) ) );

		if ( array() === $ids ) {
			return 0;
		}

		$table   = Schema::table( Schema::OFFER );
		$id_list = Query::id_list( $ids );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to invalidate.
		$updated = $wpdb->query(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- {$id_list} is built by Query::id_list(), which absint()s every element.
				"UPDATE %i SET require_api_sync = 1, updated_at = %s WHERE entity_id IN ({$id_list})",
				$table,
				Query::now()
			)
		);

		return is_numeric( $updated ) ? (int) $updated : 0;
	}

	/**
	 * Offers awaiting a resend.
	 *
	 * @param int $limit Batch size.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function pending_resync( int $limit ): array {
		global $wpdb;

		$table = Schema::table( Schema::OFFER );
		$limit = max( 1, $limit );

		/*
		 * The LIMIT is applied here, unlike Magento's SyncUpdatedOffers, which reads its configured limit and
		 * then never applies it to the collection — so that run is unbounded and a large catalogue can spend
		 * an entire cron window in one job.
		 *
		 * Offers with a command in flight are excluded: sending again while a create is pending would produce
		 * a second offer.
		 */
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to invalidate.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM %i
				  WHERE require_api_sync = 1
				    AND is_draft = 0
				    AND product_removed = 0
				    AND (command_status IS NULL OR command_status <> %s)
			   ORDER BY last_api_sync_at IS NULL DESC, last_api_sync_at ASC, entity_id ASC
				  LIMIT %d',
				$table,
				CommandDecision::STATUS_PENDING,
				$limit
			),
			ARRAY_A
		);

		return array_map( array( $this, 'hydrate' ), is_array( $rows ) ? $rows : array() );
	}

	/**
	 * Offers with a command still in flight.
	 *
	 * @param int $limit Batch size.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function pending_commands( int $limit ): array {
		global $wpdb;

		$table = Schema::table( Schema::OFFER );
		$limit = max( 1, $limit );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to invalidate.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM %i
				  WHERE command_status = %s AND inpost_command_id IS NOT NULL AND is_draft = 0
			   ORDER BY last_api_sync_at ASC, entity_id ASC
				  LIMIT %d',
				$table,
				CommandDecision::STATUS_PENDING,
				$limit
			),
			ARRAY_A
		);

		return array_map( array( $this, 'hydrate' ), is_array( $rows ) ? $rows : array() );
	}

	/**
	 * Offers ordered by staleness, for the bounded refresh job.
	 *
	 * Replaces Magento's retention fallback, which refreshes EVERY published offer on every events run — one
	 * API call per offer every fifteen minutes, the largest scaling hazard in that module. Ordering by
	 * staleness and taking a fixed number per run gives the same eventual coverage with a fixed cost.
	 *
	 * @param int $limit Batch size.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function stalest_published( int $limit ): array {
		global $wpdb;

		$table = Schema::table( Schema::OFFER );
		$limit = max( 1, $limit );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to invalidate.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM %i
				  WHERE inpost_offer_id IS NOT NULL AND inpost_offer_id <> \'\' AND is_draft = 0
			   ORDER BY synced_at IS NULL DESC, synced_at ASC
				  LIMIT %d',
				$table,
				$limit
			),
			ARRAY_A
		);

		return array_map( array( $this, 'hydrate' ), is_array( $rows ) ? $rows : array() );
	}

	/**
	 * Delete an offer and everything hanging off it.
	 *
	 * @param int $offer_id Offer id.
	 */
	public function delete( int $offer_id ): bool {
		global $wpdb;

		if ( $offer_id <= 0 ) {
			return false;
		}

		return (bool) $this->transaction->run(
			function () use ( $wpdb, $offer_id ): bool {
				$product_id = $this->offer_product_id( $offer_id );

				if ( $product_id > 0 ) {
					$attributes = Schema::table( Schema::OFFER_ATTRIBUTES );
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to invalidate.
					$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE offer_product_id = %d', $attributes, $product_id ) );
				}

				foreach (
					array(
						Schema::OFFER_PRODUCT,
						Schema::OFFER_PRICE,
						Schema::OFFER_STOCK,
						Schema::OFFER_MANUFACTURER,
						Schema::OFFER_GPSR,
						Schema::OFFER_MANUAL,
					) as $schema_key
				) {
					$table = Schema::table( $schema_key );
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to invalidate.
					$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE offer_id = %d', $table, $offer_id ) );
				}

				$offers = Schema::table( Schema::OFFER );
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to invalidate.
				$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE entity_id = %d', $offers, $offer_id ) );

				return true;
			}
		);
	}

	/**
	 * Offer ids matching a set of CLI/bulk-action filters.
	 *
	 * Deliberately narrower than OfferTable's list query: this returns bare ids for driving a bulk
	 * operation, not rows for rendering — no joins, no pagination, no free-text search. `category` filters
	 * on the InPost category id already stored directly on the offer row, not a WooCommerce product-category
	 * taxonomy term, so it needs no join.
	 *
	 * @param array{ids?:int[], category?:string, status?:string, exclude_draft?:bool} $filters Filters.
	 *
	 * @return int[]
	 */
	public function find_ids_by_filter( array $filters ): array {
		global $wpdb;

		$table  = Schema::table( Schema::OFFER );
		$where  = array( '1=1' );
		$params = array();

		if ( ! empty( $filters['ids'] ) ) {
			$ids = array_values( array_filter( array_map( 'intval', (array) $filters['ids'] ) ) );

			if ( array() === $ids ) {
				return array();
			}

			$where[] = 'entity_id IN (' . Query::id_list( $ids ) . ')';
		}

		if ( ! empty( $filters['category'] ) ) {
			$where[]  = 'inpost_category_id = %s';
			$params[] = (string) $filters['category'];
		}

		if ( ! empty( $filters['status'] ) ) {
			$where[]  = 'status = %s';
			$params[] = strtoupper( (string) $filters['status'] );
		}

		if ( ! empty( $filters['exclude_draft'] ) ) {
			$where[] = 'is_draft = 0';
		}

		$sql = "SELECT entity_id FROM `{$table}` WHERE " . implode( ' AND ', $where ) . ' ORDER BY entity_id ASC';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- identifier from Schema::table(); $where built from literal fragments and whitelisted columns, values bound via Query::maybe_prepare().
		$rows = $wpdb->get_col( Query::maybe_prepare( $sql, $params ) );

		return array_map( 'intval', is_array( $rows ) ? $rows : array() );
	}

	/**
	 * Counts by status, for the list table's view links.
	 *
	 * @return array<string, int>
	 */
	public function status_counts(): array {
		global $wpdb;

		$table = Schema::table( Schema::OFFER );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to invalidate.
		$rows = $wpdb->get_results(
			$wpdb->prepare( 'SELECT status, COUNT(*) AS n FROM %i GROUP BY status', $table ),
			ARRAY_A
		);

		$counts = array();

		foreach ( (array) $rows as $row ) {
			$counts[ (string) $row['status'] ] = (int) $row['n'];
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to invalidate.
		$counts['all'] = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $table ) );

		return $counts;
	}

	/**
	 * The offer_product row id for an offer.
	 *
	 * @param int $offer_id Offer id.
	 */
	private function offer_product_id( int $offer_id ): int {
		global $wpdb;

		$table = Schema::table( Schema::OFFER_PRODUCT );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to invalidate.
		return (int) $wpdb->get_var(
			$wpdb->prepare( 'SELECT entity_id FROM %i WHERE offer_id = %d LIMIT 1', $table, $offer_id )
		);
	}

	/**
	 * Keep only permitted columns.
	 *
	 * @param array<string, mixed> $data         Input.
	 * @param string[]             $allowed      Permitted column names.
	 * @param bool                 $allow_nulls  Whether explicit nulls survive (remote writes need to clear
	 *                                           inpost_offer_id and command ids).
	 *
	 * @return array<string, mixed>
	 */
	private function filter_columns( array $data, array $allowed, bool $allow_nulls = false ): array {
		$row = array();

		foreach ( $allowed as $column ) {
			if ( ! array_key_exists( $column, $data ) ) {
				continue;
			}

			if ( null === $data[ $column ] && ! $allow_nulls ) {
				continue;
			}

			$row[ $column ] = $data[ $column ];
		}

		return $row;
	}

	/**
	 * Decode JSON columns and normalise types.
	 *
	 * @param array<string, mixed> $row Raw row.
	 *
	 * @return array<string, mixed>
	 */
	private function hydrate( array $row ): array {
		$row['entity_id']           = (int) ( $row['entity_id'] ?? 0 );
		$row['product_id']          = (int) ( $row['product_id'] ?? 0 );
		$row['is_draft']            = 1 === (int) ( $row['is_draft'] ?? 0 );
		$row['require_api_sync']    = 1 === (int) ( $row['require_api_sync'] ?? 0 );
		$row['product_removed']     = 1 === (int) ( $row['product_removed'] ?? 0 );
		$row['command_retry_count'] = (int) ( $row['command_retry_count'] ?? 0 );

		foreach ( array( 'inpost_validation', 'inpost_rejection_reasons' ) as $column ) {
			$decoded        = json_decode( (string) ( $row[ $column ] ?? '' ), true );
			$row[ $column ] = is_array( $decoded ) ? $decoded : array();
		}

		return $row;
	}
}
