<?php
/**
 * Integration diagnostics (F18).
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Support;

use Inpost\VonHalsky\Api\ApiConnectionValidator;
use Inpost\VonHalsky\Api\SdkFactory;
use Inpost\VonHalsky\Auth\ConnectionManager;
use Inpost\VonHalsky\Config\Secrets;
use Inpost\VonHalsky\Config\Settings;
use Inpost\VonHalsky\Db\Schema;
use Inpost\VonHalsky\Organization\OrganizationService;
use Inpost\VonHalsky\Scheduler\Scheduler;
use Inpost\VonHalsky\Sync\AttributeUpserter;
use Inpost\VonHalsky\Sync\CategoryUpserter;
use Inpost\VonHalsky\Sync\SyncRunRepository;

defined( 'ABSPATH' ) || exit;

/**
 * One place that answers "is this integration actually working?".
 *
 * Returns structured checks rather than rendering, so the admin status screen, the WP-CLI `status` command
 * and WooCommerce's own Site Health panel can all present the same findings. Magento's equivalent exists
 * only as a CLI command, which means the answer is unavailable to anyone who cannot reach a shell — and on
 * shared WordPress hosting that is most merchants.
 *
 * Each check carries a severity so a caller can compute an exit code: `error` means the integration cannot
 * work, `warning` means it will work but something will bite later, `ok` means verified.
 */
final class Health {

	public const OK      = 'ok';
	public const WARNING = 'warning';
	public const ERROR   = 'error';

	/**
	 * Constructor.
	 *
	 * @param Settings               $settings   Settings.
	 * @param ConnectionManager      $connection Connection.
	 * @param ApiConnectionValidator $validator  API probe.
	 * @param OrganizationService    $orgs       Organizations.
	 * @param SdkFactory             $sdk        SDK factory.
	 * @param Scheduler              $scheduler  Scheduler.
	 * @param SyncRunRepository      $runs       Sync runs.
	 * @param CategoryUpserter       $categories Category stats.
	 * @param AttributeUpserter      $attributes Attribute stats.
	 */
	public function __construct(
		private Settings $settings,
		private ConnectionManager $connection,
		private ApiConnectionValidator $validator,
		private OrganizationService $orgs,
		private SdkFactory $sdk,
		private Scheduler $scheduler,
		private SyncRunRepository $runs,
		private CategoryUpserter $categories,
		private AttributeUpserter $attributes
	) {}

	/**
	 * Every check.
	 *
	 * @param bool $probe_api Whether to make a live API call.
	 *
	 * @return array<int, array{id:string, label:string, status:string, message:string, detail:string}>
	 */
	public function checks( bool $probe_api = false ): array {
		return array_merge(
			$this->environment_checks(),
			$this->configuration_checks( $probe_api ),
			$this->catalogue_checks(),
			$this->scheduling_checks()
		);
	}

	/**
	 * The worst severity present.
	 *
	 * @param array<int, array<string, mixed>> $checks Checks.
	 */
	public function worst( array $checks ): string {
		foreach ( array( self::ERROR, self::WARNING ) as $severity ) {
			foreach ( $checks as $check ) {
				if ( ( $check['status'] ?? '' ) === $severity ) {
					return $severity;
				}
			}
		}

		return self::OK;
	}

	/**
	 * Whether the integration is usable end to end.
	 *
	 * @param bool $probe_api Whether to make a live API call.
	 */
	public function is_ready( bool $probe_api = false ): bool {
		return self::ERROR !== $this->worst( $this->checks( $probe_api ) );
	}

	/**
	 * Platform and dependency checks.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function environment_checks(): array {
		$checks = array();

		$checks[] = $this->check(
			'plugin',
			__( 'Wersja wtyczki', 'inpost-vonhalsky' ),
			self::OK,
			'' !== INPOST_VH_BUILD
				/* translators: 1: plugin version, 2: commit the build was made from */
				? sprintf( __( '%1$s, build %2$s', 'inpost-vonhalsky' ), INPOST_VH_VERSION, INPOST_VH_BUILD )
				/* translators: %s: plugin version */
				: sprintf( __( '%s, bez identyfikatora buildu', 'inpost-vonhalsky' ), INPOST_VH_VERSION )
		);

		$checks[] = $this->check(
			'php',
			__( 'Wersja PHP', 'inpost-vonhalsky' ),
			version_compare( PHP_VERSION, '8.1', '>=' ) ? self::OK : self::ERROR,
			PHP_VERSION
		);

		$wc_version = defined( 'WC_VERSION' ) ? (string) constant( 'WC_VERSION' ) : '';

		$checks[] = $this->check(
			'woocommerce',
			__( 'WooCommerce', 'inpost-vonhalsky' ),
			'' !== $wc_version ? self::OK : self::ERROR,
			'' !== $wc_version ? $wc_version : __( 'nieaktywne', 'inpost-vonhalsky' )
		);

		// HPOS is not required for the plugin to run, but order import behaves differently, so the merchant
		// should know which storage is live.
		$hpos = class_exists( '\\Automattic\\WooCommerce\\Utilities\\OrderUtil' )
			&& is_callable( array( '\\Automattic\\WooCommerce\\Utilities\\OrderUtil', 'custom_orders_table_usage_is_enabled' ) )
			&& \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();

		$checks[] = $this->check(
			'hpos',
			__( 'Magazyn zamówień (HPOS)', 'inpost-vonhalsky' ),
			self::OK,
			$hpos
				? __( 'HPOS włączony', 'inpost-vonhalsky' )
				: __( 'tabele postów (obsługiwane)', 'inpost-vonhalsky' )
		);

		$flavour = $this->sdk->flavour();

		$checks[] = $this->check(
			'sdk',
			__( 'SDK InPost', 'inpost-vonhalsky' ),
			'missing' === $flavour ? self::ERROR : self::OK,
			match ( $flavour ) {
				'scoped' => __( 'wbudowane, z prefiksem', 'inpost-vonhalsky' ),
				'plain'  => __( 'wbudowane, bez prefiksu — uruchom "composer build" przed wydaniem', 'inpost-vonhalsky' ),
				default  => __( 'brak — uruchom "composer install" i "composer build"', 'inpost-vonhalsky' ),
			},
			'plain' === $flavour
				? __( 'Bez prefiksowania Guzzle z tej wtyczki może kolidować z inną wtyczką na tej samej instalacji.', 'inpost-vonhalsky' )
				: ''
		);

		$missing = Schema::missing_tables();
		$pending = Schema::pending_diff();

		if ( array() !== $missing ) {
			$tables_state = self::ERROR;
			/* translators: %d: number of missing tables */
			$tables_summary = sprintf( __( 'brakuje %d tabel', 'inpost-vonhalsky' ), count( $missing ) );
		} elseif ( array() !== $pending ) {
			$tables_state   = self::WARNING;
			$tables_summary = __( 'wymagana migracja', 'inpost-vonhalsky' );
		} else {
			$tables_state   = self::OK;
			$tables_summary = __( 'kompletne', 'inpost-vonhalsky' );
		}

		$checks[] = $this->check(
			'tables',
			__( 'Tabele bazy danych', 'inpost-vonhalsky' ),
			$tables_state,
			$tables_summary,
			array() !== $missing ? implode( ', ', $missing ) : ''
		);

		// A rotated salt makes every stored secret undecryptable. Better to say so than to let it surface as
		// a mysterious authentication failure.
		$key_source = Secrets::key_source();
		$has_secret = '' !== $this->settings->get_string( Settings::CLIENT_SECRET );
		// Settings already answers this question properly; reaching for the ciphertext here would duplicate
		// the "written before encryption existed" special case it handles.
		$secret_ok = ! $has_secret || $this->settings->client_secret_readable();

		$checks[] = $this->check(
			'encryption',
			__( 'Szyfrowanie sekretu', 'inpost-vonhalsky' ),
			$secret_ok ? self::OK : self::ERROR,
			'salt' === $key_source
				? __( 'klucz pochodny od soli WordPressa', 'inpost-vonhalsky' )
				: __( 'klucz z INPOST_VH_ENCRYPTION_KEY', 'inpost-vonhalsky' ),
			$secret_ok
				? ''
				: __( 'Sekret zaszyfrowano innym kluczem — prawdopodobnie zmieniono sole w wp-config.php. Wpisz Client Secret ponownie.', 'inpost-vonhalsky' )
		);

		// The single most common cause of rejected offers.
		$scheme = wp_parse_url( home_url(), PHP_URL_SCHEME );

		$image_base = $this->settings->get_string( Settings::IMAGE_BASE_URL );
		$is_https   = 'https' === $scheme;

		if ( $is_https ) {
			$https_state   = self::OK;
			$https_summary = __( 'sklep na HTTPS', 'inpost-vonhalsky' );
		} elseif ( '' !== $image_base ) {
			// HTTP shop, but images are served from somewhere else — the offers will still validate.
			$https_state   = self::OK;
			$https_summary = __( 'sklep na HTTP, ustawiono alternatywny adres zdjęć', 'inpost-vonhalsky' );
		} else {
			$https_state   = self::WARNING;
			$https_summary = __( 'sklep na HTTP', 'inpost-vonhalsky' );
		}

		$checks[] = $this->check(
			'https',
			__( 'Adresy zdjęć', 'inpost-vonhalsky' ),
			$https_state,
			$https_summary,
			self::OK === $https_state
				? ''
				: __( 'InPost odrzuca oferty ze zdjęciami linkowanymi bez HTTPS. To najczęstsza przyczyna nieudanych publikacji.', 'inpost-vonhalsky' )
		);

		return $checks;
	}

	/**
	 * Credentials, connection and organization.
	 *
	 * @param bool $probe_api Whether to make a live API call.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function configuration_checks( bool $probe_api ): array {
		$checks = array();

		$is_sandbox = $this->settings->is_sandbox_environment();

		$checks[] = $this->check(
			'api_environment',
			__( 'Środowisko API', 'inpost-vonhalsky' ),
			$is_sandbox ? self::WARNING : self::OK,
			$is_sandbox
				? __( 'sandbox (stage)', 'inpost-vonhalsky' )
				: __( 'produkcja', 'inpost-vonhalsky' ),
			$is_sandbox
				? __( 'Oferty i zamówienia trafiają do środowiska testowego InPost, nie na produkcję.', 'inpost-vonhalsky' )
				: ''
		);

		$credentials_present = '' !== $this->settings->client_id()
			&& '' !== $this->settings->client_secret();

		$checks[] = $this->check(
			'credentials',
			__( 'Dane dostępowe', 'inpost-vonhalsky' ),
			$credentials_present ? self::OK : self::ERROR,
			$credentials_present
				? __( 'Client ID i sekret ustawione', 'inpost-vonhalsky' )
				: __( 'uzupełnij Client ID i Client Secret', 'inpost-vonhalsky' )
		);

		$status = $this->connection->status();

		$checks[] = $this->check(
			'connection',
			__( 'Autoryzacja OAuth2', 'inpost-vonhalsky' ),
			! empty( $status['connected'] ) ? self::OK : self::ERROR,
			(string) ( $status['message'] ?? '' )
		);

		if ( $this->settings->is_disabled() ) {
			$checks[] = $this->check(
				'organization',
				__( 'Organizacja', 'inpost-vonhalsky' ),
				self::WARNING,
				__( 'integracja wyłączona w ustawieniach', 'inpost-vonhalsky' )
			);
		} else {
			$organization_id = $this->settings->organization_id();
			$name            = '' !== $organization_id ? $this->orgs->current_name() : '';

			if ( '' === $organization_id ) {
				$org_summary = __( 'nie wybrano organizacji', 'inpost-vonhalsky' );
			} else {
				// Prefer the human name; fall back to the id when the name has not been synced yet.
				$org_summary = '' !== $name ? $name : $organization_id;
			}

			// A selection that has dropped out of the active listing is kept on purpose (the picker shows
			// it marked "brak dostępu"), so nothing else in the plugin raises an alarm — publishing simply
			// starts failing against the API. Say it here instead of letting it pass as OK.
			if ( '' !== $organization_id && $this->orgs->selected_lost_access() ) {
				$status_code = self::WARNING;
				$org_summary = sprintf(
					/* translators: %s: organization name or id */
					__( '%s — konto nie ma już dostępu do tej organizacji', 'inpost-vonhalsky' ),
					$org_summary
				);
				$detail = __( 'Wybór został zachowany i nie zostanie podmieniony. Przywróć uprawnienia konta w panelu InPost i odśwież listę organizacji, albo wybierz w ustawieniach inną organizację.', 'inpost-vonhalsky' );
			} else {
				$status_code = '' !== $organization_id ? self::OK : self::ERROR;
				$detail      = '';
			}

			$checks[] = $this->check(
				'organization',
				__( 'Organizacja', 'inpost-vonhalsky' ),
				$status_code,
				$org_summary,
				$detail
			);
		}

		if ( $probe_api ) {
			$reachable = $this->validator->can_connect( true );

			$checks[] = $this->check(
				'api',
				__( 'Łączność z API', 'inpost-vonhalsky' ),
				$reachable ? self::OK : self::ERROR,
				$reachable
					? __( 'API odpowiada', 'inpost-vonhalsky' )
					: __( 'brak odpowiedzi — sprawdź logi WooCommerce', 'inpost-vonhalsky' )
			);
		}

		if ( $this->settings->is_test_mode() ) {
			$checks[] = $this->check(
				'test_mode',
				__( 'Tryb testowy', 'inpost-vonhalsky' ),
				self::WARNING,
				__( 'włączony — wysyłany jest nagłówek X-Mock-Bypass', 'inpost-vonhalsky' ),
				__( 'Wyłącz przed pracą na prawdziwych danych.', 'inpost-vonhalsky' )
			);
		}

		return $checks;
	}

	/**
	 * Catalogue readiness.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function catalogue_checks(): array {
		if ( array() !== Schema::missing_tables() ) {
			return array();
		}

		$language   = $this->settings->api_language();
		$categories = $this->categories->stats( $language );
		$attributes = $this->attributes->stats( $language );

		$checks = array();

		$active_summary = sprintf(
			_n( '%d aktywna kategoria', '%d aktywnych kategorii', $categories['active'], 'inpost-vonhalsky' ),
			$categories['active']
		);
		$leaf_summary   = sprintf(
			_n( '%d kategoria końcowa', '%d kategorii końcowych', $categories['leaves'], 'inpost-vonhalsky' ),
			$categories['leaves']
		);

		$checks[] = $this->check(
			'categories',
			__( 'Kategorie InPost', 'inpost-vonhalsky' ),
			$categories['leaves'] > 0 ? self::OK : self::WARNING,
			$categories['leaves'] > 0
				? sprintf(
					/* translators: 1: active category count, 2: leaf category count */
					__( '%1$s, %2$s', 'inpost-vonhalsky' ),
					$active_summary,
					$leaf_summary
				)
				: __( 'katalog jeszcze nie zaimportowany', 'inpost-vonhalsky' )
		);

		$unresolved = $this->categories->unresolved_parents( $language );

		if ( $unresolved > 0 ) {
			$checks[] = $this->check(
				'category_parents',
				__( 'Spójność drzewa kategorii', 'inpost-vonhalsky' ),
				self::WARNING,
				sprintf(
					_n(
						'%d kategoria bez rozwiązanego rodzica',
						'%d kategorii bez rozwiązanego rodzica',
						$unresolved,
						'inpost-vonhalsky'
					),
					$unresolved
				),
				__( 'API opisało kategorię, której rodzica nie zwróciło. Zwykle mija po kolejnej synchronizacji.', 'inpost-vonhalsky' )
			);
		}

		$checks[] = $this->check(
			'attributes',
			__( 'Atrybuty InPost', 'inpost-vonhalsky' ),
			$attributes['relations'] > 0 ? self::OK : self::WARNING,
			$attributes['relations'] > 0
				? sprintf(
					/* translators: 1: attributes, 2: relations, 3: required */
					__( '%1$d atrybutów, %2$d powiązań (%3$d wymaganych)', 'inpost-vonhalsky' ),
					$attributes['active'],
					$attributes['relations'],
					$attributes['required']
				)
				: __( 'atrybuty jeszcze nie zaimportowane', 'inpost-vonhalsky' )
		);

		$checks[] = $this->check(
			'mapping',
			__( 'Mapowanie kategorii sklepu', 'inpost-vonhalsky' ),
			$categories['mapped_leaves'] > 0 ? self::OK : self::WARNING,
			$categories['mapped_leaves'] > 0
				? sprintf(
					_n(
						'%d kategoria InPost powiązana ze sklepem',
						'%d kategorii InPost powiązanych ze sklepem',
						$categories['mapped_leaves'],
						'inpost-vonhalsky'
					),
					$categories['mapped_leaves']
				)
				: __( 'brak mapowań — publikacja ofert będzie blokowana', 'inpost-vonhalsky' )
		);

		return $checks;
	}

	/**
	 * Background processing.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function scheduling_checks(): array {
		$checks = array();

		if ( ! $this->scheduler->available() ) {
			$checks[] = $this->check(
				'action_scheduler',
				__( 'Action Scheduler', 'inpost-vonhalsky' ),
				self::ERROR,
				__( 'niedostępny — zadania w tle nie będą działać', 'inpost-vonhalsky' )
			);

			return $checks;
		}
		$counts = $this->scheduler->counts();
		// Plain variables for _n(): wp i18n make-pot skipped the calls whose count was a cast expression,
		// so these strings never reached the catalog and stayed Polish under every locale.
		$pending = (int) ( $counts['pending'] ?? 0 );
		$failed  = (int) ( $counts['failed'] ?? 0 );

		$checks[] = $this->check(
			'action_scheduler',
			__( 'Kolejka zadań', 'inpost-vonhalsky' ),
			$failed > 0 ? self::WARNING : self::OK,
			sprintf(
				/* translators: 1: pending actions, 2: failed actions */
				__( '%1$s, %2$s', 'inpost-vonhalsky' ),
				/* translators: %d: number of pending actions */
				sprintf( _n( '%d oczekująca akcja', '%d oczekujących akcji', $pending, 'inpost-vonhalsky' ), $pending ),
				/* translators: %d: number of failed actions */
				sprintf( _n( '%d nieudana akcja', '%d nieudanych akcji', $failed, 'inpost-vonhalsky' ), $failed )
			)
		);

		// WP-Cron disabled is the recommended setup when a system cron runs the queue (the stage host timer
		// does, every minute), and the quiet failure behind "every sync looks stuck" when nothing does.
		// Past-due actions are what tells the two apart.
		if ( defined( 'DISABLE_WP_CRON' ) && constant( 'DISABLE_WP_CRON' ) ) {
			$overdue = $this->scheduler->overdue( 10 * MINUTE_IN_SECONDS );

			$checks[] = 0 === $overdue
				? $this->check(
					'cron',
					__( 'Cron', 'inpost-vonhalsky' ),
					self::OK,
					__( 'WP-Cron wyłączony, zadania uruchamia systemowy cron', 'inpost-vonhalsky' )
				)
				: $this->check(
					'cron',
					__( 'Cron', 'inpost-vonhalsky' ),
					self::WARNING,
					sprintf(
						/* translators: %d: number of actions waiting past their due time */
						_n( 'WP-Cron wyłączony, %d zadanie czeka ponad 10 minut', 'WP-Cron wyłączony, %d zadań czeka ponad 10 minut', $overdue, 'inpost-vonhalsky' ),
						$overdue
					),
					__( 'Upewnij się, że systemowy cron uruchamia "wp action-scheduler run" — inaczej zadania pozostaną w kolejce.', 'inpost-vonhalsky' )
				);
		}

		foreach ( array( SyncRunRepository::TYPE_CATEGORIES, SyncRunRepository::TYPE_ATTRIBUTES ) as $type ) {
			$current = $this->runs->current( $type );
			$last    = $this->runs->last_success( $type );

			if ( null !== $current ) {
				$checks[] = $this->check(
					'run_' . $type,
					$this->run_label( $type ),
					self::OK,
					sprintf(
						/* translators: 1: phase, 2: processed count */
						__( 'w toku — faza %1$s, przetworzono %2$d', 'inpost-vonhalsky' ),
						(string) $current['phase'],
						(int) $current['processed']
					)
				);

				continue;
			}

			$checks[] = $this->check(
				'run_' . $type,
				$this->run_label( $type ),
				null !== $last ? self::OK : self::WARNING,
				null !== $last && '' !== (string) $last['finished_at']
					? sprintf(
						/* translators: %s: human-readable time difference */
						__( 'ostatnio zakończono %s temu', 'inpost-vonhalsky' ),
						human_time_diff( (int) strtotime( (string) $last['finished_at'] . ' UTC' ) )
					)
					: __( 'jeszcze nie uruchomiono', 'inpost-vonhalsky' ),
				null !== $last ? (string) $last['message'] : ''
			);
		}

		return $checks;
	}

	/**
	 * Label for a run type.
	 *
	 * @param string $type Run type.
	 */
	private function run_label( string $type ): string {
		return SyncRunRepository::TYPE_CATEGORIES === $type
			? __( 'Synchronizacja kategorii', 'inpost-vonhalsky' )
			: __( 'Synchronizacja atrybutów', 'inpost-vonhalsky' );
	}

	/**
	 * Build a check row.
	 *
	 * @param string $id      Identifier.
	 * @param string $label   Label.
	 * @param string $status  Severity.
	 * @param string $message Short result.
	 * @param string $detail  Optional guidance.
	 *
	 * @return array{id:string, label:string, status:string, message:string, detail:string}
	 */
	private function check( string $id, string $label, string $status, string $message, string $detail = '' ): array {
		return array(
			'id'      => $id,
			'label'   => $label,
			'status'  => $status,
			'message' => $message,
			'detail'  => $detail,
		);
	}
}
