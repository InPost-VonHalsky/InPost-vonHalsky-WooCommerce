<?php
/**
 * Test double for the Action Scheduler functions Scheduler.php calls.
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Tests\Support;

/**
 * An in-memory recurring/single action store backing the as_*() function stubs in tests/bootstrap.php.
 *
 * A singleton because the as_*() functions are plain global functions with no way to receive an instance;
 * tests call ActionSchedulerFake::reset() in setUp() to start each test with an empty queue.
 */
final class ActionSchedulerFake {

	private const PENDING = 'pending';
	private const RUNNING = 'in-progress';

	private static ?self $instance = null;

	/** @var array<string, array{hook:string, args:array<mixed>, group:string, recurrence:int|string|null, due:int|null, status:string}> */
	private array $actions = array();

	/** @var array<int, array{method:string, hook:string, args:array<mixed>, group:string, recurrence:int|string|null, timestamp:int|null}> */
	private array $calls = array();

	public static function instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Start the next test with an empty queue and call log.
	 */
	public static function reset(): void {
		self::$instance = new self();
	}

	/**
	 * Seed an already-scheduled recurring action, as if a previous request had scheduled it.
	 *
	 * @param array<mixed> $args
	 */
	public function seed_recurring( string $hook, array $args, int $interval, string $group = '' ): void {
		$this->store( $hook, $args, $group, $interval, null, self::PENDING );
	}

	/**
	 * Seed an already-scheduled cron action due at $due.
	 *
	 * @param array<mixed> $args
	 */
	public function seed_cron( string $hook, array $args, string $cron, int $due, string $group = '' ): void {
		$this->store( $hook, $args, $group, $cron, $due, self::PENDING );
	}

	/**
	 * Seed an instance that is running right now. Real Action Scheduler leaves it alone on unschedule and
	 * reports it from as_has_scheduled_action(), so does this.
	 *
	 * @param array<mixed> $args
	 */
	public function seed_running( string $hook, array $args, int|string $recurrence, string $group = '' ): void {
		$this->store( $hook, $args, $group, $recurrence, null, self::RUNNING );
	}

	/**
	 * @param array<mixed> $args
	 */
	public function has_scheduled( string $hook, array $args, string $group ): bool {
		return isset( $this->actions[ $this->key( $hook, $args, $group, self::PENDING ) ] )
			|| isset( $this->actions[ $this->key( $hook, $args, $group, self::RUNNING ) ] );
	}

	/**
	 * @param array<mixed> $args
	 */
	public function schedule_recurring( string $hook, array $args, int $interval, string $group, int $timestamp = 0 ): int {
		$this->record( 'schedule_recurring', $hook, $args, $group, $interval, $timestamp );
		$this->store( $hook, $args, $group, $interval, $timestamp, self::PENDING );

		return 1;
	}

	/**
	 * @param array<mixed> $args
	 */
	public function schedule_cron( string $hook, array $args, string $cron, string $group, int $timestamp ): int {
		$this->record( 'schedule_cron', $hook, $args, $group, $cron, $timestamp );
		$this->store( $hook, $args, $group, $cron, $timestamp, self::PENDING );

		return 1;
	}

	/**
	 * @param array<mixed> $args
	 */
	public function schedule_single( string $hook, array $args, string $group ): int {
		$this->record( 'schedule_single', $hook, $args, $group );
		$this->store( $hook, $args, $group, null, null, self::PENDING );

		return 1;
	}

	/**
	 * @param array<mixed> $args
	 */
	public function enqueue_async( string $hook, array $args, string $group ): int {
		$this->record( 'enqueue_async', $hook, $args, $group );

		// Registers as pending, same as a real async action, so a following as_has_scheduled_action()
		// dedup check sees it — this is the behaviour Scheduler::enqueue_async()'s $unique flag relies on.
		$this->store( $hook, $args, $group, null, null, self::PENDING );

		return 1;
	}

	/**
	 * Cancels pending actions only, like the real one: a running instance finishes regardless.
	 *
	 * @param array<mixed> $args
	 */
	public function unschedule_all( string $hook, array $args, string $group ): void {
		$this->record( 'unschedule_all', $hook, $args, $group );

		if ( '' === $hook ) {
			foreach ( $this->actions as $stored_key => $action ) {
				if ( $action['group'] === $group && self::PENDING === $action['status'] ) {
					unset( $this->actions[ $stored_key ] );
				}
			}

			return;
		}

		unset( $this->actions[ $this->key( $hook, $args, $group, self::PENDING ) ] );
	}

	/**
	 * @param array<mixed> $args
	 *
	 * @return int|false
	 */
	public function next_scheduled( string $hook, array $args, string $group ) {
		return $this->has_scheduled( $hook, $args, $group ) ? PHP_INT_MAX : false;
	}

	/**
	 * Mirrors as_get_scheduled_actions(): matches on hook/group/args/status when given, ignores paging.
	 *
	 * @param array<string, mixed> $query_args
	 *
	 * @return array<int, object>
	 */
	public function query( array $query_args ): array {
		$hook   = (string) ( $query_args['hook'] ?? '' );
		$group  = (string) ( $query_args['group'] ?? '' );
		$args   = (array) ( $query_args['args'] ?? array() );
		$status = (string) ( $query_args['status'] ?? '' );

		$matches = array();

		foreach ( $this->actions as $action ) {
			if ( '' !== $hook && $action['hook'] !== $hook ) {
				continue;
			}

			if ( '' !== $group && $action['group'] !== $group ) {
				continue;
			}

			if ( array() !== $args && $action['args'] !== $args ) {
				continue;
			}

			if ( '' !== $status && $action['status'] !== $status ) {
				continue;
			}

			$matches[] = $this->action_object( $action['recurrence'], $action['due'] );
		}

		return $matches;
	}

	/**
	 * @return array<int, array{method:string, hook:string, args:array<mixed>, group:string, recurrence:int|string|null, timestamp:int|null}>
	 */
	public function calls_to( string $method ): array {
		return array_values( array_filter( $this->calls, static fn( array $c ): bool => $method === $c['method'] ) );
	}

	/**
	 * Clear the call log but keep the queue, to assert on what a second pass does.
	 */
	public function forget_calls(): void {
		$this->calls = array();
	}

	private function action_object( int|string|null $recurrence, ?int $due ): object {
		return new class( $recurrence, $due ) {
			public function __construct( private int|string|null $recurrence, private ?int $due ) {}

			public function get_schedule(): object {
				return new class( $this->recurrence, $this->due ) {
					public function __construct( private int|string|null $recurrence, private ?int $due ) {}

					public function get_recurrence(): int|string|null {
						return $this->recurrence;
					}

					public function get_date(): ?\DateTime {
						return null === $this->due ? null : new \DateTime( '@' . $this->due );
					}
				};
			}
		};
	}

	/**
	 * @param array<mixed> $args
	 */
	private function store( string $hook, array $args, string $group, int|string|null $recurrence, ?int $due, string $status ): void {
		$this->actions[ $this->key( $hook, $args, $group, $status ) ] = array(
			'hook'       => $hook,
			'args'       => $args,
			'group'      => $group,
			'recurrence' => $recurrence,
			'due'        => $due,
			'status'     => $status,
		);
	}

	/**
	 * @param array<mixed> $args
	 */
	private function record( string $method, string $hook, array $args, string $group, int|string|null $recurrence = null, ?int $timestamp = null ): void {
		$this->calls[] = array(
			'method'     => $method,
			'hook'       => $hook,
			'args'       => $args,
			'group'      => $group,
			'recurrence' => $recurrence,
			'timestamp'  => $timestamp,
		);
	}

	/**
	 * @param array<mixed> $args
	 */
	private function key( string $hook, array $args, string $group, string $status ): string {
		return $hook . '|' . $group . '|' . wp_json_encode( $args ) . '|' . $status;
	}
}
