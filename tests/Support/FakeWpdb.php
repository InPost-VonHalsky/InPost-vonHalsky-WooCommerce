<?php
/**
 * Test double for $wpdb.
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Tests\Support;

/**
 * A minimal, in-memory $wpdb double: no real database, just enough surface for the repositories to run
 * against, plus a call log so tests can assert what SQL/data they attempted to send.
 *
 * Canned results are one-shot (set `next_get_row`/`next_get_results` before the call that should consume
 * them) because that is how a repository test reads: arrange the row the query should find, act, assert.
 */
final class FakeWpdb {

	public string $prefix = 'wp_';

	public int $insert_id = 0;

	public int $rows_affected = 0;

	/** @var array<int, array{method:string, args:array<mixed>}> */
	public array $calls = array();

	/** @var array<string, mixed>|null */
	public ?array $next_get_row = null;

	/**
	 * Optional queue of one-shot get_row() results, consumed first-in-first-out before falling back to
	 * next_get_row. Use this when a code path calls get_row() more than once per test (e.g. importing a
	 * batch, where each item re-reads its own row) and each call must answer differently.
	 *
	 * @var array<int, array<string, mixed>|null>
	 */
	public array $get_row_queue = array();

	/** @var array<int, array<string, mixed>> */
	public array $next_get_results = array();

	/**
	 * Optional queue of one-shot get_results() batches, consumed first-in-first-out before falling back
	 * to next_get_results. Use this when a repository issues more than one get_results() call per test
	 * (e.g. the relation query followed by a dictionary lookup) and each must answer differently.
	 *
	 * @var array<int, array<int, array<string, mixed>>>
	 */
	public array $get_results_queue = array();

	public mixed $next_get_var = null;

	/**
	 * Optional queue of one-shot get_var() results, consumed first-in-first-out before falling back to
	 * next_get_var. Use this when a repository makes more than one get_var() call per test and each must
	 * answer differently (e.g. a label lookup, then an id-fallback lookup).
	 *
	 * @var array<int, mixed>
	 */
	public array $get_var_queue = array();

	/** @var array<int, mixed> */
	public array $next_get_col = array();

	/** @var bool|int */
	public $next_insert_result = true;

	/** @var bool|int */
	public $next_update_result = 1;

	/** @var int|false */
	public $next_query_result = 1;

	/**
	 * @param mixed ...$args
	 */
	public function prepare( string $query, ...$args ): string {
		$this->log( 'prepare', array( $query, $args ) );

		if ( array() === $args ) {
			return $query;
		}

		if ( 1 === count( $args ) && is_array( $args[0] ) ) {
			$args = $args[0];
		}

		$i = 0;

		return (string) preg_replace_callback(
			'/%[sdf]/',
			function ( array $m ) use ( $args, &$i ) {
				$value = $args[ $i ] ?? '';
				++$i;

				return match ( $m[0] ) {
					'%d'    => (string) (int) $value,
					'%f'    => (string) (float) $value,
					default => "'" . addslashes( (string) $value ) . "'",
				};
			},
			$query
		);
	}

	/**
	 * @param array<string, mixed> $data
	 * @param string[]|string|null $format
	 */
	public function insert( string $table, array $data, $format = null ) {
		$this->log( 'insert', array( $table, $data, $format ) );

		if ( $this->next_insert_result ) {
			++$this->insert_id;
		}

		return $this->next_insert_result;
	}

	/**
	 * @param array<string, mixed> $data
	 * @param array<string, mixed> $where
	 * @param string[]|string|null $format
	 * @param string[]|string|null $where_format
	 */
	public function update( string $table, array $data, array $where, $format = null, $where_format = null ) {
		$this->log( 'update', array( $table, $data, $where, $format, $where_format ) );

		return $this->next_update_result;
	}

	public function query( string $query ) {
		$this->log( 'query', array( $query ) );

		return $this->next_query_result;
	}

	/**
	 * @return array<string, mixed>|null
	 */
	public function get_row( string $query, string $output = 'OBJECT' ): ?array {
		$this->log( 'get_row', array( $query, $output ) );

		if ( array() !== $this->get_row_queue ) {
			return array_shift( $this->get_row_queue );
		}

		$row                = $this->next_get_row;
		$this->next_get_row = null;

		return $row;
	}

	/**
	 * @return array<int, array<string, mixed>>
	 */
	public function get_results( string $query, string $output = 'OBJECT' ): array {
		$this->log( 'get_results', array( $query, $output ) );

		if ( array() !== $this->get_results_queue ) {
			return array_shift( $this->get_results_queue );
		}

		return $this->next_get_results;
	}

	public function get_var( string $query ) {
		$this->log( 'get_var', array( $query ) );

		if ( array() !== $this->get_var_queue ) {
			return array_shift( $this->get_var_queue );
		}

		return $this->next_get_var;
	}

	/**
	 * @return array<int, mixed>
	 */
	public function get_col( string $query ): array {
		$this->log( 'get_col', array( $query ) );

		return $this->next_get_col;
	}

	public function esc_like( string $text ): string {
		return addcslashes( $text, '_%\\' );
	}

	/**
	 * @return array<int, array{method:string, args:array<mixed>}>
	 */
	public function calls_to( string $method ): array {
		return array_values( array_filter( $this->calls, static fn( array $c ): bool => $method === $c['method'] ) );
	}

	/**
	 * @param array<mixed> $args
	 */
	private function log( string $method, array $args ): void {
		$this->calls[] = array(
			'method' => $method,
			'args'   => $args,
		);
	}
}
