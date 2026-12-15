<?php
/**
 * Recalculates InPost prices after the price settings change (GOKINT-1139).
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Offer;

use Inpost\VonHalsky\Db\Schema;
use Inpost\VonHalsky\Log\Logger;

defined( 'ABSPATH' ) || exit;

/**
 * Walks the automatic-price offers in id order and brings their InPost price in line with the settings.
 *
 * Only offers whose price actually changed are flagged for the resync job, so a settings save that changes
 * nothing for most of the catalogue costs no API calls for them. Manual prices are skipped: the settings do
 * not apply to them. One batch per call; OfferJobs chains the batches.
 */
final class OfferPriceRecalculator {

	public const BATCH_SIZE = 300;

	/**
	 * Constructor.
	 *
	 * @param OfferRepository    $offers Offer repository.
	 * @param OfferPriceResolver $prices InPost price.
	 * @param Logger             $logger Logger.
	 */
	public function __construct(
		private OfferRepository $offers,
		private OfferPriceResolver $prices,
		private Logger $logger
	) {}

	/**
	 * Recalculate one batch.
	 *
	 * @param int $after_id Continue after this offer id.
	 * @param int $limit    Batch size.
	 *
	 * @return array{last_id:int, done:bool, changed:int, flagged:int}
	 */
	public function run( int $after_id = 0, int $limit = self::BATCH_SIZE ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, no object cache to invalidate.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT o.entity_id, o.product_id, o.is_draft, o.product_removed, o.inpost_offer_id
				   FROM %i o
				   LEFT JOIN %i pr ON pr.offer_id = o.entity_id
				  WHERE o.entity_id > %d AND o.product_id > 0
				    AND (pr.price_mode IS NULL OR pr.price_mode <> %s)
			   ORDER BY o.entity_id ASC
				  LIMIT %d',
				Schema::table( Schema::OFFER ),
				Schema::table( Schema::OFFER_PRICE ),
				max( 0, $after_id ),
				OfferPriceResolver::MODE_MANUAL,
				max( 1, $limit )
			),
			ARRAY_A
		);

		$rows    = is_array( $rows ) ? $rows : array();
		$last_id = $after_id;
		$changed = 0;
		$flagged = array();

		foreach ( $rows as $row ) {
			$offer_id = (int) $row['entity_id'];
			$last_id  = $offer_id;
			$product  = wc_get_product( (int) $row['product_id'] );

			if ( ! $product instanceof \WC_Product ) {
				continue;
			}

			$stored   = $this->offers->price_row( $offer_id ) ?? array();
			$resolved = $this->prices->resolve( $product, $stored );
			$before   = number_format( (float) ( $stored['gross_price_amount'] ?? 0 ), 2, '.', '' );

			if ( $before === $resolved['amount'] && number_format( (float) ( $stored['shop_price'] ?? 0 ), 2, '.', '' ) === $resolved['shop'] ) {
				continue;
			}

			$this->offers->save_satellite(
				$offer_id,
				'price',
				array(
					'gross_price_amount' => $resolved['amount'],
					'shop_price'         => $resolved['shop'],
				)
			);

			if ( $before === $resolved['amount'] ) {
				continue;
			}

			++$changed;

			$at_inpost = '' !== trim( (string) ( $row['inpost_offer_id'] ?? '' ) );

			if ( $at_inpost && 1 !== (int) $row['is_draft'] && 1 !== (int) $row['product_removed'] ) {
				$flagged[] = $offer_id;
			}
		}

		if ( array() !== $flagged ) {
			$this->offers->flag_for_sync( $flagged );
		}

		$done = count( $rows ) < max( 1, $limit );

		if ( $changed > 0 ) {
			$this->logger->info(
				'Recalculated InPost prices after a price settings change.',
				array(
					'after_id' => $after_id,
					'changed'  => $changed,
					'flagged'  => count( $flagged ),
				)
			);
		}

		return array(
			'last_id' => $last_id,
			'done'    => $done,
			'changed' => $changed,
			'flagged' => count( $flagged ),
		);
	}
}
