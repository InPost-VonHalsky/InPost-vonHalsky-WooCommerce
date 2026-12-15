<?php
/**
 * Action Scheduler wrapper.
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Scheduler;

use Inpost\VonHalsky\Config\Settings;
use Inpost\VonHalsky\Log\Logger;
use Inpost\VonHalsky\Support\Hash;

defined( 'ABSPATH' ) || exit;

/**
 * The only place that talks to Action Scheduler.
 *
 * Two design decisions worth stating, because both prevent well-known incidents:
 *
 *  1. Every enqueue is deduplicated with as_has_scheduled_action(). Fan-out code paths (a product
 *     save hook, a bulk action, a poller re-queue) can all target the same offer in one request; without
 *     the check you accumulate thousands of identical pending actions until the queue table is the
 *     largest object in the database.
 *
 *  2. sync_all() RECONCILES rather than schedules. It compares the existing recurring action's
 *     schedule to the configured one and only rewrites when they differ. Blind scheduling on every
 *     activation/settings-save is how sites end up with dozens of duplicate recurring jobs. For the same
 *     reason a job whose action is running is left alone: it queues its own successor when it finishes,
 *     and that successor is what the next reconcile looks at.
 *
 * Most jobs are interval schedules: as_schedule_recurring_action() with plain seconds chosen from
 * interval_choices(). Action Scheduler computes each next run as "when the previous run finished +
 * interval" (ActionScheduler_ActionFactory::repeat()), which is fine every few minutes but would leave a
 * once-a-day job with no fixed time of day, drifting later every day. A job set to DAY_IN_SECONDS is
 * therefore a cron schedule (as_schedule_cron_action()) that starts every day at the configured hour,
 * site time (Settings::CRON_DAILY_HOUR, 02:00 by default like the Magento crontab). Action Scheduler
 * finds the next cron match after "now" itself, so a late or long run does not shift the following one.
 *
 * Action Scheduler evaluates cron expressions in UTC, so the expression holds the UTC equivalent of the
 * hour, which moves when the site's UTC offset does (DST, a timezone change). A pending daily action is
 * current while it is due at the configured hour of its own site-local day and its expression is that
 * time in UTC. That is checked against the action's due time, never against "now", so the reconcile
 * cannot cancel an occurrence that is due but not picked up yet. When a DST switch leaves the successor
 * of a run an hour off, the throttled queue check in needs_sync() notices and sync_all() re-anchors it to
 * the next local start. On the day a DST switch skips the configured hour, the job runs at the first
 * local time after the gap.
 */
final class Scheduler {

	/**
	 * Action Scheduler group. Also used to unschedule everything on deactivate.
	 */
	public const GROUP = 'inpost-vonhalsky';

	/**
	 * Option holding a fingerprint of the resolved job configuration.
	 */
	public const FINGERPRINT_OPTION = 'inpost_vh_schedule_fingerprint';

	/**
	 * Option holding the last time queue_out_of_sync() actually checked Action Scheduler.
	 */
	public const QUEUE_CHECK_OPTION = 'inpost_vh_schedule_queue_checked_at';

	/**
	 * How often the queue-truncation self-heal check is allowed to run.
	 */
	public const QUEUE_CHECK_INTERVAL = 10 * MINUTE_IN_SECONDS;

	// Recurring job keys.
	public const JOB_SYNC_CATEGORIES = 'sync_categories';
	public const JOB_SYNC_EVENTS     = 'sync_events';
	public const JOB_SYNC_ORDERS     = 'sync_orders';
	public const JOB_RESYNC_OFFERS   = 'sync_updated_offers';
	public const JOB_POLL_COMMANDS   = 'sync_pending_commands';
	public const JOB_REFRESH_STALE   = 'refresh_stale_offers';
	public const JOB_HOUSEKEEPING    = 'housekeeping';

	/**
	 * Recurring job definitions.
	 *
	 * Default intervals follow the Magento crontab (daily, and every 15 / 10 / 5 / 3 minutes) expressed in
	 * seconds, plus the stale-offer refresher that replaces Magento's unbounded retention fallback. Daily
	 * jobs start at Settings::CRON_DAILY_HOUR, site time — see the class docblock.
	 *
	 * `enabled_key`/`interval_key` are settings keys; `limit_key` is applied by the job itself as a
	 * required query argument, never as advisory config.
	 *
	 * @return array<string, array{hook:string, interval:int, args:array<string,mixed>}>
	 */
	public static function jobs(): array {
		return array(
			self::JOB_SYNC_CATEGORIES => array(
				'hook'     => 'inpost_vh_sync_categories',
				'interval' => DAY_IN_SECONDS,
				'args'     => array(),
			),
			// Two recurring actions, one per stream, so a failing stream cannot starve the other.
			self::JOB_SYNC_EVENTS     => array(
				'hook'     => 'inpost_vh_sync_events',
				'interval' => 5 * MINUTE_IN_SECONDS,
				'args'     => array( 'stream' => 'offer_event' ),
			),
			self::JOB_SYNC_ORDERS     => array(
				'hook'     => 'inpost_vh_sync_orders',
				'interval' => 10 * MINUTE_IN_SECONDS,
				'args'     => array(),
			),
			self::JOB_RESYNC_OFFERS   => array(
				'hook'     => 'inpost_vh_sync_updated_offers',
				'interval' => 5 * MINUTE_IN_SECONDS,
				'args'     => array(),
			),
			self::JOB_POLL_COMMANDS   => array(
				'hook'     => 'inpost_vh_poll_commands',
				'interval' => 3 * MINUTE_IN_SECONDS,
				'args'     => array(),
			),
			self::JOB_REFRESH_STALE   => array(
				'hook'     => 'inpost_vh_refresh_stale_offers',
				'interval' => 5 * MINUTE_IN_SECONDS,
				'args'     => array(),
			),
			self::JOB_HOUSEKEEPING    => array(
				'hook'     => 'inpost_vh_housekeeping',
				'interval' => DAY_IN_SECONDS,
				'args'     => array(),
			),
		);
	}

	/**
	 * The second recurring event stream, registered alongside JOB_SYNC_EVENTS.
	 *
	 * @return array{hook:string, interval:int, args:array<string,mixed>}
	 */
	public static function order_event_job(): array {
		return array(
			'hook'     => 'inpost_vh_sync_events',
			'interval' => 5 * MINUTE_IN_SECONDS,
			'args'     => array( 'stream' => 'order_event' ),
		);
	}

	/**
	 * Interval choices offered in the UI, in seconds.
	 *
	 * @return array<int, string> seconds => label. Labels are built at call time, never at file scope.
	 */
	public static function interval_choices(): array {
		return array(
			180             => __( 'co 3 minuty', 'inpost-vonhalsky' ),
			300             => __( 'co 5 minut', 'inpost-vonhalsky' ),
			600             => __( 'co 10 minut', 'inpost-vonhalsky' ),
			900             => __( 'co 15 minut', 'inpost-vonhalsky' ),
			1800            => __( 'co 30 minut', 'inpost-vonhalsky' ),
			HOUR_IN_SECONDS => __( 'co godzinę', 'inpost-vonhalsky' ),
			21600           => __( 'co 6 godzin', 'inpost-vonhalsky' ),
			43200           => __( 'co 12 godzin', 'inpost-vonhalsky' ),
			DAY_IN_SECONDS  => __( 'raz na dobę', 'inpost-vonhalsky' ),
		);
	}

	/**
	 * Constructor.
	 *
	 * @param Settings $settings Settings.
	 * @param Logger   $logger   Logger.
	 */
	public function __construct(
		private Settings $settings,
		private Logger $logger
	) {}

	/**
	 * Whether Action Scheduler is usable.
	 */
	public function available(): bool {
		return function_exists( 'as_schedule_recurring_action' )
			&& function_exists( 'as_schedule_cron_action' )
			&& function_exists( 'as_has_scheduled_action' )
			&& function_exists( 'as_unschedule_all_actions' );
	}

	/**
	 * Settings key for a job's enabled flag.
	 *
	 * @param string $job Job key.
	 */
	public static function enabled_key( string $job ): string {
		return 'cron_' . $job . '_enabled';
	}

	/**
	 * Settings key for a job's interval.
	 *
	 * @param string $job Job key.
	 */
	public static function interval_key( string $job ): string {
		return 'cron_' . $job . '_interval';
	}

	/**
	 * Whether a job is enabled. Defaults to on.
	 *
	 * @param string $job Job key.
	 */
	public function is_enabled( string $job ): bool {
		$value = $this->settings->get( self::enabled_key( $job ), true );

		if ( is_bool( $value ) ) {
			return $value;
		}

		return in_array( strtolower( (string) $value ), array( '1', 'yes', 'true', 'on' ), true );
	}

	/**
	 * A job's configured interval, falling back to its coded default.
	 *
	 * @param string $job Job key.
	 */
	public function interval( string $job ): int {
		$jobs = self::jobs();
		if ( ! isset( $jobs[ $job ] ) ) {
			return DAY_IN_SECONDS;
		}

		$configured = $this->settings->get( self::interval_key( $job ), null );
		$choices    = array_keys( self::interval_choices() );

		if ( is_numeric( $configured ) && in_array( (int) $configured, $choices, true ) ) {
			return (int) $configured;
		}

		return (int) $jobs[ $job ]['interval'];
	}

	/**
	 * The hour (0-23, site time) at which jobs set to DAY_IN_SECONDS start.
	 */
	public function daily_hour(): int {
		return $this->settings->get_int( Settings::CRON_DAILY_HOUR );
	}

	/**
	 * The first daily start strictly after $after: $hour:00 in $timezone, today or tomorrow.
	 *
	 * Calendar arithmetic in the site timezone, never "+86400": around a DST switch a local day is 23 or 25
	 * hours long. A start that falls into a DST gap moves to the first local time after it.
	 *
	 * @param int           $hour     Hour, 0-23.
	 * @param \DateTimeZone $timezone Site timezone.
	 * @param int           $after    Unix timestamp.
	 *
	 * @return int Unix timestamp.
	 */
	public static function next_daily_start( int $hour, \DateTimeZone $timezone, int $after ): int {
		$day   = ( new \DateTimeImmutable( '@' . $after ) )->setTimezone( $timezone );
		$start = $day->setTime( $hour, 0 )->getTimestamp();

		return $start > $after ? $start : $day->modify( '+1 day' )->setTime( $hour, 0 )->getTimestamp();
	}

	/**
	 * The cron expression that fires every day at the UTC time of $start.
	 *
	 * UTC because Action Scheduler evaluates cron expressions against UTC dates. Minutes are kept, so a
	 * half-hour offset (Asia/Kolkata) still lands on the full local hour.
	 *
	 * @param int $start Unix timestamp of a daily start.
	 */
	public static function daily_cron( int $start ): string {
		return sprintf( '%d %d * * *', (int) gmdate( 'i', $start ), (int) gmdate( 'G', $start ) );
	}

	/**
	 * Reconcile every recurring action with the current configuration.
	 *
	 * Idempotent: safe (and cheap) to call on activation, on upgrade, after a settings save, and on
	 * every init behind the fingerprint check.
	 */
	public function sync_all(): void {
		if ( ! $this->available() ) {
			return;
		}

		$definitions                   = self::jobs();
		$definitions['__order_events'] = self::order_event_job();

		foreach ( $definitions as $job => $definition ) {
			// The order-event stream shares JOB_SYNC_EVENTS' enabled flag and interval.
			$settings_job = '__order_events' === $job ? self::JOB_SYNC_EVENTS : $job;

			$hook = $definition['hook'];
			$args = $definition['args'];

			if ( ! $this->is_enabled( $settings_job ) ) {
				as_unschedule_all_actions( $hook, $args, self::GROUP );
				continue;
			}

			$current = $this->pending_schedule( $hook, $args );

			if ( null !== $current && $this->is_current( $settings_job, $current ) ) {
				continue;
			}

			// Scheduling next to a running instance would leave two recurring actions behind once it queues
			// its own successor; the next pass reconciles that successor instead.
			if ( $this->is_running( $hook, $args ) ) {
				continue;
			}

			if ( null !== $current ) {
				as_unschedule_all_actions( $hook, $args, self::GROUP );
			}

			$this->schedule( $settings_job, $hook, $args, null === $current ? null : $current['recurrence'] );
		}

		update_option( self::FINGERPRINT_OPTION, $this->fingerprint(), false );
	}

	/**
	 * Whether the stored fingerprint still matches the configuration.
	 *
	 * The fingerprint alone only detects a settings change: it is derived purely from the configuration
	 * (is_enabled(), interval(), the daily hour, the site timezone), so a truncated actionscheduler_actions
	 * table (a bad cleanup, a DB restore) leaves it untouched and sync_all() would never run again, and so
	 * does a daily action that a DST switch moved off its hour. queue_out_of_sync() catches both, throttled
	 * so a healthy queue does not cost extra DB queries on every request.
	 */
	public function needs_sync(): bool {
		if ( (string) get_option( self::FINGERPRINT_OPTION, '' ) !== $this->fingerprint() ) {
			return true;
		}

		return $this->queue_out_of_sync();
	}

	/**
	 * Whether an enabled job has no pending recurring action on its configured schedule — the
	 * self-healing half of needs_sync() that the fingerprint can't see. A running job counts as in sync:
	 * its successor is queued when it finishes. Checked at most once per self::QUEUE_CHECK_INTERVAL, via
	 * an option timestamp (not a transient: this class is covered by the WordPress-free unit suite).
	 */
	private function queue_out_of_sync(): bool {
		if ( ! $this->available() ) {
			return false;
		}

		$checked_at = (int) get_option( self::QUEUE_CHECK_OPTION, 0 );

		if ( $checked_at > time() - self::QUEUE_CHECK_INTERVAL ) {
			return false;
		}

		update_option( self::QUEUE_CHECK_OPTION, time(), false );

		$definitions                   = self::jobs();
		$definitions['__order_events'] = self::order_event_job();

		foreach ( $definitions as $job => $definition ) {
			$settings_job = '__order_events' === $job ? self::JOB_SYNC_EVENTS : $job;

			if ( ! $this->is_enabled( $settings_job ) ) {
				continue;
			}

			$current = $this->pending_schedule( $definition['hook'], $definition['args'] );

			if ( null !== $current && $this->is_current( $settings_job, $current ) ) {
				continue;
			}

			if ( ! $this->is_running( $definition['hook'], $definition['args'] ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Remove every pending action in our group.
	 */
	public function unschedule_all(): void {
		if ( $this->available() ) {
			as_unschedule_all_actions( '', array(), self::GROUP );
		}

		delete_option( self::FINGERPRINT_OPTION );
		delete_option( self::QUEUE_CHECK_OPTION );
	}

	/**
	 * Enqueue a one-off action to run as soon as the queue is processed.
	 *
	 * @param string       $hook   Action hook.
	 * @param array<mixed> $args   Action args.
	 * @param bool         $unique Skip when an identical action is already pending.
	 *
	 * @return int Action id, or 0 when skipped or unavailable.
	 */
	public function enqueue_async( string $hook, array $args = array(), bool $unique = true ): int {
		if ( ! $this->available() || ! function_exists( 'as_enqueue_async_action' ) ) {
			return 0;
		}

		if ( $unique && as_has_scheduled_action( $hook, $args, self::GROUP ) ) {
			return 0;
		}

		return (int) as_enqueue_async_action( $hook, $args, self::GROUP );
	}

	/**
	 * Schedule a one-off action at a specific time.
	 *
	 * @param int          $timestamp Unix timestamp.
	 * @param string       $hook      Action hook.
	 * @param array<mixed> $args      Action args.
	 * @param bool         $unique    Skip when an identical action is already pending.
	 *
	 * @return int Action id, or 0 when skipped or unavailable.
	 */
	public function schedule_single( int $timestamp, string $hook, array $args = array(), bool $unique = true ): int {
		if ( ! $this->available() || ! function_exists( 'as_schedule_single_action' ) ) {
			return 0;
		}

		if ( $unique && as_has_scheduled_action( $hook, $args, self::GROUP ) ) {
			return 0;
		}

		return (int) as_schedule_single_action( max( time(), $timestamp ), $hook, $args, self::GROUP );
	}

	/**
	 * Whether an identical action is pending.
	 *
	 * @param string       $hook Action hook.
	 * @param array<mixed> $args Action args.
	 */
	public function is_pending( string $hook, array $args = array() ): bool {
		return $this->available() && as_has_scheduled_action( $hook, $args, self::GROUP );
	}

	/**
	 * Remove pending copies of an action.
	 *
	 * @param string       $hook Action hook.
	 * @param array<mixed> $args Action args.
	 */
	public function unschedule( string $hook, array $args = array() ): void {
		if ( $this->available() ) {
			as_unschedule_all_actions( $hook, $args, self::GROUP );
		}
	}

	/**
	 * Per-status action counts for our group, for the status screen.
	 *
	 * @return array<string, int>
	 */
	public function counts(): array {
		if ( ! class_exists( '\ActionScheduler_Store' ) ) {
			return array();
		}

		$store = \ActionScheduler_Store::instance();
		$out   = array();

		foreach ( array( 'pending', 'in-progress', 'complete', 'failed', 'canceled' ) as $status ) {
			try {
				$out[ $status ] = (int) $store->query_actions(
					array(
						'group'  => self::GROUP,
						'status' => $status,
					),
					'count'
				);
			} catch ( \Throwable $e ) {
				$out[ $status ] = 0;
			}
		}

		return $out;
	}

	/**
	 * How many of our pending actions were due more than $seconds ago.
	 *
	 * A queue that something runs has none: WP-Cron or a system cron picks a due action up within a minute.
	 * Past-due actions piling up is what "nothing runs the queue" looks like from inside.
	 *
	 * @param int $seconds Grace period.
	 */
	public function overdue( int $seconds ): int {
		if ( ! class_exists( '\ActionScheduler_Store' ) ) {
			return 0;
		}

		try {
			return (int) \ActionScheduler_Store::instance()->query_actions(
				array(
					'group'        => self::GROUP,
					'status'       => \ActionScheduler_Store::STATUS_PENDING,
					'date'         => new \DateTime( '@' . ( time() - $seconds ) ),
					'date_compare' => '<',
				),
				'count'
			);
		} catch ( \Throwable $e ) {
			return 0;
		}
	}

	/**
	 * When a recurring action is next due.
	 *
	 * @param string       $hook Action hook.
	 * @param array<mixed> $args Action args.
	 *
	 * @return int|null Unix timestamp, or null when nothing is scheduled.
	 */
	public function next_run( string $hook, array $args = array() ): ?int {
		if ( ! function_exists( 'as_next_scheduled_action' ) ) {
			return null;
		}

		$next = as_next_scheduled_action( $hook, $args, self::GROUP );

		return is_int( $next ) ? $next : null;
	}

	/**
	 * Create a job's recurring action: a daily cron schedule or an interval schedule.
	 *
	 * @param string          $job      Settings job key.
	 * @param string          $hook     Action hook.
	 * @param array<mixed>    $args     Action args.
	 * @param int|string|null $previous Recurrence of the action being replaced, for the log.
	 */
	private function schedule( string $job, string $hook, array $args, int|string|null $previous ): void {
		$interval = $this->interval( $job );

		if ( DAY_IN_SECONDS === $interval ) {
			$first      = self::next_daily_start( $this->daily_hour(), wp_timezone(), time() );
			$recurrence = self::daily_cron( $first );

			as_schedule_cron_action( $first, $recurrence, $hook, $args, self::GROUP, false, 10 );
		} else {
			$first      = time() + MINUTE_IN_SECONDS;
			$recurrence = $interval;

			as_schedule_recurring_action( $first, $interval, $hook, $args, self::GROUP, false, 10 );
		}

		$this->logger->info(
			'Scheduled recurring action.',
			array(
				'hook'      => $hook,
				'args'      => $args,
				'schedule'  => $recurrence,
				'first_run' => gmdate( 'c', $first ),
				'previous'  => $previous,
			)
		);
	}

	/**
	 * Whether a pending action's schedule is the job's configured one.
	 *
	 * An interval job matches on the interval. A daily job matches when the action is due at the configured
	 * hour of its own site-local day and its cron expression is that time in UTC — judged by the due time,
	 * not by "now", so an occurrence that is due but not picked up yet is never replaced.
	 *
	 * @param string                                 $job     Settings job key.
	 * @param array{recurrence:int|string, due:?int} $pending From pending_schedule().
	 */
	private function is_current( string $job, array $pending ): bool {
		$interval = $this->interval( $job );

		if ( DAY_IN_SECONDS !== $interval ) {
			return $pending['recurrence'] === $interval;
		}

		$due = $pending['due'];
		if ( null === $due ) {
			return false;
		}

		$on_hour = ( new \DateTimeImmutable( '@' . $due ) )->setTimezone( wp_timezone() )->setTime( $this->daily_hour(), 0 );

		return $on_hour->getTimestamp() === $due && self::daily_cron( $due ) === $pending['recurrence'];
	}

	/**
	 * Schedule of the earliest pending action for a hook.
	 *
	 * @param string       $hook Action hook.
	 * @param array<mixed> $args Action args.
	 *
	 * @return array{recurrence:int|string, due:?int}|null `recurrence` is seconds for an interval schedule
	 *         and the cron expression for a cron schedule; `due` the Unix timestamp the action is due at.
	 *         Null when nothing is pending or the schedule is not recurring.
	 */
	private function pending_schedule( string $hook, array $args ): ?array {
		if ( ! function_exists( 'as_get_scheduled_actions' ) || ! class_exists( '\ActionScheduler_Store' ) ) {
			return null;
		}

		$actions = as_get_scheduled_actions(
			array(
				'hook'     => $hook,
				'args'     => $args,
				'group'    => self::GROUP,
				'status'   => \ActionScheduler_Store::STATUS_PENDING,
				'per_page' => 1,
				'orderby'  => 'date',
				'order'    => 'ASC',
			)
		);

		if ( ! is_array( $actions ) || array() === $actions ) {
			return null;
		}

		$action = reset( $actions );
		if ( ! is_object( $action ) || ! method_exists( $action, 'get_schedule' ) ) {
			return null;
		}

		$schedule = $action->get_schedule();
		if ( ! is_object( $schedule ) || ! method_exists( $schedule, 'get_recurrence' ) ) {
			return null;
		}

		$recurrence = $schedule->get_recurrence();
		if ( is_numeric( $recurrence ) ) {
			$recurrence = (int) $recurrence;
		} elseif ( ! is_string( $recurrence ) || '' === $recurrence ) {
			return null;
		}

		$date = method_exists( $schedule, 'get_date' ) ? $schedule->get_date() : null;

		return array(
			'recurrence' => $recurrence,
			'due'        => $date instanceof \DateTimeInterface ? $date->getTimestamp() : null,
		);
	}

	/**
	 * Whether an instance of a hook is running right now.
	 *
	 * @param string       $hook Action hook.
	 * @param array<mixed> $args Action args.
	 */
	private function is_running( string $hook, array $args ): bool {
		if ( ! function_exists( 'as_get_scheduled_actions' ) || ! class_exists( '\ActionScheduler_Store' ) ) {
			return false;
		}

		$running = as_get_scheduled_actions(
			array(
				'hook'     => $hook,
				'args'     => $args,
				'group'    => self::GROUP,
				'status'   => \ActionScheduler_Store::STATUS_RUNNING,
				'per_page' => 1,
			),
			'ids'
		);

		return is_array( $running ) && array() !== $running;
	}

	/**
	 * Fingerprint of the resolved job configuration.
	 */
	private function fingerprint(): string {
		$state = array();

		foreach ( array_keys( self::jobs() ) as $job ) {
			$state[ $job ] = array( $this->is_enabled( $job ), $this->interval( $job ) );
		}

		// Where a day starts, for the jobs that run daily.
		$state['__daily_start'] = array( $this->daily_hour(), wp_timezone()->getName() );

		return Hash::key( (string) wp_json_encode( $state ) . '|' . INPOST_VH_VERSION, 32 );
	}
}
