<?php
/**
 * Bulk offer operation result tracking (F10).
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Offer;

defined( 'ABSPATH' ) || exit;

/**
 * Folds per-batch bulk-operation outcomes into one report a merchant can read after the queue drains.
 *
 * A bulk action is chunked into several Action Scheduler batches (see OfferActions::BATCH). Each batch
 * calls merge() against the same stored report, so the merchant sees one summary for the whole selection —
 * "38 of 40 offers succeeded, here is what failed" — instead of the aggregate counts only ever reaching a
 * log line nobody but a developer reads.
 *
 * Framework-free on purpose: OfferActions owns the WordPress transient it is stored in, this class only
 * folds arrays, so it is testable without a WordPress bootstrap (see tests/pure-tests.php).
 */
final class BulkResult {

	/**
	 * A fresh report for a newly queued bulk operation.
	 *
	 * @param string $label Human-readable operation label, already localized.
	 * @param int    $total Number of offers queued.
	 *
	 * @return array{label:string, total:int, done:int, ok:int, failures:array<int, array{offer_id:int, message:string}>}
	 */
	public static function start( string $label, int $total ): array {
		return array(
			'label'    => $label,
			'total'    => max( 0, $total ),
			'done'     => 0,
			'ok'       => 0,
			'failures' => array(),
		);
	}

	/**
	 * Fold one batch's outcome into an existing report.
	 *
	 * @param array<string, mixed>                            $report   Report from start() or a previous merge().
	 * @param int                                             $ok       Offers that succeeded in this batch.
	 * @param array<int, array{offer_id:int, message:string}> $failures Offers that failed in this batch.
	 *
	 * @return array<string, mixed>
	 */
	public static function merge( array $report, int $ok, array $failures ): array {
		$report['done']     = (int) ( $report['done'] ?? 0 ) + $ok + count( $failures );
		$report['ok']       = (int) ( $report['ok'] ?? 0 ) + $ok;
		$report['failures'] = array_merge( (array) ( $report['failures'] ?? array() ), array_values( $failures ) );

		return $report;
	}

	/**
	 * Whether every queued offer has reported an outcome.
	 *
	 * @param array<string, mixed> $report Report.
	 */
	public static function is_complete( array $report ): bool {
		return (int) ( $report['done'] ?? 0 ) >= (int) ( $report['total'] ?? 0 );
	}
}
