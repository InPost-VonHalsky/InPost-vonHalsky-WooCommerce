<?php
/**
 * Plugin orchestrator.
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky;

use Inpost\VonHalsky\Config\Settings;
use Inpost\VonHalsky\Config\SettingsSanitizer;
use Inpost\VonHalsky\Db\Activator;
use Inpost\VonHalsky\Db\Schema;
use Inpost\VonHalsky\Db\Transaction;
use Inpost\VonHalsky\Db\Upgrader;
use Inpost\VonHalsky\I18n\Loader as I18nLoader;
use Inpost\VonHalsky\Log\Logger;
use Inpost\VonHalsky\Support\AdminNotices;

defined( 'ABSPATH' ) || exit;

/**
 * Wires services and registers hooks.
 *
 * Hook timing here is load-bearing and easy to get wrong:
 *
 *  - boot() runs on plugins_loaded:20, after WooCommerce, so Requirements can see WC_VERSION.
 *  - Translations load on init:0. WordPress 6.7+ emits a _doing_it_wrong notice for earlier loading,
 *    and the just-in-time loader needs init anyway.
 *  - Action Scheduler is only ever touched on init or later; scheduling from an activation hook or
 *    from plugins_loaded finds its tables absent.
 */
final class Plugin {

	/**
	 * The single instance, created on the first instance() call.
	 *
	 * @var self|null
	 */
	private static ?self $instance = null;

	/**
	 * Service container shared by every hook callback registered during boot().
	 *
	 * @var Container
	 */
	private Container $container;

	/**
	 * Whether boot() already ran; a second run would register every hook twice.
	 *
	 * @var bool
	 */
	private bool $booted = false;

	/**
	 * Whether the environment satisfied Requirements.
	 *
	 * @var bool
	 */
	private bool $usable = false;

	/**
	 * Private constructor; use instance().
	 */
	private function __construct() {
		$this->container = new Container();
	}

	/**
	 * Singleton accessor.
	 */
	public static function instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * The service container.
	 */
	public function container(): Container {
		return $this->container;
	}

	/**
	 * Convenience accessor.
	 *
	 * @param string $id Service id.
	 */
	public function get( string $id ): object {
		return $this->container->get( $id );
	}

	/**
	 * Whether the plugin is running (dependencies satisfied).
	 */
	public function is_usable(): bool {
		return $this->usable;
	}

	/**
	 * Boot.
	 */
	public function boot(): void {
		if ( $this->booted ) {
			return;
		}
		$this->booted = true;

		$requirements = new Requirements();

		if ( ! $requirements->check() ) {
			$this->usable = false;
			add_action( 'admin_notices', array( $requirements, 'render_notice' ) );

			return;
		}

		$this->usable = true;

		// Attaches the subsystem factories and hooks to the two extension points fired below. Must run
		// before register_services(), since that is where inpost_vh_register_services fires.
		Providers::init();

		$this->register_services();
		$this->register_hooks();
	}

	/**
	 * Register service factories.
	 *
	 * Order is irrelevant (factories are lazy); grouping mirrors the src/ layout.
	 */
	private function register_services(): void {
		$c = $this->container;

		$c->set(
			Settings::class,
			static fn(): Settings => new Settings()
		);

		$c->set(
			Logger::class,
			static fn( Container $c ): Logger => new Logger( $c->get( Settings::class ) )
		);

		$c->set(
			SettingsSanitizer::class,
			static fn( Container $c ): SettingsSanitizer => new SettingsSanitizer( $c->get( Settings::class ) )
		);

		$c->set(
			Transaction::class,
			static fn( Container $c ): Transaction => new Transaction( $c->get( Logger::class ) )
		);

		$c->set(
			AdminNotices::class,
			static fn(): AdminNotices => new AdminNotices()
		);

		/**
		 * Register additional services.
		 *
		 * Later phases (auth, api, sync, offers, orders) attach their factories here rather than
		 * editing this method, which keeps the boot sequence readable.
		 *
		 * @param Container $container The service container.
		 */
		do_action( 'inpost_vh_register_services', $c );
	}

	/**
	 * Register WordPress hooks.
	 */
	private function register_hooks(): void {
		$c = $this->container;

		// Translations. init:0 — see the class docblock.
		add_action( 'init', array( I18nLoader::class, 'load' ), 0 );

		// Deferred setup from activation, plus schema upgrades. Runs on init so Action Scheduler and
		// WooCommerce are both available.
		add_action( 'init', array( $this, 'maybe_upgrade' ), 5 );

		// Admin notices.
		add_action( 'admin_notices', array( $c->get( AdminNotices::class ), 'render' ) );

		// Verbosity is memoised per request; a settings save in the same request must not keep the
		// stale value.
		add_action(
			'update_option_' . Settings::OPTION,
			static function () use ( $c ): void {
				$c->get( Settings::class )->flush();
				$c->get( Logger::class )->reset_verbosity();
			}
		);

		/**
		 * Register additional hooks.
		 *
		 * @param Container $container The service container.
		 */
		do_action( 'inpost_vh_register_hooks', $c );
	}

	/**
	 * Run schema upgrades and post-activation setup.
	 *
	 * Idempotent and cheap in the common case: two option reads and a version compare.
	 */
	public function maybe_upgrade(): void {
		$needs_setup = '1' === (string) get_option( Activator::NEEDS_SETUP_OPTION, '' );
		$installed   = (string) get_option( Schema::VERSION_OPTION, '' );

		if ( ! $needs_setup && INPOST_VH_DB_VERSION === $installed ) {
			return;
		}

		( new Upgrader( $this->container->get( Logger::class ) ) )->run( $installed );

		delete_option( Activator::NEEDS_SETUP_OPTION );
	}
}
