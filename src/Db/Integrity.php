<?php
/**
 * Referential integrity, enforced in application code.
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Db;

use Inpost\VonHalsky\Log\Logger;

defined( 'ABSPATH' ) || exit;

/**
 * Cascades and orphan sweeps.
 *
 * There are no foreign keys: dbDelta cannot declare them, and under HPOS the order-table targets are
 * not stable across storage modes. So the guarantees FKs would have given are provided here plus by
 * deletion hooks, and — because hooks get bypassed by direct SQL, by `wp term delete` under odd
 * conditions, and by plugins that delete posts with $wpdb — by periodic sweeps that reconcile
 * whatever slipped through.
 */
final class Integrity {

	/**
	 * Constructor.
	 *
	 * @param Logger      $logger      Logger.
	 * @param Transaction $transaction Transaction wrapper.
	 */
	public function __construct(
		private Logger $logger,
		private Transaction $transaction
	) {}

	/**
	 * Delete an offer and every satellite row.
	 *
	 * @param int $offer_id Offer entity id.
	 *
	 * @return int Rows deleted across all tables.
	 */
	public function delete_offer_cascade( int $offer_id ): int {
		global $wpdb;

		if ( $offer_id <= 0 ) {
			return 0;
		}

		return (int) $this->transaction->run(
			function () use ( $wpdb, $offer_id ): int {
				$deleted = 0;

				// offer_attributes hangs off offer_product, so resolve that first.
				$product_table = Schema::table( Schema::OFFER_PRODUCT );
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to invalidate.
				$offer_product_id = (int) $wpdb->get_var(
					$wpdb->prepare( 'SELECT entity_id FROM %i WHERE offer_id = %d', $product_table, $offer_id )
				);

				if ( $offer_product_id > 0 ) {
					$attributes_table = Schema::table( Schema::OFFER_ATTRIBUTES );
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table.
					$deleted += (int) $wpdb->delete( $attributes_table, array( 'offer_product_id' => $offer_product_id ), array( '%d' ) );
				}

				foreach (
					array(
						Schema::OFFER_PRODUCT,
						Schema::OFFER_STOCK,
						Schema::OFFER_PRICE,
						Schema::OFFER_MANUFACTURER,
						Schema::OFFER_GPSR,
						Schema::OFFER_MANUAL,
					) as $key
				) {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table.
					$deleted += (int) $wpdb->delete( Schema::table( $key ), array( 'offer_id' => $offer_id ), array( '%d' ) );
				}

				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table.
				$deleted += (int) $wpdb->delete( Schema::table( Schema::OFFER ), array( 'entity_id' => $offer_id ), array( '%d' ) );

				return $deleted;
			}
		);
	}

	/**
	 * Remove category links whose product_cat term no longer exists.
	 *
	 * Backstop for the pre_delete_term/delete_term hooks.
	 *
	 * @return int Rows removed.
	 */
	public function sweep_orphan_category_links(): int {
		global $wpdb;

		$links = Schema::table( Schema::CATEGORY_LINK );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to invalidate.
		$removed = $wpdb->query(
			$wpdb->prepare(
				'DELETE cl FROM %i cl
				 LEFT JOIN %i tt
				        ON tt.term_id = cl.term_id AND tt.taxonomy = \'product_cat\'
				 WHERE tt.term_id IS NULL',
				$links,
				$wpdb->term_taxonomy
			)
		);

		$removed = is_numeric( $removed ) ? (int) $removed : 0;

		if ( $removed > 0 ) {
			$this->logger->info( 'Swept orphan category links.', array( 'removed' => $removed ) );
		}

		return $removed;
	}

	/**
	 * Remove category-attribute links whose attribute or category is gone.
	 *
	 * @return int Rows removed.
	 */
	public function sweep_orphan_category_attributes(): int {
		global $wpdb;

		$links      = Schema::table( Schema::CATEGORY_ATTRIBUTE );
		$attributes = Schema::table( Schema::ATTRIBUTE );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom tables, no object cache to invalidate.
		$removed = $wpdb->query(
			$wpdb->prepare(
				'DELETE ca FROM %i ca
				 LEFT JOIN %i a ON a.entity_id = ca.inpost_attribute_id
				 WHERE a.entity_id IS NULL',
				$links,
				$attributes
			)
		);

		return is_numeric( $removed ) ? (int) $removed : 0;
	}

	/**
	 * Remove dictionary options whose attribute is gone.
	 *
	 * @return int Rows removed.
	 */
	public function sweep_orphan_dictionary_options(): int {
		global $wpdb;

		$dictionary = Schema::table( Schema::ATTRIBUTE_DICTIONARY );
		$attributes = Schema::table( Schema::ATTRIBUTE );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom tables, no object cache to invalidate.
		$removed = $wpdb->query(
			$wpdb->prepare(
				'DELETE d FROM %i d
				 LEFT JOIN %i a ON a.entity_id = d.attribute_entity_id
				 WHERE a.entity_id IS NULL',
				$dictionary,
				$attributes
			)
		);

		return is_numeric( $removed ) ? (int) $removed : 0;
	}

	/**
	 * Clear the wc_order_id link when the WooCommerce order has been deleted.
	 *
	 * Leaving a dangling id would make the conversion guard believe the order already exists, so the
	 * marketplace order would never be re-imported and would silently vanish from the shop.
	 *
	 * @param int $wc_order_id WooCommerce order id.
	 *
	 * @return int Rows updated.
	 */
	public function unlink_deleted_order( int $wc_order_id ): int {
		global $wpdb;

		if ( $wc_order_id <= 0 ) {
			return 0;
		}

		$orders = Schema::table( Schema::ORDER );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to invalidate.
		$updated = $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i
				    SET wc_order_id = NULL, conversion_state = NULL, updated_at = %s
				  WHERE wc_order_id = %d',
				$orders,
				Query::now(),
				$wc_order_id
			)
		);

		$updated = is_numeric( $updated ) ? (int) $updated : 0;

		if ( $updated > 0 ) {
			$this->logger->warning(
				'WooCommerce order deleted; unlinked the InPost order so it can be re-imported.',
				array( 'wc_order_id' => $wc_order_id )
			);
		}

		return $updated;
	}

	/**
	 * Remove order-line rows whose WooCommerce order item is gone.
	 *
	 * Order_item_id points at {prefix}woocommerce_order_items, which exists under both storage modes.
	 *
	 * @return int Rows removed.
	 */
	public function sweep_orphan_order_lines(): int {
		global $wpdb;

		$lines = Schema::table( Schema::ORDER_LINES );
		$items = $wpdb->prefix . 'woocommerce_order_items';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- existence probe, nothing to cache.
		$exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $items ) );
		if ( $exists !== $items ) {
			return 0;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table joined to a core table, no object cache to invalidate.
		$removed = $wpdb->query(
			$wpdb->prepare(
				'DELETE ol FROM %i ol
				 LEFT JOIN %i oi ON oi.order_item_id = ol.order_item_id
				 WHERE oi.order_item_id IS NULL',
				$lines,
				$items
			)
		);

		return is_numeric( $removed ) ? (int) $removed : 0;
	}

	/**
	 * Run every sweep. Called by the daily housekeeping job.
	 *
	 * @return array<string, int> Sweep name => rows affected.
	 */
	public function sweep_all(): array {
		return array(
			'category_links'      => $this->sweep_orphan_category_links(),
			'category_attributes' => $this->sweep_orphan_category_attributes(),
			'dictionary_options'  => $this->sweep_orphan_dictionary_options(),
			'order_lines'         => $this->sweep_orphan_order_lines(),
		);
	}
}
