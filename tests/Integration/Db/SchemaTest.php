<?php
/**
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Tests\Integration\Db;

use Inpost\VonHalsky\Db\Schema;
use Inpost\VonHalsky\Db\SchemaInspector;
use Inpost\VonHalsky\Db\Upgrader;
use Inpost\VonHalsky\Log\Logger;
use Inpost\VonHalsky\Config\Settings;

/**
 * Schema::install() is dbDelta-driven and must be idempotent: it runs on activation, on every upgrade, and
 * (per the class docblock) is exercised here by running it three times and asserting no pending diff
 * remains. This is the one test the unit suite explicitly could not reach — dbDelta needs a real MySQL
 * connection to compare against.
 */
final class SchemaTest extends \WP_UnitTestCase {

	public function test_install_creates_every_declared_table(): void {
		Schema::install();

		self::assertSame( array(), Schema::missing_tables() );
	}

	public function test_install_is_idempotent_across_repeated_runs(): void {
		Schema::install();
		Schema::install();
		$third = Schema::install();

		self::assertSame( array(), Schema::missing_tables() );
		self::assertSame(
			array(),
			Schema::pending_diff(),
			'A third run of install() must report nothing left to change.'
		);
		self::assertIsArray( $third );
	}

	public function test_engine_is_reported_as_innodb(): void {
		SchemaInspector::refresh_engine();

		self::assertTrue( SchemaInspector::is_innodb(), 'The docker-compose MariaDB image defaults to InnoDB; Transaction depends on this being detected correctly.' );
	}

	public function test_upgrader_run_is_a_no_op_once_the_schema_is_current(): void {
		Schema::install();
		update_option( Schema::VERSION_OPTION, INPOST_VH_DB_VERSION, false );

		$upgrader = new Upgrader( new Logger( new Settings() ) );

		// Must not throw and must leave every table intact.
		$upgrader->run( INPOST_VH_DB_VERSION );

		self::assertSame( array(), Schema::missing_tables() );
	}

	public function test_upgrader_reinstalls_when_a_table_is_missing(): void {
		global $wpdb;

		Schema::install();

		$table = Schema::table( Schema::SYNC_RUN );

		// WP_UnitTestCase rewrites CREATE/DROP TABLE to their TEMPORARY equivalents for the rest of the
		// test run (its own mechanism for making schema changes roll back per test). A temporary table
		// shadows a real one of the same name for SHOW TABLES purposes, but a MySQL TEMPORARY table is
		// invisible to SHOW TABLES/information_schema entirely — which would make both the DROP below and
		// the upgrader's own re-CREATE silently no-ops as far as missing_tables() can observe. Bypassing
		// both filters for this whole sequence is what makes the scenario ("a table went missing, the
		// upgrader restores it") actually happen against the real, persistent table.
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- test-only cleanup of a table this test just dropped.
		$wpdb->query( "DROP TABLE IF EXISTS `{$table}`" );

		self::assertContains( Schema::SYNC_RUN, Schema::missing_tables() );

		( new Upgrader( new Logger( new Settings() ) ) )->run( '' );

		self::assertSame( array(), Schema::missing_tables(), 'A missing table must be recreated by the upgrader.' );

		add_filter( 'query', array( $this, '_create_temporary_tables' ) );
		add_filter( 'query', array( $this, '_drop_temporary_tables' ) );
	}

	public function test_upgrader_leaves_failed_migration_unstamped_for_retry(): void {
		Schema::install();
		update_option( Schema::VERSION_OPTION, '', false );

		$upgrader = new Upgrader(
			new Logger( new Settings() ),
			array(
				'1.0.1' => static function (): void {
					throw new \RuntimeException( 'intentional migration failure' );
				},
			)
		);

		$upgrader->run( '' );

		self::assertSame( '', (string) get_option( Schema::VERSION_OPTION, '' ) );
	}
}
