<?php
/**
 * The one and only settings facade.
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Config;

defined( 'ABSPATH' ) || exit;

/**
 * Typed access to every configuration value.
 *
 * One facade, one option, one set of key constants. The PrestaShop port has two competing config
 * classes with divergent keys (including a getOrganizationId(): ?int for what is actually a string
 * UUID), and Magento has a settings screen writing email_settings/disable_emails while the consuming
 * code reads disable_customer_emails — so the admin toggle does nothing at all. Both failures come
 * from key names existing in more than one place as literals.
 *
 * Hence: every key is a constant here, the settings screen renders from KEYS, the sanitizer validates
 * against KEYS, and a unit test asserts the registered settings match the constants. A typo becomes a
 * test failure instead of a silently inert feature.
 */
final class Settings {

	/**
	 * The single option holding everything except tokens.
	 *
	 * Autoloaded: it is read on nearly every request that touches an offer or an order, and it is a
	 * few kilobytes.
	 */
	public const OPTION = 'inpost_vh_settings';

	/**
	 * Product-field mapping lives in its own option: it is edited on a different screen, and keeping
	 * it separate means a settings save cannot clobber it.
	 */
	public const FIELD_MAP_OPTION = 'inpost_vh_field_map';

	/**
	 * Legacy dictionary value option, never read. Deleted by the 1.1.2 migration and on uninstall; the value
	 * map lives in its own table (Schema::ATTRIBUTE_VALUE_MAP).
	 */
	public const VALUE_MAP_OPTION = 'inpost_vh_attribute_value_map';

	// ---------------------------------------------------------------- connection
	public const CLIENT_ID        = 'client_id';
	public const CLIENT_SECRET    = 'client_secret';
	public const API_URL          = 'api_url';
	public const AUTH_URL         = 'authorization_service_url';
	public const SANDBOX_API_URL  = 'api_url_sandbox';
	public const SANDBOX_AUTH_URL = 'authorization_service_url_sandbox';
	public const ORGS_ENDPOINT    = 'user_organizations_endpoint';
	public const ORGANIZATION_ID  = 'organization_id';
	public const ADMIN_ACCOUNT    = 'admin_account';
	public const TEST_MODE        = 'test_mode';
	public const SANDBOX_MODE     = 'sandbox_mode';
	public const LANGUAGE         = 'language';

	/**
	 * Factory defaults for the two endpoint pairs a merchant chooses between via {@see self::SANDBOX_MODE}.
	 *
	 * Both pairs are always stored and always shown on the settings screen — API_URL/AUTH_URL for
	 * production, SANDBOX_API_URL/SANDBOX_AUTH_URL for InPost's sandbox — the toggle only picks which
	 * pair {@see self::api_url()}/{@see self::auth_url()} resolve to; it never hides the other one, so a
	 * merchant can prepare both before switching. Production is the factory default (Z-07): a merchant
	 * who never touches the connection section must land on InPost's live marketplace, not on staging.
	 */
	private const PRODUCTION_API_URL  = 'https://api.inpost-group.com/inpsa';
	private const PRODUCTION_AUTH_URL = 'https://account.inpost-group.com/oauth2/authorize';
	private const STAGING_API_URL     = 'https://stage-api.inpost-group.com/inpsa';
	private const STAGING_AUTH_URL    = 'https://stage-account.inpost-group.com/oauth2/authorize';

	// ---------------------------------------------------------------- diagnostics
	public const EXTENDED_LOGS = 'extended_logs';

	// ---------------------------------------------------------------- offers
	public const AUTO_SYNC                = 'auto_sync';
	public const ALLOW_ALT_IDENTIFICATION = 'allow_alt_identification';
	public const PROBE_IMAGES             = 'probe_images';
	public const IMAGE_BASE_URL           = 'image_base_url';
	public const IMAGE_OVERRIDE_URL       = 'image_override_url';
	public const PRODUCTIZATION           = 'productization';
	public const HINT_NAME_FALLBACK       = 'hint_name_fallback';
	public const HINT_ATTRIBUTE_BY_NAME   = 'hint_attribute_by_name';
	public const HINT_CACHE_TTL           = 'hint_cache_ttl';
	public const SEND_MAX_ATTEMPTS        = 'send_max_attempts';
	public const CREATE_MAX_RETRIES       = 'create_command_max_retries';
	public const POLL_LIMIT               = 'poll_limit';
	public const POLL_TIME_BUDGET         = 'poll_time_budget';
	public const RESYNC_LIMIT             = 'resync_limit';
	public const BATCH_SIZE               = 'batch_size';
	public const DIRTY_BURST_LIMIT        = 'dirty_burst_limit';
	public const DEFAULT_STOCK_UNIT       = 'default_stock_unit';
	public const DEFAULT_STOCK_QUANTITY   = 'default_stock_quantity';

	// ---------------------------------------------------------------- offer defaults
	public const RETURN_POLICY    = 'post_sale_return_policy';
	public const COMPLAINT_POLICY = 'post_sale_complaint_policy';
	public const SHIPPING_TIME    = 'shipping_time';

	// InPost price (GOKINT-1139): which shop price, a % change and rounding.
	public const PRICE_SOURCE          = 'price_source';
	public const PRICE_PERCENT         = 'price_percent';
	public const PRICE_ROUNDING        = 'price_rounding';
	public const DEFAULT_TAX_RATE_INFO = 'default_tax_rate_info';

	public const MANUFACTURER_NAME          = 'manufacturer_name';
	public const MANUFACTURER_STREET        = 'manufacturer_address_street';
	public const MANUFACTURER_BUILDING      = 'manufacturer_address_building_number';
	public const MANUFACTURER_APARTMENT     = 'manufacturer_address_apartment_number';
	public const MANUFACTURER_CITY          = 'manufacturer_address_city';
	public const MANUFACTURER_POSTAL_CODE   = 'manufacturer_address_postal_code';
	public const MANUFACTURER_COUNTRY_CODE  = 'manufacturer_address_country_code';
	public const MANUFACTURER_PHONE         = 'manufacturer_phone';
	public const MANUFACTURER_EMAIL         = 'manufacturer_email';
	public const MANUFACTURER_WEBSITE       = 'manufacturer_website';
	public const GPSR_BATCH_NUMBER          = 'gpsr_batch_number';
	public const GPSR_CE_MARKING            = 'gpsr_ce_marking';
	public const GPSR_SAFETY_INFORMATION    = 'gpsr_safety_information';
	public const GPSR_DOES_NOT_REQUIRE_INFO = 'gpsr_does_not_require_info';

	// ---------------------------------------------------------------- sync
	public const SYNC_CONCURRENCY      = 'sync_concurrency';
	public const CATEGORY_BATCH_SIZE   = 'category_batch_size';
	public const ATTRIBUTE_BATCH_SIZE  = 'attribute_batch_size';
	public const TERM_PICKER_THRESHOLD = 'term_picker_threshold';

	// ---------------------------------------------------------------- schedules
	// Per-job enable/interval keys come from Scheduler::enabled_key()/interval_key(), see cron_defaults().
	public const CRON_DAILY_HOUR = 'cron_daily_hour';

	// ---------------------------------------------------------------- events
	public const EVENT_LIMIT           = 'event_limit';
	public const EVENT_MAX_PAGES       = 'event_max_pages';
	public const EVENT_BOOTSTRAP_PAGES = 'event_bootstrap_pages';
	public const OFFER_REFRESH_BUDGET  = 'offer_refresh_budget';
	public const OFFER_REFRESH_SECONDS = 'offer_refresh_seconds';

	// ---------------------------------------------------------------- orders
	public const ORDERS_PAGE_SIZE = 'orders_page_size';
	public const ORDERS_MAX_PAGES = 'orders_max_pages';
	public const CUSTOMER_MODE    = 'customer_mode';
	public const TAX_MODE         = 'tax_mode';
	public const REDUCE_STOCK     = 'reduce_stock';

	// ---------------------------------------------------------------- emails
	public const DISABLE_EMAILS     = 'disable_emails';
	public const DISABLED_EMAIL_IDS = 'disabled_email_ids';
	public const LOG_SUPPRESSED     = 'log_suppressed_emails';

	/**
	 * Sentinel meaning "the integration is switched off for this scope".
	 *
	 * Ported from Magento, where organization_id may legitimately hold this. Every consumer must treat
	 * it as *not configured* rather than as a real organization id.
	 */
	public const DISABLED_SENTINEL = 'disabled';

	/**
	 * Request-scoped cache of the option array.
	 *
	 * @var array<string, mixed>|null
	 */
	private ?array $values = null;

	/**
	 * Every default. This map IS the list of valid keys.
	 *
	 * Anything absent from here is dropped by all() and by the sanitizer, so a key that is rendered on
	 * the settings screen but missing from this map would silently never persist.
	 *
	 * @return array<string, mixed>
	 */
	public static function defaults(): array {
		return array_merge( self::cron_defaults(), self::own_defaults() );
	}

	/**
	 * Per-job enable flags and intervals, derived from the scheduler's job registry.
	 *
	 * Generated rather than hand-listed so adding a job cannot leave its settings unpersistable.
	 *
	 * @return array<string, mixed>
	 */
	private static function cron_defaults(): array {
		$defaults = array();

		foreach ( \Inpost\VonHalsky\Scheduler\Scheduler::jobs() as $job => $definition ) {
			$defaults[ \Inpost\VonHalsky\Scheduler\Scheduler::enabled_key( $job ) ]  = true;
			$defaults[ \Inpost\VonHalsky\Scheduler\Scheduler::interval_key( $job ) ] = (int) $definition['interval'];
		}

		return $defaults;
	}

	/**
	 * The hand-maintained settings.
	 *
	 * @return array<string, mixed>
	 */
	private static function own_defaults(): array {
		return array(
			// Connection. Both endpoint pairs are seeded with their factory defaults; SANDBOX_MODE below
			// picks which one api_url()/auth_url() return — see the constants' docblock (Z-07: production
			// is the default, staging requires the explicit sandbox toggle).
			self::CLIENT_ID                  => '',
			self::CLIENT_SECRET              => '',
			self::API_URL                    => self::PRODUCTION_API_URL,
			self::AUTH_URL                   => self::PRODUCTION_AUTH_URL,
			self::SANDBOX_API_URL            => self::STAGING_API_URL,
			self::SANDBOX_AUTH_URL           => self::STAGING_AUTH_URL,
			self::ORGS_ENDPOINT              => '',
			self::ORGANIZATION_ID            => '',
			self::ADMIN_ACCOUNT              => '',
			self::TEST_MODE                  => false,
			self::SANDBOX_MODE               => false,
			self::LANGUAGE                   => 'pl',

			self::EXTENDED_LOGS              => false,

			// Offers.
			self::AUTO_SYNC                  => true,
			self::ALLOW_ALT_IDENTIFICATION   => false,
			self::PROBE_IMAGES               => false,
			self::IMAGE_BASE_URL             => '',
			self::IMAGE_OVERRIDE_URL         => '',
			self::PRODUCTIZATION             => true,
			self::HINT_NAME_FALLBACK         => true,
			self::HINT_ATTRIBUTE_BY_NAME     => true,
			self::HINT_CACHE_TTL             => 86400,
			self::SEND_MAX_ATTEMPTS          => 3,
			self::CREATE_MAX_RETRIES         => 3,
			self::POLL_LIMIT                 => 50,
			self::POLL_TIME_BUDGET           => 30,
			self::RESYNC_LIMIT               => 50,
			self::BATCH_SIZE                 => 100,
			self::DIRTY_BURST_LIMIT          => 2000,
			self::DEFAULT_STOCK_UNIT         => 'UNIT',
			self::DEFAULT_STOCK_QUANTITY     => 1,

			// Offer defaults.
			self::RETURN_POLICY              => '',
			self::COMPLAINT_POLICY           => '',
			self::SHIPPING_TIME              => 2,
			self::DEFAULT_TAX_RATE_INFO      => '23%',
			// Stored as a string: a float default would be sanitized as text and compared inexactly.
			self::PRICE_SOURCE               => 'active',
			self::PRICE_PERCENT              => '0',
			self::PRICE_ROUNDING             => 'none',

			self::MANUFACTURER_NAME          => '',
			self::MANUFACTURER_STREET        => '',
			self::MANUFACTURER_BUILDING      => '',
			self::MANUFACTURER_APARTMENT     => '',
			self::MANUFACTURER_CITY          => '',
			self::MANUFACTURER_POSTAL_CODE   => '',
			self::MANUFACTURER_COUNTRY_CODE  => 'PL',
			self::MANUFACTURER_PHONE         => '',
			self::MANUFACTURER_EMAIL         => '',
			self::MANUFACTURER_WEBSITE       => '',
			self::GPSR_BATCH_NUMBER          => '',
			self::GPSR_CE_MARKING            => false,
			self::GPSR_SAFETY_INFORMATION    => '',
			self::GPSR_DOES_NOT_REQUIRE_INFO => false,

			// Sync.
			self::SYNC_CONCURRENCY           => 1,
			self::CATEGORY_BATCH_SIZE        => 25,
			self::ATTRIBUTE_BATCH_SIZE       => 50,
			self::TERM_PICKER_THRESHOLD      => 200,

			// Schedules. Daily jobs start at this hour, site time — 02:00 like the Magento crontab.
			self::CRON_DAILY_HOUR            => 2,

			// Events.
			self::EVENT_LIMIT                => 200,
			self::EVENT_MAX_PAGES            => 5,
			self::EVENT_BOOTSTRAP_PAGES      => 1,
			self::OFFER_REFRESH_BUDGET       => 25,
			self::OFFER_REFRESH_SECONDS      => 25,

			// Orders.
			self::ORDERS_PAGE_SIZE           => 30,
			self::ORDERS_MAX_PAGES           => 10,
			self::CUSTOMER_MODE              => 'link_existing',
			self::TAX_MODE                   => 'none',
			self::REDUCE_STOCK               => true,

			// Emails. Customer-facing order mail off, admin mail ON: the requirement is about not
			// duplicating *customer* communication, and the merchant must still learn about a sale.
			self::DISABLE_EMAILS             => true,
			self::DISABLED_EMAIL_IDS         => array(
				'customer_on_hold_order',
				'customer_processing_order',
				'customer_completed_order',
				'customer_refunded_order',
				'customer_invoice',
				'customer_note',
			),
			self::LOG_SUPPRESSED             => true,
		);
	}

	/**
	 * Hard bounds for numeric settings, applied at the getter so an out-of-range stored value can
	 * never reach the API.
	 *
	 * The API maxima are not advisory: limit > 30 on orders and limit > 1000 on events are rejected.
	 *
	 * @return array<string, array{0:int,1:int}> key => [min, max]
	 */
	public static function bounds(): array {
		return array(
			self::SHIPPING_TIME          => array( 0, 365 ),
			self::HINT_CACHE_TTL         => array( 0, 2592000 ),
			self::SEND_MAX_ATTEMPTS      => array( 1, 10 ),
			self::CREATE_MAX_RETRIES     => array( 0, 10 ),
			self::POLL_LIMIT             => array( 1, 500 ),
			self::POLL_TIME_BUDGET       => array( 5, 120 ),
			self::RESYNC_LIMIT           => array( 1, 500 ),
			self::BATCH_SIZE             => array( 1, 100 ),
			self::DIRTY_BURST_LIMIT      => array( 100, 100000 ),
			self::DEFAULT_STOCK_QUANTITY => array( 0, 1000000 ),
			self::SYNC_CONCURRENCY       => array( 1, 4 ),
			self::CATEGORY_BATCH_SIZE    => array( 1, 100 ),
			self::ATTRIBUTE_BATCH_SIZE   => array( 1, 200 ),
			self::TERM_PICKER_THRESHOLD  => array( 10, 10000 ),
			self::EVENT_LIMIT            => array( 1, 1000 ),  // API maximum is 1000.
			self::EVENT_MAX_PAGES        => array( 1, 50 ),
			self::EVENT_BOOTSTRAP_PAGES  => array( 1, 10 ),
			self::OFFER_REFRESH_BUDGET   => array( 0, 500 ),
			self::OFFER_REFRESH_SECONDS  => array( 5, 120 ),
			self::ORDERS_PAGE_SIZE       => array( 1, 30 ),    // API maximum is 30.
			self::ORDERS_MAX_PAGES       => array( 1, 100 ),
			self::CRON_DAILY_HOUR        => array( 0, 23 ),
		);
	}

	/**
	 * Keys whose stored value is encrypted at rest.
	 *
	 * @return string[]
	 */
	public static function encrypted_keys(): array {
		return array( self::CLIENT_SECRET );
	}

	/**
	 * Read the whole settings array, defaults merged in.
	 *
	 * @return array<string, mixed>
	 */
	public function all(): array {
		if ( null === $this->values ) {
			$stored = get_option( self::OPTION, array() );
			$stored = is_array( $stored ) ? $stored : array();

			// Unknown keys are dropped rather than preserved: a stale key from an older version would
			// otherwise linger and confuse the status screen.
			$this->values = array_merge( self::defaults(), array_intersect_key( $stored, self::defaults() ) );
		}

		return $this->values;
	}

	/**
	 * Forget the cached array. Call after any write.
	 */
	public function flush(): void {
		$this->values = null;
	}

	/**
	 * Raw value with a fallback.
	 *
	 * @param string $key     Setting key.
	 * @param mixed  $default_value Fallback when the key is unknown.
	 */
	public function get( string $key, mixed $default_value = null ): mixed {
		$all = $this->all();

		return array_key_exists( $key, $all ) ? $all[ $key ] : $default_value;
	}

	/**
	 * String value.
	 *
	 * @param string $key           Setting key.
	 * @param string $default_value Fallback.
	 */
	public function get_string( string $key, string $default_value = '' ): string {
		$value = $this->get( $key, $default_value );

		return is_scalar( $value ) ? trim( (string) $value ) : $default_value;
	}

	/**
	 * Integer value, clamped to the declared bounds.
	 *
	 * @param string $key           Setting key.
	 * @param int    $default_value Fallback.
	 */
	public function get_int( string $key, int $default_value = 0 ): int {
		$value = $this->get( $key, $default_value );
		$value = is_numeric( $value ) ? (int) $value : $default_value;

		$bounds = self::bounds();
		if ( isset( $bounds[ $key ] ) ) {
			list( $min, $max ) = $bounds[ $key ];
			$value             = max( $min, min( $max, $value ) );
		}

		return $value;
	}

	/**
	 * Boolean value.
	 *
	 * @param string $key           Setting key.
	 * @param bool   $default_value Fallback.
	 */
	public function get_bool( string $key, bool $default_value = false ): bool {
		$value = $this->get( $key, $default_value );

		if ( is_bool( $value ) ) {
			return $value;
		}

		return in_array( strtolower( (string) $value ), array( '1', 'yes', 'true', 'on' ), true );
	}

	/**
	 * Array value.
	 *
	 * @param string       $key           Setting key.
	 * @param array<mixed> $default_value Fallback.
	 *
	 * @return array<mixed>
	 */
	public function get_array( string $key, array $default_value = array() ): array {
		$value = $this->get( $key, $default_value );

		return is_array( $value ) ? $value : $default_value;
	}

	/**
	 * Persist a partial update.
	 *
	 * @param array<string, mixed> $changes Key => value.
	 */
	public function update( array $changes ): void {
		$current = $this->all();
		$next    = array_merge( $current, array_intersect_key( $changes, self::defaults() ) );

		update_option( self::OPTION, $next, true );
		$this->flush();
	}

	// ------------------------------------------------------------------ typed accessors

	/**
	 * The OAuth2 client id.
	 */
	public function client_id(): string {
		return $this->get_string( self::CLIENT_ID );
	}

	/**
	 * The decrypted OAuth2 client secret.
	 *
	 * Returns '' both when unset and when undecryptable. Health distinguishes those two cases via
	 * Secrets::key_fingerprint_matches(); callers only need to know they cannot authenticate.
	 */
	public function client_secret(): string {
		$stored = (string) $this->get( self::CLIENT_SECRET, '' );

		if ( '' === $stored ) {
			return '';
		}

		if ( ! Secrets::is_encrypted( $stored ) ) {
			// Written before encryption was in place, or by hand. Usable, and re-encrypted on the next
			// settings save.
			return $stored;
		}

		return (string) ( Secrets::decrypt( $stored ) ?? '' );
	}

	/**
	 * Whether the stored secret can be decrypted with the current key.
	 */
	public function client_secret_readable(): bool {
		$stored = (string) $this->get( self::CLIENT_SECRET, '' );

		if ( '' === $stored ) {
			return false;
		}

		if ( ! Secrets::is_encrypted( $stored ) ) {
			return true;
		}

		return null !== Secrets::decrypt( $stored );
	}

	/**
	 * API base URL, without a trailing slash.
	 *
	 * The trailing slash is trimmed here rather than at save time so a hand-edited option cannot
	 * produce '…/inpsa//v1/categories'. Magento needs a whole backend model for this.
	 *
	 * Both the production and sandbox pair are stored and editable at all times; {@see self::is_sandbox_mode()}
	 * only picks which one is effective.
	 */
	public function api_url(): string {
		$key = $this->is_sandbox_mode() ? self::SANDBOX_API_URL : self::API_URL;

		return rtrim( $this->get_string( $key ), '/' );
	}

	/**
	 * The configured authorize endpoint.
	 *
	 * Same production/sandbox selection as {@see self::api_url()}.
	 */
	public function auth_url(): string {
		$key = $this->is_sandbox_mode() ? self::SANDBOX_AUTH_URL : self::AUTH_URL;

		return rtrim( $this->get_string( $key ), '/' );
	}

	/**
	 * Whether the merchant explicitly opted into the InPost sandbox (staging) environment.
	 */
	public function is_sandbox_mode(): bool {
		return $this->get_bool( self::SANDBOX_MODE );
	}

	/**
	 * Whether the *effective* connection actually points at staging.
	 *
	 * True both when SANDBOX_MODE is on and when a merchant hand-entered a staging host into
	 * API_URL/AUTH_URL without flipping the toggle — the Status screen should reflect reality, not
	 * just the checkbox.
	 */
	public function is_sandbox_environment(): bool {
		if ( $this->is_sandbox_mode() ) {
			return true;
		}

		$host = (string) wp_parse_url( $this->api_url(), PHP_URL_HOST );

		return str_starts_with( $host, 'stage-' );
	}

	/**
	 * OAuth2 base, i.e. the authorize URL minus its trailing /authorize.
	 *
	 * Token and userinfo are derived from this, exactly as both source modules do.
	 */
	public function oauth_base_url(): string {
		return (string) preg_replace( '#/authorize/?$#', '', $this->auth_url() );
	}

	/**
	 * Token endpoint.
	 */
	public function token_url(): string {
		return $this->oauth_base_url() . '/token';
	}

	/**
	 * Organizations endpoint.
	 *
	 * The organizations resource sits at the API host root, NOT under /inpsa/v1 — so the configured
	 * base has its /inpsa suffix stripped. An explicit override wins when set.
	 */
	public function organizations_url(): string {
		$explicit = $this->get_string( self::ORGS_ENDPOINT );
		if ( '' !== $explicit ) {
			return rtrim( $explicit, '/' );
		}

		return (string) preg_replace( '#/inpsa/?$#', '', $this->api_url() ) . '/organizations';
	}

	/**
	 * The selected organization id, or '' when unset or explicitly disabled.
	 */
	public function organization_id(): string {
		$value = $this->get_string( self::ORGANIZATION_ID );

		return self::DISABLED_SENTINEL === $value ? '' : $value;
	}

	/**
	 * Whether the merchant explicitly switched the integration off.
	 */
	public function is_disabled(): bool {
		return self::DISABLED_SENTINEL === $this->get_string( self::ORGANIZATION_ID );
	}

	/**
	 * Whether there is enough configuration to attempt an API call.
	 */
	public function is_configured(): bool {
		return '' !== $this->client_id()
			&& '' !== $this->client_secret()
			&& '' !== $this->api_url()
			&& '' !== $this->organization_id();
	}

	/**
	 * The language sent to the API.
	 *
	 * The ONLY place a language is decided. No service defaults a $language parameter internally —
	 * that is how Magento's `string $language = 'pl'` on every method turned into a hardcoded
	 * language that cannot be changed without touching 30 files.
	 */
	public function api_language(): string {
		$language  = $this->get_string( self::LANGUAGE, 'pl' );
		$supported = $this->supported_api_languages();

		return in_array( $language, $supported, true ) ? $language : ( $supported[0] ?? 'pl' );
	}

	/**
	 * Languages the API will accept.
	 *
	 * The spec's Accept-Language enum is pl|en|ua, but only Polish is accepted today. Flipping this
	 * filter is the entire change required when that stops being true.
	 *
	 * @return string[]
	 */
	public function supported_api_languages(): array {
		$languages = (array) apply_filters( 'inpost_vh_supported_api_languages', array( 'pl' ) );

		$languages = array_values( array_filter( array_map( 'strval', $languages ) ) );

		return array() === $languages ? array( 'pl' ) : $languages;
	}

	/**
	 * Whether the mock-bypass test mode is on.
	 */
	public function is_test_mode(): bool {
		return $this->get_bool( self::TEST_MODE );
	}

	/**
	 * Email ids suppressed for marketplace orders.
	 *
	 * @return string[]
	 */
	public function disabled_email_ids(): array {
		$ids = $this->get_array( self::DISABLED_EMAIL_IDS );

		return array_values( array_filter( array_map( 'strval', $ids ) ) );
	}

	/**
	 * Product-field mapping (the 12 global mappings).
	 *
	 * @return array<string, string>
	 */
	public function field_map(): array {
		$stored = get_option( self::FIELD_MAP_OPTION, array() );

		return is_array( $stored ) ? array_map( 'strval', $stored ) : array();
	}

	/**
	 * The canonical offer fields that can be mapped to a product data source.
	 *
	 * Kept as one list so the settings screen, the sanitizer and the creation service cannot disagree about
	 * which fields exist — the failure mode being a screen that offers a mapping nothing ever reads.
	 *
	 * @return array<string, string> field key => label.
	 */
	public static function mappable_fields(): array {
		return array(
			'name'        => __( 'Nazwa', 'inpost-vonhalsky' ),
			'description' => __( 'Opis', 'inpost-vonhalsky' ),
			'brand'       => __( 'Marka', 'inpost-vonhalsky' ),
			'model'       => __( 'Model', 'inpost-vonhalsky' ),
			'super_model' => __( 'Super model', 'inpost-vonhalsky' ),
			'sku'         => __( 'SKU', 'inpost-vonhalsky' ),
			'ean'         => __( 'EAN', 'inpost-vonhalsky' ),
			'mpn'         => __( 'Numer producenta', 'inpost-vonhalsky' ),
			'width'       => __( 'Szerokość', 'inpost-vonhalsky' ),
			'height'      => __( 'Wysokość', 'inpost-vonhalsky' ),
			'length'      => __( 'Długość', 'inpost-vonhalsky' ),
			'weight'      => __( 'Waga', 'inpost-vonhalsky' ),
		);
	}

	/**
	 * The product data source mapped to one offer field.
	 *
	 * @param string $field Field key from mappable_fields().
	 *
	 * @return string A ShopAttributeProvider key, or '' when unmapped.
	 */
	public function field_source( string $field ): string {
		$map = $this->field_map();

		return isset( $map[ $field ] ) ? trim( (string) $map[ $field ] ) : '';
	}

	/**
	 * Store the product-field mapping.
	 *
	 * @param array<string, string> $map field key => source key.
	 */
	public function save_field_map( array $map ): void {
		$allowed = array_keys( self::mappable_fields() );
		$clean   = array();

		foreach ( $map as $field => $source ) {
			$field = (string) $field;

			if ( ! in_array( $field, $allowed, true ) ) {
				continue;
			}

			$source = trim( (string) $source );

			if ( '' !== $source ) {
				$clean[ $field ] = $source;
			}
		}

		update_option( self::FIELD_MAP_OPTION, $clean, false );
	}
}
