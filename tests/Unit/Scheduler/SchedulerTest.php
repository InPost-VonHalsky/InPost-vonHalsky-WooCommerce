<?php
/**
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Tests\Unit\Scheduler;

use Inpost\VonHalsky\Config\Settings;
use Inpost\VonHalsky\Log\Logger;
use Inpost\VonHalsky\Scheduler\Scheduler;
use Inpost\VonHalsky\Tests\Support\ActionSchedulerFake;
use PHPUnit\Framework\TestCase;

/**
 * Covers Scheduler::sync_all()'s reconciliation rule (rewrite only on mismatch), the daily jobs' fixed start
 * hour, and the enqueue/dedup helpers, per the class docblock's stated incident-prevention rules.
 */
final class SchedulerTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();

		$GLOBALS['inpost_vh_test_options'] = array();
		ActionSchedulerFake::reset();
	}

	private function scheduler(): Scheduler {
		return new Scheduler( new Settings(), new Logger( new Settings() ) );
	}

	/**
	 * @param array<string, mixed> $settings
	 */
	private function configure( array $settings ): void {
		update_option( Settings::OPTION, $settings );
	}

	private static function utc( string $datetime ): int {
		return ( new \DateTimeImmutable( $datetime, new \DateTimeZone( 'UTC' ) ) )->getTimestamp();
	}

	/**
	 * @return string[]
	 */
	private static function daily_hooks(): array {
		return array(
			Scheduler::jobs()[ Scheduler::JOB_SYNC_CATEGORIES ]['hook'],
			Scheduler::jobs()[ Scheduler::JOB_HOUSEKEEPING ]['hook'],
		);
	}

	/**
	 * @param array<int, array{hook:string}> $calls
	 *
	 * @return string[]
	 */
	private static function hooks_of( array $calls ): array {
		$hooks = array_values( array_unique( array_column( $calls, 'hook' ) ) );
		sort( $hooks );

		return $hooks;
	}

	/**
	 * @return array{hook:string, recurrence:int|string|null, timestamp:int|null}
	 */
	private static function only_call_for( string $method, string $hook ): array {
		$calls = array_values(
			array_filter(
				ActionSchedulerFake::instance()->calls_to( $method ),
				static fn( array $c ): bool => $c['hook'] === $hook
			)
		);

		self::assertCount( 1, $calls, "Expected exactly one {$method} call for {$hook}." );

		return $calls[0];
	}

	public function test_sync_all_schedules_every_enabled_job_when_nothing_is_pending(): void {
		$this->scheduler()->sync_all();

		$fake = ActionSchedulerFake::instance();

		// One recurring action per job definition, plus the shared order-event stream.
		$expected_hooks  = self::hooks_of( array_values( Scheduler::jobs() ) );
		$scheduled_hooks = self::hooks_of( array_merge( $fake->calls_to( 'schedule_recurring' ), $fake->calls_to( 'schedule_cron' ) ) );

		self::assertSame( $expected_hooks, $scheduled_hooks );
	}

	public function test_sync_all_does_not_reschedule_when_schedule_already_matches(): void {
		$start = Scheduler::next_daily_start( 2, new \DateTimeZone( 'UTC' ), time() );

		foreach ( Scheduler::jobs() as $definition ) {
			if ( DAY_IN_SECONDS === $definition['interval'] ) {
				ActionSchedulerFake::instance()->seed_cron( $definition['hook'], $definition['args'], Scheduler::daily_cron( $start ), $start, Scheduler::GROUP );
			} else {
				ActionSchedulerFake::instance()->seed_recurring( $definition['hook'], $definition['args'], $definition['interval'], Scheduler::GROUP );
			}
		}
		$order_job = Scheduler::order_event_job();
		ActionSchedulerFake::instance()->seed_recurring( $order_job['hook'], $order_job['args'], $order_job['interval'], Scheduler::GROUP );

		$this->scheduler()->sync_all();

		self::assertSame( array(), ActionSchedulerFake::instance()->calls_to( 'schedule_recurring' ), 'A matching interval must not be rewritten.' );
		self::assertSame( array(), ActionSchedulerFake::instance()->calls_to( 'schedule_cron' ), 'A matching daily start must not be rewritten.' );
	}

	public function test_sync_all_reschedules_when_interval_changed(): void {
		$definition = Scheduler::jobs()[ Scheduler::JOB_SYNC_ORDERS ];
		ActionSchedulerFake::instance()->seed_recurring( $definition['hook'], $definition['args'], 999999, Scheduler::GROUP );

		$this->scheduler()->sync_all();

		$unscheduled = ActionSchedulerFake::instance()->calls_to( 'unschedule_all' );
		self::assertNotEmpty(
			array_filter( $unscheduled, static fn( array $c ): bool => $c['hook'] === $definition['hook'] ),
			'A stale interval must be unscheduled before being rewritten.'
		);

		$rescheduled = ActionSchedulerFake::instance()->calls_to( 'schedule_recurring' );
		self::assertNotEmpty(
			array_filter( $rescheduled, static fn( array $c ): bool => $c['hook'] === $definition['hook'] ),
			'A stale interval must be rescheduled at the configured interval.'
		);
	}

	public function test_daily_jobs_start_at_the_configured_hour_in_site_time(): void {
		update_option( 'timezone_string', 'Europe/Warsaw' );
		$this->configure( array( Settings::CRON_DAILY_HOUR => 5 ) );
		$before = time();

		$this->scheduler()->sync_all();

		foreach ( self::daily_hooks() as $hook ) {
			$call  = self::only_call_for( 'schedule_cron', $hook );
			$first = (int) $call['timestamp'];
			$local = ( new \DateTimeImmutable( '@' . $first ) )->setTimezone( new \DateTimeZone( 'Europe/Warsaw' ) );

			self::assertSame( '05:00', $local->format( 'H:i' ), 'The first run must be at the configured hour, site time.' );
			self::assertGreaterThan( $before, $first );
			self::assertLessThanOrEqual( $before + DAY_IN_SECONDS + HOUR_IN_SECONDS, $first, 'The first run must be the next 05:00, not a later one.' );
			self::assertSame( Scheduler::daily_cron( $first ), $call['recurrence'], 'The cron expression must repeat that time, in UTC.' );
			self::assertMatchesRegularExpression( '/^0 [34] \* \* \*$/', (string) $call['recurrence'], '05:00 in Warsaw is 03:00 or 04:00 UTC.' );
		}
	}

	public function test_non_daily_jobs_keep_interval_schedules(): void {
		$this->scheduler()->sync_all();

		$hook = Scheduler::jobs()[ Scheduler::JOB_SYNC_ORDERS ]['hook'];
		$call = self::only_call_for( 'schedule_recurring', $hook );

		self::assertSame( 10 * MINUTE_IN_SECONDS, $call['recurrence'] );
		self::assertEqualsWithDelta( time() + MINUTE_IN_SECONDS, (int) $call['timestamp'], 5 );
		self::assertSame(
			self::hooks_of( array_map( static fn( string $h ): array => array( 'hook' => $h ), self::daily_hooks() ) ),
			self::hooks_of( ActionSchedulerFake::instance()->calls_to( 'schedule_cron' ) ),
			'Only daily jobs get a cron schedule.'
		);
	}

	public function test_changing_the_daily_hour_reschedules_only_daily_jobs(): void {
		$this->scheduler()->sync_all();
		ActionSchedulerFake::instance()->forget_calls();

		$this->configure( array( Settings::CRON_DAILY_HOUR => 7 ) );
		$scheduler = $this->scheduler();

		self::assertTrue( $scheduler->needs_sync(), 'A new daily hour must invalidate the fingerprint.' );

		$scheduler->sync_all();

		$daily = self::hooks_of( array_map( static fn( string $h ): array => array( 'hook' => $h ), self::daily_hooks() ) );

		self::assertSame( $daily, self::hooks_of( ActionSchedulerFake::instance()->calls_to( 'unschedule_all' ) ) );
		self::assertSame( $daily, self::hooks_of( ActionSchedulerFake::instance()->calls_to( 'schedule_cron' ) ) );
		self::assertSame( array(), ActionSchedulerFake::instance()->calls_to( 'schedule_recurring' ) );

		foreach ( ActionSchedulerFake::instance()->calls_to( 'schedule_cron' ) as $call ) {
			self::assertSame( '07:00', gmdate( 'H:i', (int) $call['timestamp'] ) );
		}
	}

	public function test_switching_a_daily_job_to_an_interval_replaces_its_cron_schedule(): void {
		$this->scheduler()->sync_all();
		ActionSchedulerFake::instance()->forget_calls();

		$this->configure( array( Scheduler::interval_key( Scheduler::JOB_SYNC_CATEGORIES ) => HOUR_IN_SECONDS ) );
		$this->scheduler()->sync_all();

		$hook = Scheduler::jobs()[ Scheduler::JOB_SYNC_CATEGORIES ]['hook'];

		self::only_call_for( 'unschedule_all', $hook );
		self::assertSame( HOUR_IN_SECONDS, self::only_call_for( 'schedule_recurring', $hook )['recurrence'] );
		self::assertSame( array(), ActionSchedulerFake::instance()->calls_to( 'schedule_cron' ) );
	}

	public function test_a_daily_interval_action_from_before_the_fixed_hour_is_replaced_by_a_cron_schedule(): void {
		$definition = Scheduler::jobs()[ Scheduler::JOB_HOUSEKEEPING ];
		ActionSchedulerFake::instance()->seed_recurring( $definition['hook'], $definition['args'], DAY_IN_SECONDS, Scheduler::GROUP );

		$this->scheduler()->sync_all();

		self::only_call_for( 'unschedule_all', $definition['hook'] );
		self::only_call_for( 'schedule_cron', $definition['hook'] );
	}

	public function test_a_daily_action_that_is_due_but_not_yet_run_is_kept(): void {
		$definition = Scheduler::jobs()[ Scheduler::JOB_SYNC_CATEGORIES ];
		$overdue    = Scheduler::next_daily_start( 2, new \DateTimeZone( 'UTC' ), time() ) - DAY_IN_SECONDS;
		ActionSchedulerFake::instance()->seed_cron( $definition['hook'], $definition['args'], Scheduler::daily_cron( $overdue ), $overdue, Scheduler::GROUP );

		$this->scheduler()->sync_all();

		self::assertSame(
			array(),
			array_filter( ActionSchedulerFake::instance()->calls_to( 'schedule_cron' ), static fn( array $c ): bool => $c['hook'] === $definition['hook'] ),
			'Replacing a due occurrence with the next one would skip a day.'
		);
	}

	public function test_queue_check_reanchors_a_daily_action_a_dst_switch_moved_off_its_hour(): void {
		update_option( 'timezone_string', 'Europe/Warsaw' );
		$scheduler = $this->scheduler();
		$scheduler->sync_all();

		// What Action Scheduler queues after the last run before a DST switch: the same UTC time, which is
		// now an hour off the configured local hour.
		$definition = Scheduler::jobs()[ Scheduler::JOB_SYNC_CATEGORIES ];
		$start      = Scheduler::next_daily_start( 2, new \DateTimeZone( 'Europe/Warsaw' ), time() );
		$shifted    = $start + HOUR_IN_SECONDS;
		ActionSchedulerFake::instance()->unschedule_all( $definition['hook'], $definition['args'], Scheduler::GROUP );
		ActionSchedulerFake::instance()->seed_cron( $definition['hook'], $definition['args'], Scheduler::daily_cron( $shifted ), $shifted, Scheduler::GROUP );
		ActionSchedulerFake::instance()->forget_calls();

		self::assertTrue( $scheduler->needs_sync(), 'The queue check must notice a daily action off its hour.' );

		$scheduler->sync_all();

		$call = self::only_call_for( 'schedule_cron', $definition['hook'] );
		self::assertSame( $start, $call['timestamp'] );
		self::assertSame( Scheduler::daily_cron( $start ), $call['recurrence'] );
	}

	public function test_a_running_job_is_not_scheduled_a_second_time(): void {
		$scheduler = $this->scheduler();
		$scheduler->sync_all();

		// The pending instance was picked up by the queue runner; its successor is queued when it finishes.
		$definition = Scheduler::jobs()[ Scheduler::JOB_SYNC_ORDERS ];
		ActionSchedulerFake::instance()->unschedule_all( $definition['hook'], $definition['args'], Scheduler::GROUP );
		ActionSchedulerFake::instance()->seed_running( $definition['hook'], $definition['args'], $definition['interval'], Scheduler::GROUP );
		ActionSchedulerFake::instance()->forget_calls();

		self::assertFalse( $scheduler->needs_sync(), 'A running job is not missing from the queue.' );

		$scheduler->sync_all();

		self::assertSame( array(), ActionSchedulerFake::instance()->calls_to( 'schedule_recurring' ) );
	}

	public function test_next_daily_start_follows_the_site_calendar_across_dst(): void {
		$warsaw = new \DateTimeZone( 'Europe/Warsaw' );

		self::assertSame( self::utc( '2026-01-15 01:00' ), Scheduler::next_daily_start( 2, $warsaw, self::utc( '2026-01-15 00:59:59' ) ) );
		self::assertSame( self::utc( '2026-01-16 01:00' ), Scheduler::next_daily_start( 2, $warsaw, self::utc( '2026-01-15 01:00' ) ), 'Strictly after: a start at "now" is the next day\'s.' );

		// 29 March: clocks jump 02:00 CET -> 03:00 CEST, so that day's 02:00 is the first time after the gap.
		self::assertSame( self::utc( '2026-03-29 01:00' ), Scheduler::next_daily_start( 2, $warsaw, self::utc( '2026-03-28 12:00' ) ) );
		self::assertSame( self::utc( '2026-03-30 00:00' ), Scheduler::next_daily_start( 2, $warsaw, self::utc( '2026-03-29 12:00' ) ) );
		self::assertSame( self::utc( '2026-10-26 01:00' ), Scheduler::next_daily_start( 2, $warsaw, self::utc( '2026-10-25 12:00' ) ) );

		// 25 October is 25 hours long: "+86400" from 00:30 CEST would still be 25 October.
		self::assertSame( self::utc( '2026-10-25 23:00' ), Scheduler::next_daily_start( 0, $warsaw, self::utc( '2026-10-24 22:30' ) ) );
	}

	public function test_daily_cron_is_the_utc_time_of_the_start(): void {
		self::assertSame( '0 0 * * *', Scheduler::daily_cron( self::utc( '2026-03-30 00:00' ) ) );

		// A half-hour offset keeps its minutes: 02:00 in Kolkata is 20:30 UTC the day before.
		$start = Scheduler::next_daily_start( 2, new \DateTimeZone( 'Asia/Kolkata' ), self::utc( '2026-01-15 12:00' ) );
		self::assertSame( self::utc( '2026-01-15 20:30' ), $start );
		self::assertSame( '30 20 * * *', Scheduler::daily_cron( $start ) );
	}

	public function test_sync_all_unschedules_a_disabled_job_instead_of_scheduling_it(): void {
		$this->configure( array( Scheduler::enabled_key( Scheduler::JOB_HOUSEKEEPING ) => false ) );

		$this->scheduler()->sync_all();

		$definition  = Scheduler::jobs()[ Scheduler::JOB_HOUSEKEEPING ];
		$fake        = ActionSchedulerFake::instance();
		$scheduled   = array_merge( $fake->calls_to( 'schedule_recurring' ), $fake->calls_to( 'schedule_cron' ) );
		$unscheduled = $fake->calls_to( 'unschedule_all' );

		self::assertEmpty( array_filter( $scheduled, static fn( array $c ) => $c['hook'] === $definition['hook'] ) );
		self::assertNotEmpty( array_filter( $unscheduled, static fn( array $c ) => $c['hook'] === $definition['hook'] ) );
	}

	public function test_sync_all_records_a_fingerprint_so_needs_sync_becomes_false(): void {
		$scheduler = $this->scheduler();

		self::assertTrue( $scheduler->needs_sync() );
		$scheduler->sync_all();
		self::assertFalse( $scheduler->needs_sync() );
	}

	public function test_enqueue_async_is_deduplicated(): void {
		$scheduler = $this->scheduler();

		$first  = $scheduler->enqueue_async( 'inpost_vh_test_hook', array( 'id' => 1 ) );
		$second = $scheduler->enqueue_async( 'inpost_vh_test_hook', array( 'id' => 1 ) );

		self::assertGreaterThan( 0, $first );
		self::assertSame( 0, $second, 'A second identical enqueue must be skipped, or the queue table fans out.' );
		self::assertCount( 1, ActionSchedulerFake::instance()->calls_to( 'enqueue_async' ) );
	}

	public function test_enqueue_async_unique_false_bypasses_dedup(): void {
		$scheduler = $this->scheduler();

		$scheduler->enqueue_async( 'inpost_vh_test_hook', array(), true );
		$scheduler->enqueue_async( 'inpost_vh_test_hook', array(), false );

		self::assertCount( 2, ActionSchedulerFake::instance()->calls_to( 'enqueue_async' ) );
	}

	public function test_needs_sync_detects_a_truncated_queue_even_when_settings_did_not_change(): void {
		$scheduler = $this->scheduler();
		$scheduler->sync_all();

		// Nothing about our own configuration changed, so the fingerprint alone would never notice this —
		// simulate someone/something wiping actionscheduler_actions (a bad cleanup, a DB restore) directly,
		// without going through Scheduler::unschedule_all() (which would also clear our fingerprint).
		ActionSchedulerFake::instance()->unschedule_all( '', array(), Scheduler::GROUP );

		self::assertTrue(
			$scheduler->needs_sync(),
			'A truncated Action Scheduler queue must be detected even though the fingerprint still matches.'
		);
	}

	public function test_needs_sync_queue_check_is_throttled(): void {
		$scheduler = $this->scheduler();
		$scheduler->sync_all();

		// First call after sync_all() spends the check and (correctly) finds nothing missing.
		self::assertFalse( $scheduler->needs_sync() );

		ActionSchedulerFake::instance()->unschedule_all( '', array(), Scheduler::GROUP );

		// Within the throttle window, the queue is not re-checked, so the truncation goes unnoticed until
		// the next window — this is the deliberate cost/coverage trade-off, not a missed detection.
		self::assertFalse( $scheduler->needs_sync() );
	}

	public function test_unschedule_all_clears_the_fingerprint(): void {
		$scheduler = $this->scheduler();
		$scheduler->sync_all();
		self::assertFalse( $scheduler->needs_sync() );

		$scheduler->unschedule_all();

		self::assertTrue( $scheduler->needs_sync() );
	}

	public function test_interval_falls_back_to_the_coded_default_for_an_unconfigured_job(): void {
		$scheduler = $this->scheduler();

		self::assertSame(
			Scheduler::jobs()[ Scheduler::JOB_POLL_COMMANDS ]['interval'],
			$scheduler->interval( Scheduler::JOB_POLL_COMMANDS )
		);
	}

	public function test_interval_ignores_a_configured_value_outside_the_offered_choices(): void {
		$this->configure( array( Scheduler::interval_key( Scheduler::JOB_POLL_COMMANDS ) => 42 ) );

		$scheduler = $this->scheduler();

		self::assertSame(
			Scheduler::jobs()[ Scheduler::JOB_POLL_COMMANDS ]['interval'],
			$scheduler->interval( Scheduler::JOB_POLL_COMMANDS ),
			'An interval outside interval_choices() must not reach Action Scheduler untouched.'
		);
	}

	public function test_init_reconcile_path_reanchors_a_legacy_daily_interval_action(): void {
		$definition = Scheduler::jobs()[ Scheduler::JOB_SYNC_CATEGORIES ];
		ActionSchedulerFake::instance()->seed_recurring( $definition['hook'], $definition['args'], DAY_IN_SECONDS, Scheduler::GROUP );
		$scheduler = $this->scheduler();

		self::assertTrue( $scheduler->needs_sync(), 'A legacy queue must invalidate the stored scheduler fingerprint on init.' );
		$scheduler->sync_all();

		self::only_call_for( 'unschedule_all', $definition['hook'] );
		self::only_call_for( 'schedule_cron', $definition['hook'] );
	}

	public function test_sync_all_leaves_one_off_actions_alone(): void {
		$hook = 'inpost_vh_sync_category_attributes';
		$args = array( 17 );
		as_schedule_single_action( time() + HOUR_IN_SECONDS, $hook, $args, Scheduler::GROUP );

		$this->scheduler()->sync_all();

		self::assertTrue( as_has_scheduled_action( $hook, $args, Scheduler::GROUP ) );
		$calls = array_merge(
			ActionSchedulerFake::instance()->calls_to( 'unschedule_all' ),
			ActionSchedulerFake::instance()->calls_to( 'schedule_recurring' ),
			ActionSchedulerFake::instance()->calls_to( 'schedule_cron' )
		);
		self::assertSame( array(), array_filter( $calls, static fn( array $call ): bool => $call['hook'] === $hook ) );
	}
}
