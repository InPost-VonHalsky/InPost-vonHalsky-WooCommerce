<?php
/**
 * Schema upgrades.
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Db;

use Inpost\VonHalsky\Config\Settings;
use Inpost\VonHalsky\Log\Logger;
use Inpost\VonHalsky\Support\Security;

defined( 'ABSPATH' ) || exit;

/**
 * Brings an existing install up to the current schema version.
 *
 * Because Schema::install() is dbDelta-driven and idempotent, most upgrades need nothing more than
 * re-running it. Migrations exist only for changes dbDelta cannot express: backfilling a new column,
 * renaming, or repairing data.
 *
 * The version is also re-stamped when tables exist but the option is missing, which happens after a
 * partial restore and would otherwise make every request think an upgrade is pending.
 */
final class Upgrader {

	/**
	 * Optional migration registry override, used by regression tests to exercise failure handling.
	 *
	 * @var array<string, callable(): void>|null
	 */
	private ?array $migration_overrides;

	/**
	 * Constructor.
	 *
	 * @param Logger                               $logger Logger.
	 * @param array<string, callable(): void>|null $migration_overrides Optional migration registry.
	 */
	public function __construct( private Logger $logger, ?array $migration_overrides = null ) {
		$this->migration_overrides = $migration_overrides;
	}

	/**
	 * Run the upgrade.
	 *
	 * @param string $from Installed version, '' when unknown.
	 */
	public function run( string $from ): void {
		$missing = Schema::missing_tables();

		if ( array() !== $missing || INPOST_VH_DB_VERSION !== $from ) {
			$this->logger->info(
				'Running schema install/upgrade.',
				array(
					'from'    => '' === $from ? '(unknown)' : $from,
					'to'      => INPOST_VH_DB_VERSION,
					'missing' => $missing,
				)
			);

			Schema::install();
			SchemaInspector::refresh_engine();
			// Schema::install() stamps the current schema version itself. Restore the migration checkpoint
			// before running data migrations so a later failure cannot falsely mark them complete.
			update_option( Schema::VERSION_OPTION, $from, false );
		}

		foreach ( $this->migrations() as $version => $migration ) {
			if ( '' !== $from && version_compare( $from, $version, '>=' ) ) {
				continue;
			}

			try {
				$migration();
				update_option( Schema::VERSION_OPTION, $version, false );
				$this->logger->info( 'Applied migration.', array( 'version' => $version ) );
			} catch ( \Throwable $e ) {
				// Leave the option at the last successful migration so the failed step is retried next load.
				$this->logger->error(
					'Migration failed.',
					array(
						'version'   => $version,
						'exception' => $e->getMessage(),
					)
				);

				return;
			}
		}

		// Roles may have been added since activation.
		Security::add_caps();

		update_option( Schema::VERSION_OPTION, INPOST_VH_DB_VERSION, false );

		if ( ! SchemaInspector::is_innodb() ) {
			$this->logger->warning(
				'InPost tables are not using InnoDB; transactional writes are not atomic. Convert the tables to InnoDB.',
				array( 'engine' => (string) get_option( SchemaInspector::ENGINE_OPTION, '' ) )
			);
		}
	}

	/**
	 * Data migrations, keyed by the version that introduces them.
	 *
	 * Keep them small and idempotent. They run in key order; a failure stops the upgrade and leaves the
	 * version option at the last successful migration so the failed step can be retried.
	 *
	 * @return array<string, callable(): void>
	 */
	private function migrations(): array {
		return $this->migration_overrides ?? array(
			// 1.0.0 is the initial schema; dbDelta creates everything, so there is nothing to migrate.
			'1.0.2' => array( self::class, 'clear_any_required' ),
			'1.1.2' => array( self::class, 'keep_stored_attribute_values' ),
		);
	}

	/**
	 * Mark the attribute values offers already hold as manual (GOKINT-1138).
	 *
	 * Before 1.1.2 a stored value always won over the product, so a value copied from the product when the draft
	 * was created never followed later product changes. New drafts store such values as "product", recomputed on
	 * every send. Existing rows cannot tell a copied value from a typed one, so they stay "manual": offers go out
	 * exactly as before until the merchant restores a value from the product (bulk attribute edit).
	 *
	 * The never-read dictionary value option goes too; the value map has its own table now.
	 *
	 * @throws \RuntimeException When the update fails, so the upgrader leaves the version for a retry.
	 */
	public static function keep_stored_attribute_values(): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-off migration on a custom table.
		$updated = $wpdb->query(
			$wpdb->prepare( 'UPDATE %i SET value_source = %s', Schema::table( Schema::OFFER_ATTRIBUTES ), 'manual' )
		);

		if ( false === $updated ) {
			throw new \RuntimeException( 'Could not mark stored offer attribute values as manual.' );
		}

		delete_option( Settings::VALUE_MAP_OPTION );
	}

	/**
	 * Un-require attributes whose expectedValue is ANY.
	 *
	 * Before 1.0.2 every code outside NULL_OR_* was stored as required, but the API defines ANY (none, one or
	 * many values) as optional, so offers were blocked on fields InPost does not require. The attribute row
	 * keeps the expectedValue of the last category payload; the next attribute sync recomputes every row from
	 * the API anyway, this only stops the wrong requirement from lasting until then.
	 *
	 * @throws \RuntimeException When an update fails, so the upgrader leaves the version for a retry.
	 */
	public static function clear_any_required(): void {
		global $wpdb;

		$attributes = Schema::table( Schema::ATTRIBUTE );
		$relations  = Schema::table( Schema::CATEGORY_ATTRIBUTE );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-off data migration on a custom table.
		$fixed_relations = $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i r JOIN %i a ON a.entity_id = r.inpost_attribute_id SET r.required = 0
				  WHERE r.required = 1 AND UPPER(a.expected_value) = %s',
				$relations,
				$attributes,
				'ANY'
			)
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-off data migration on a custom table.
		$fixed_attributes = $wpdb->query(
			$wpdb->prepare( 'UPDATE %i SET required = 0 WHERE required = 1 AND UPPER(expected_value) = %s', $attributes, 'ANY' )
		);

		if ( false === $fixed_relations || false === $fixed_attributes ) {
			throw new \RuntimeException( 'Could not clear the required flag of ANY attributes: ' . $wpdb->last_error );
		}
	}
}
