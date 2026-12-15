<?php
/**
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Tests\Integration\Scheduler;

use Inpost\VonHalsky\Config\Settings;
use Inpost\VonHalsky\Log\Logger;
use Inpost\VonHalsky\Scheduler\Scheduler;

/**
 * Daily jobs against the real Action Scheduler: the unit fake cannot prove that a stored cron action reads
 * back (expression, due date) the way Scheduler::sync_all() recognizes as current — if it did not, every
 * reconcile would replace it and the queue check would never settle.
 */
final class SchedulerDailyStartTest extends \WP_UnitTestCase {

	public function test_a_daily_job_is_one_cron_action_at_the_configured_site_hour_that_reconciles_as_current(): void {
		update_option( 'timezone_string', 'Europe/Warsaw' );
		update_option( Settings::OPTION, array( Settings::CRON_DAILY_HOUR => 4 ) );

		$settings  = new Settings();
		$scheduler = new Scheduler( $settings, new Logger( $settings ) );
		$hook      = Scheduler::jobs()[ Scheduler::JOB_SYNC_CATEGORIES ]['hook'];

		$scheduler->sync_all();

		$pending = as_get_scheduled_actions(
			array(
				'hook'     => $hook,
				'group'    => Scheduler::GROUP,
				'status'   => \ActionScheduler_Store::STATUS_PENDING,
				'per_page' => -1,
			)
		);
		self::assertCount( 1, $pending );

		$action_id = (int) array_key_first( $pending );
		$schedule  = reset( $pending )->get_schedule();
		$due       = $schedule->get_date()->getTimestamp();
		$local     = ( new \DateTimeImmutable( '@' . $due ) )->setTimezone( new \DateTimeZone( 'Europe/Warsaw' ) );

		self::assertInstanceOf( \ActionScheduler_CronSchedule::class, $schedule );
		self::assertSame( '04:00', $local->format( 'H:i' ) );
		self::assertGreaterThan( time(), $due );
		self::assertSame( Scheduler::daily_cron( $due ), $schedule->get_recurrence() );

		// Read back from the store, the action must count as current: no rewrite, nothing for the queue check.
		$scheduler->sync_all();
		delete_option( Scheduler::QUEUE_CHECK_OPTION );

		self::assertSame(
			array( $action_id ),
			array_map( 'intval', as_get_scheduled_actions( array( 'hook' => $hook, 'group' => Scheduler::GROUP, 'status' => \ActionScheduler_Store::STATUS_PENDING, 'per_page' => -1 ), 'ids' ) )
		);
		self::assertFalse( $scheduler->needs_sync() );
	}
}
