<?php
/**
 * Transaction wrapper.
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Db;

use Inpost\VonHalsky\Log\Logger;

defined( 'ABSPATH' ) || exit;

/**
 * Nestable transactions over $wpdb.
 *
 * WordPress has no transaction API, so this issues raw START TRANSACTION / COMMIT / ROLLBACK. Two
 * consequences that must be respected by callers:
 *
 *  1. On MyISAM these statements are accepted and silently do nothing. SchemaInspector::is_innodb()
 *     is checked once and the wrapper degrades to a bare call with a logged warning, rather than
 *     pretending to be atomic.
 *
 *  2. Nothing outside MySQL rolls back. Never put wp_cache_*, update_option, do_action or an HTTP
 *     call inside run() — use after_commit() for those, which only fires on success.
 */
final class Transaction {

	/**
	 * How deeply run() is currently nested.
	 *
	 * Zero means no transaction is open; the outermost call owns START/COMMIT, every nested call
	 * owns a savepoint.
	 *
	 * @var int
	 */
	private int $depth = 0;

	/**
	 * Callbacks queued for after the outermost commit.
	 *
	 * @var array<int, callable>
	 */
	private array $after_commit = array();

	/**
	 * Constructor.
	 *
	 * @param Logger $logger Logger.
	 */
	public function __construct( private Logger $logger ) {}

	/**
	 * Run a callback inside a transaction (or a savepoint when nested).
	 *
	 * @template T
	 * @param callable(): T $callback Work to perform.
	 *
	 * @return mixed The callback's return value.
	 *
	 * @throws \Throwable Re-thrown after rollback.
	 */
	public function run( callable $callback ): mixed {
		global $wpdb;

		if ( ! SchemaInspector::is_innodb() ) {
			$this->logger->warning( 'Transaction requested but storage engine is not InnoDB; running without atomicity.' );
			$result = $callback();
			$this->flush_after_commit();
			return $result;
		}

		$savepoint = null;

		if ( 0 === $this->depth ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- transaction control.
			$wpdb->query( 'START TRANSACTION' );
		} else {
			$savepoint = 'inpost_vh_sp' . $this->depth;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- transaction control.
			$wpdb->query( $wpdb->prepare( 'SAVEPOINT %i', $savepoint ) );
		}

		++$this->depth;

		try {
			$result = $callback();
		} catch ( \Throwable $e ) {
			--$this->depth;

			if ( 0 === $this->depth ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- transaction control.
				$wpdb->query( 'ROLLBACK' );
				$this->after_commit = array();
			} elseif ( null !== $savepoint ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- transaction control.
				$wpdb->query( $wpdb->prepare( 'ROLLBACK TO SAVEPOINT %i', $savepoint ) );
			}

			throw $e;
		}

		--$this->depth;

		if ( 0 === $this->depth ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- transaction control.
			$wpdb->query( 'COMMIT' );
			$this->flush_after_commit();
		} elseif ( null !== $savepoint ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- transaction control.
			$wpdb->query( $wpdb->prepare( 'RELEASE SAVEPOINT %i', $savepoint ) );
		}

		return $result;
	}

	/**
	 * Queue a side effect to run only if the outermost transaction commits.
	 *
	 * This is where cache invalidation, option writes and do_action() calls belong.
	 *
	 * @param callable $callback Side effect.
	 */
	public function after_commit( callable $callback ): void {
		if ( 0 === $this->depth ) {
			$callback();
			return;
		}

		$this->after_commit[] = $callback;
	}

	/**
	 * Whether a transaction is currently open.
	 */
	public function in_transaction(): bool {
		return $this->depth > 0;
	}

	/**
	 * Fire and clear queued side effects.
	 */
	private function flush_after_commit(): void {
		$callbacks          = $this->after_commit;
		$this->after_commit = array();

		foreach ( $callbacks as $callback ) {
			try {
				$callback();
			} catch ( \Throwable $e ) {
				// A failed side effect must not undo committed data.
				$this->logger->error(
					'after_commit callback failed.',
					array( 'exception' => $e->getMessage() )
				);
			}
		}
	}
}
