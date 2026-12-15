<?php
/**
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Tests\Integration\Support;

use Inpost\VonHalsky\Config\Settings;
use Inpost\VonHalsky\Log\Logger;
use Inpost\VonHalsky\Scheduler\Scheduler;

/**
 * The Status screen's Cron check: with WP-Cron disabled, stage reported a warning although a host timer ran
 * the queue every minute. Past-due actions are what tell a queue nobody runs from one a system cron runs.
 */
final class SchedulerOverdueTest extends \WP_UnitTestCase {

	public function test_only_our_actions_past_the_grace_period_count_as_overdue(): void {
		$settings  = new Settings();
		$scheduler = new Scheduler( $settings, new Logger( $settings ) );

		as_schedule_single_action( time() - HOUR_IN_SECONDS, 'inpost_vh_test_overdue', array(), Scheduler::GROUP );
		as_schedule_single_action( time() - MINUTE_IN_SECONDS, 'inpost_vh_test_just_due', array(), Scheduler::GROUP );
		as_schedule_single_action( time() + HOUR_IN_SECONDS, 'inpost_vh_test_future', array(), Scheduler::GROUP );
		as_schedule_single_action( time() - HOUR_IN_SECONDS, 'other_plugin_stuck', array(), 'other-plugin' );

		self::assertSame( 1, $scheduler->overdue( 10 * MINUTE_IN_SECONDS ) );

		as_unschedule_all_actions( 'inpost_vh_test_overdue', array(), Scheduler::GROUP );

		self::assertSame( 0, $scheduler->overdue( 10 * MINUTE_IN_SECONDS ) );
	}
}
