<?php
/**
 * Table names and DDL.
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Db;

defined( 'ABSPATH' ) || exit;

/**
 * The plugin's 21 custom tables.
 *
 * Table names follow the Magento module so operational knowledge transfers, but columns are renamed
 * where the Magento name was wrong or meaningless in WordPress:
 *
 *   magento_order_id       -> wc_order_id
 *   magento_category_id    -> term_id            (a product_cat term)
 *   magento_attribute_code -> shop_attribute_key
 *   offer_attributes.category_mapping_id -> inpost_category_id  (it stores a UUID, not an FK)
 *
 * Two conventions that matter:
 *
 *  1. NO foreign keys. dbDelta cannot express them, and under HPOS the order-table targets are not
 *     stable. Referential integrity lives in Db\Integrity plus deletion hooks.
 *
 *  2. NO MySQL time defaults (no DEFAULT CURRENT_TIMESTAMP, no ON UPDATE). Every timestamp is
 *     written by PHP via Query::now() (gmdate). Two reasons: dbDelta re-ALTERs timestamp defaults on
 *     some MySQL/MariaDB versions, producing an endless "schema changed" loop; and orphan detection
 *     compares a stored synced_at against a run's started_at, so a MySQL-server-timezone value
 *     compared against a PHP UTC value would deactivate the entire catalogue on any clock skew.
 *     That exact bug exists in the Magento module (Zend_Db_Expr('NOW()') vs a PHP DateTime).
 */
final class Schema {

	// Logical table keys. Always go through self::table().
	public const OFFER                = 'offer';
	public const OFFER_PRODUCT        = 'offer_product';
	public const OFFER_ATTRIBUTES     = 'offer_attributes';
	public const OFFER_STOCK          = 'offer_stock';
	public const OFFER_PRICE          = 'offer_price';
	public const OFFER_MANUFACTURER   = 'offer_manufacturer';
	public const OFFER_GPSR           = 'offer_gpsr';
	public const OFFER_MANUAL         = 'offer_manual';
	public const OFFER_EVENT          = 'offer_event';
	public const ORDER                = 'order';
	public const ORDER_LINES          = 'order_lines';
	public const ORDER_EVENT          = 'order_event';
	public const CATEGORY_MAPPING     = 'category_mapping';
	public const CATEGORY_LINK        = 'category_link';
	public const ATTRIBUTE            = 'attribute';
	public const CATEGORY_ATTRIBUTE   = 'category_attribute';
	public const ATTRIBUTE_DICTIONARY = 'attribute_dictionary';
	public const ATTRIBUTE_VALUE_MAP  = 'attribute_value_map';
	public const PRODUCT_HINT_CACHE   = 'product_hint_cache';
	public const ORGANIZATION         = 'organization';
	public const OAUTH_STATE          = 'oauth_state';
	public const SYNC_CURSOR          = 'sync_cursor';
	public const SYNC_RUN             = 'sync_run';

	/**
	 * Option holding the installed schema version.
	 */
	public const VERSION_OPTION = 'inpost_vh_db_version';

	/**
	 * All logical table keys.
	 *
	 * @return string[]
	 */
	public static function all(): array {
		return array(
			self::OFFER,
			self::OFFER_PRODUCT,
			self::OFFER_ATTRIBUTES,
			self::OFFER_STOCK,
			self::OFFER_PRICE,
			self::OFFER_MANUFACTURER,
			self::OFFER_GPSR,
			self::OFFER_MANUAL,
			self::OFFER_EVENT,
			self::ORDER,
			self::ORDER_LINES,
			self::ORDER_EVENT,
			self::CATEGORY_MAPPING,
			self::CATEGORY_LINK,
			self::ATTRIBUTE,
			self::CATEGORY_ATTRIBUTE,
			self::ATTRIBUTE_DICTIONARY,
			self::ATTRIBUTE_VALUE_MAP,
			self::PRODUCT_HINT_CACHE,
			self::ORGANIZATION,
			self::OAUTH_STATE,
			self::SYNC_CURSOR,
			self::SYNC_RUN,
		);
	}

	/**
	 * Fully-qualified, prefixed table name.
	 *
	 * The only sanctioned way to name a table. Repositories pass the result to $wpdb->prepare() as an
	 * %i identifier placeholder, so provenance must be verifiable at a glance.
	 *
	 * @param string $key One of the class constants.
	 *
	 * @throws \InvalidArgumentException On an unknown key.
	 */
	public static function table( string $key ): string {
		global $wpdb;

		if ( ! in_array( $key, self::all(), true ) ) {
			throw new \InvalidArgumentException( sprintf( 'Unknown InPost table key "%s".', $key ) );
		}

		return $wpdb->prefix . 'inpost_' . $key;
	}

	/**
	 * Create or update every table.
	 *
	 * Must be idempotent and re-runnable: it is called on activation, on upgrade, and by the
	 * integration test that runs it three times and then asserts pending_diff() is empty.
	 *
	 * @return string[] dbDelta's report of what it changed.
	 */
	public static function install(): array {
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$results = array();
		foreach ( self::statements() as $sql ) {
			$results[] = dbDelta( $sql );
		}

		update_option( self::VERSION_OPTION, INPOST_VH_DB_VERSION, false );

		return array_merge( ...array_map( 'array_values', $results ) );
	}

	/**
	 * What dbDelta would still change. Empty array means the schema is settled.
	 *
	 * @return string[]
	 */
	public static function pending_diff(): array {
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$pending = array();
		foreach ( self::statements() as $sql ) {
			$result = dbDelta( $sql, false ); // false = dry run.
			if ( array() !== $result ) {
				$pending = array_merge( $pending, array_values( $result ) );
			}
		}

		return $pending;
	}

	/**
	 * Which of our tables are missing.
	 *
	 * @return string[] Logical keys.
	 */
	public static function missing_tables(): array {
		global $wpdb;

		$missing = array();
		foreach ( self::all() as $key ) {
			$table = self::table( $key );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- schema probe, no core API exists.
			$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );
			if ( $found !== $table ) {
				$missing[] = $key;
			}
		}

		return $missing;
	}

	/**
	 * Drop every table. Only ever called from the uninstaller, behind an explicit opt-in.
	 */
	public static function drop_all(): void {
		global $wpdb;

		foreach ( self::all() as $key ) {
			$table = self::table( $key );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- the uninstaller has to drop its own tables.
			$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $table ) );
		}

		delete_option( self::VERSION_OPTION );
	}

	/**
	 * All CREATE TABLE statements, dbDelta-formatted.
	 *
	 * The dbDelta() helper is fussy in ways that are easy to get wrong and produce a schema that "changes" on
	 * every request: one field per line, two spaces after PRIMARY KEY, KEY not INDEX, every key
	 * named, lowercase types.
	 *
	 * @return string[]
	 */
	public static function statements(): array {
		global $wpdb;

		$charset = $wpdb->get_charset_collate();

		$t = array();
		foreach ( self::all() as $key ) {
			$t[ $key ] = self::table( $key );
		}

		$sql = array();

		/*
		 * ------------------------------------------------------------------ offers
		 */
		$sql[] = "CREATE TABLE {$t[ self::OFFER ]} (
  entity_id bigint(20) unsigned NOT NULL auto_increment,
  inpost_offer_id varchar(64) default NULL,
  organization_id varchar(64) NOT NULL default '',
  store_id smallint(5) unsigned NOT NULL default 0,
  product_id bigint(20) unsigned NOT NULL default 0,
  status varchar(32) NOT NULL default 'DRAFT',
  external_id varchar(191) default NULL,
  is_draft tinyint(1) unsigned NOT NULL default 1,
  language varchar(5) NOT NULL default 'pl',
  inpost_category_id varchar(64) default NULL,
  shipping_time int(10) unsigned default NULL,
  affiliation_product_url text,
  post_sale_return_policy text,
  post_sale_complaint_policy text,
  inpost_validation longtext,
  inpost_validation_status varchar(20) NOT NULL default 'pending',
  inpost_rejection_reasons longtext,
  last_api_error text,
  require_api_sync tinyint(1) unsigned NOT NULL default 0,
  product_removed tinyint(1) unsigned NOT NULL default 0,
  inpost_command_id varchar(64) default NULL,
  command_status varchar(20) default NULL,
  command_retry_count smallint(5) unsigned NOT NULL default 0,
  last_api_sync_at datetime default NULL,
  synced_at datetime default NULL,
  created_at datetime default NULL,
  updated_at datetime default NULL,
  PRIMARY KEY  (entity_id),
  UNIQUE KEY uq_inpost_offer_id (inpost_offer_id),
  KEY idx_organization_id (organization_id),
  KEY idx_external_id (external_id),
  KEY idx_status (status),
  KEY idx_require_api_sync (require_api_sync),
  KEY idx_product_removed (product_removed),
  KEY idx_is_draft (is_draft),
  KEY idx_store_id (store_id),
  KEY idx_product_id (product_id),
  KEY idx_inpost_category_id (inpost_category_id),
  KEY idx_validation_status (inpost_validation_status),
  KEY idx_command_status (command_status),
  KEY idx_poll (command_status,is_draft,updated_at),
  KEY idx_resync (require_api_sync,is_draft,updated_at),
  KEY idx_stale (is_draft,synced_at)
) {$charset};";

		$sql[] = "CREATE TABLE {$t[ self::OFFER_PRODUCT ]} (
  entity_id bigint(20) unsigned NOT NULL auto_increment,
  offer_id bigint(20) unsigned NOT NULL,
  product_id bigint(20) unsigned NOT NULL default 0,
  name varchar(255) default NULL,
  description longtext,
  brand varchar(255) default NULL,
  model varchar(100) default NULL,
  sku varchar(191) default NULL,
  ean varchar(64) default NULL,
  super_model varchar(100) default NULL,
  manufacturer_product_number varchar(100) default NULL,
  dimension_width int(10) unsigned default NULL,
  dimension_height int(10) unsigned default NULL,
  dimension_length int(10) unsigned default NULL,
  dimension_weight int(10) unsigned default NULL,
  category_mapping_id bigint(20) unsigned default NULL,
  created_at datetime default NULL,
  updated_at datetime default NULL,
  PRIMARY KEY  (entity_id),
  UNIQUE KEY uq_offer_id (offer_id),
  KEY idx_product_id (product_id),
  KEY idx_category_mapping_id (category_mapping_id),
  KEY idx_sku (sku),
  KEY idx_ean (ean)
) {$charset};";

		/*
		 * category_mapping_id here holds an InPost category UUID, not an FK. The Magento column name
		 * is a lie; renamed to inpost_category_id.
		 */
		$sql[] = "CREATE TABLE {$t[ self::OFFER_ATTRIBUTES ]} (
  entity_id bigint(20) unsigned NOT NULL auto_increment,
  offer_product_id bigint(20) unsigned NOT NULL,
  inpost_category_id varchar(64) NOT NULL default '',
  inpost_attribute_id varchar(64) NOT NULL default '',
  attribute_id bigint(20) unsigned default NULL,
  attribute_values longtext,
  value_source varchar(10) NOT NULL default 'product',
  lang varchar(10) NOT NULL default 'pl',
  created_at datetime default NULL,
  updated_at datetime default NULL,
  PRIMARY KEY  (entity_id),
  UNIQUE KEY uq_offer_attr (offer_product_id,inpost_category_id,inpost_attribute_id),
  KEY idx_offer_product_id (offer_product_id),
  KEY idx_inpost_category_id (inpost_category_id),
  KEY idx_inpost_attribute_id (inpost_attribute_id),
  KEY idx_attribute_id (attribute_id)
) {$charset};";

		$sql[] = "CREATE TABLE {$t[ self::OFFER_STOCK ]} (
  entity_id bigint(20) unsigned NOT NULL auto_increment,
  offer_id bigint(20) unsigned NOT NULL,
  quantity int(11) NOT NULL default 0,
  unit varchar(50) NOT NULL default 'UNIT',
  updated_at datetime default NULL,
  PRIMARY KEY  (entity_id),
  UNIQUE KEY uq_offer_id (offer_id)
) {$charset};";

		$sql[] = "CREATE TABLE {$t[ self::OFFER_PRICE ]} (
  entity_id bigint(20) unsigned NOT NULL auto_increment,
  offer_id bigint(20) unsigned NOT NULL,
  gross_price_amount decimal(12,4) NOT NULL default 0.0000,
  gross_price_currency varchar(3) NOT NULL default 'PLN',
  tax_rate_info varchar(20) default NULL,
  price_mode varchar(10) NOT NULL default 'auto',
  manual_price decimal(12,4) default NULL,
  shop_price decimal(12,4) default NULL,
  updated_at datetime default NULL,
  PRIMARY KEY  (entity_id),
  UNIQUE KEY uq_offer_id (offer_id)
) {$charset};";

		$sql[] = "CREATE TABLE {$t[ self::OFFER_MANUFACTURER ]} (
  entity_id bigint(20) unsigned NOT NULL auto_increment,
  offer_id bigint(20) unsigned NOT NULL,
  name varchar(255) default NULL,
  address_street varchar(255) default NULL,
  address_building_number varchar(50) default NULL,
  address_apartment_number varchar(50) default NULL,
  address_city varchar(255) default NULL,
  address_postal_code varchar(20) default NULL,
  address_country_code varchar(2) default NULL,
  phone varchar(50) default NULL,
  email varchar(255) default NULL,
  website varchar(255) default NULL,
  updated_at datetime default NULL,
  PRIMARY KEY  (entity_id),
  UNIQUE KEY uq_offer_id (offer_id)
) {$charset};";

		$sql[] = "CREATE TABLE {$t[ self::OFFER_GPSR ]} (
  entity_id bigint(20) unsigned NOT NULL auto_increment,
  offer_id bigint(20) unsigned NOT NULL,
  batch_number varchar(500) default NULL,
  ce_marking tinyint(1) unsigned NOT NULL default 0,
  safety_information text,
  does_not_require_info tinyint(1) unsigned NOT NULL default 0,
  updated_at datetime default NULL,
  PRIMARY KEY  (entity_id),
  UNIQUE KEY uq_offer_id (offer_id)
) {$charset};";

		$sql[] = "CREATE TABLE {$t[ self::OFFER_MANUAL ]} (
  entity_id bigint(20) unsigned NOT NULL auto_increment,
  offer_id bigint(20) unsigned NOT NULL,
  title varchar(255) default NULL,
  url text,
  sort_order int(10) unsigned NOT NULL default 0,
  PRIMARY KEY  (entity_id),
  KEY idx_offer_id (offer_id)
) {$charset};";

		/*
		 * inpost_offer_event_id is the dedup key. Inserts use INSERT ... ON DUPLICATE KEY UPDATE and
		 * read rows_affected, so this UNIQUE is load-bearing, not decorative.
		 */
		$sql[] = "CREATE TABLE {$t[ self::OFFER_EVENT ]} (
  entity_id bigint(20) unsigned NOT NULL auto_increment,
  inpost_offer_event_id varchar(64) NOT NULL,
  offer_event_type varchar(32) NOT NULL default '',
  occured_at datetime default NULL,
  inpost_offer_id varchar(64) NOT NULL default '',
  external_offer_id varchar(191) default NULL,
  language varchar(5) NOT NULL default 'pl',
  created_at datetime default NULL,
  PRIMARY KEY  (entity_id),
  UNIQUE KEY uq_offer_event_id (inpost_offer_event_id),
  KEY idx_inpost_offer_id (inpost_offer_id),
  KEY idx_event_type (offer_event_type),
  KEY idx_occured_at (occured_at)
) {$charset};";

		/*
		 * ------------------------------------------------------------------ orders
		 *
		 * order_data is LONGTEXT and holds the RAW API payload, not a normalised array. Magento
		 * stores the normalised form, which means a normaliser bug destroys the evidence you need to
		 * diagnose it. TEXT would silently truncate a 30-line order under a non-strict sql_mode.
		 *
		 * wc_order_id is written only by InpostOrderRepository::link_wc_order(), never by the sync
		 * upsert. That is the structural guarantee that a re-sync cannot orphan a conversion.
		 */
		$sql[] = "CREATE TABLE {$t[ self::ORDER ]} (
  entity_id bigint(20) unsigned NOT NULL auto_increment,
  inpost_order_id varchar(64) NOT NULL,
  organization_id varchar(64) NOT NULL default '',
  status varchar(50) NOT NULL default '',
  language varchar(5) NOT NULL default 'pl',
  buyer_email varchar(255) default NULL,
  buyer_name varchar(255) default NULL,
  total_amount decimal(12,4) NOT NULL default 0.0000,
  total_currency varchar(3) NOT NULL default 'PLN',
  items_count int(10) unsigned NOT NULL default 0,
  order_data longtext,
  wc_order_id bigint(20) unsigned default NULL,
  conversion_state varchar(16) default NULL,
  conversion_started_at datetime default NULL,
  conversion_error text,
  synced_at datetime default NULL,
  created_at datetime default NULL,
  updated_at datetime default NULL,
  PRIMARY KEY  (entity_id),
  UNIQUE KEY uq_inpost_order_id (inpost_order_id),
  KEY idx_status (status),
  KEY idx_wc_order_id (wc_order_id),
  KEY idx_organization_id (organization_id),
  KEY idx_buyer_email (buyer_email),
  KEY idx_pending_conversion (status,wc_order_id)
) {$charset};";

		$sql[] = "CREATE TABLE {$t[ self::ORDER_LINES ]} (
  entity_id bigint(20) unsigned NOT NULL auto_increment,
  order_item_id bigint(20) unsigned NOT NULL,
  inpost_offer_id varchar(64) NOT NULL default '',
  inpost_order_id varchar(64) NOT NULL default '',
  quantity int(11) NOT NULL default 0,
  price decimal(12,4) NOT NULL default 0.0000,
  created_at datetime default NULL,
  PRIMARY KEY  (entity_id),
  UNIQUE KEY uq_order_item_id (order_item_id),
  KEY idx_inpost_offer_id (inpost_offer_id),
  KEY idx_inpost_order_id (inpost_order_id)
) {$charset};";

		/*
		 * Append-only audit log, unique on the event UUID alone.
		 *
		 * Magento refuses to insert when no row exists for the order, which throws away precisely the
		 * events you need to diagnose "why didn't this order arrive". History is also preserved,
		 * which its update-in-place row destroys.
		 */
		$sql[] = "CREATE TABLE {$t[ self::ORDER_EVENT ]} (
  entity_id bigint(20) unsigned NOT NULL auto_increment,
  inpost_order_event_id varchar(64) NOT NULL,
  order_event_type varchar(32) NOT NULL default '',
  occured_at datetime default NULL,
  inpost_order_id varchar(64) NOT NULL default '',
  wc_order_id bigint(20) unsigned default NULL,
  language varchar(5) NOT NULL default 'pl',
  created_at datetime default NULL,
  PRIMARY KEY  (entity_id),
  UNIQUE KEY uq_order_event_id (inpost_order_event_id),
  KEY idx_inpost_order_id (inpost_order_id),
  KEY idx_wc_order_id (wc_order_id),
  KEY idx_event_type (order_event_type),
  KEY idx_occured_at (occured_at)
) {$charset};";

		/*
		 * ------------------------------------------------------------------ catalogue
		 *
		 * idx_frontier backs CategoryFrontier::next(), whose NOT EXISTS query replaces Magento's
		 * per-candidate-row COUNT(*) loop.
		 */
		$sql[] = "CREATE TABLE {$t[ self::CATEGORY_MAPPING ]} (
  entity_id bigint(20) unsigned NOT NULL auto_increment,
  inpost_category_id varchar(64) NOT NULL,
  inpost_parent_id varchar(64) default NULL,
  name varchar(255) NOT NULL default '',
  description text,
  parent_id bigint(20) unsigned default NULL,
  level int(10) unsigned NOT NULL default 0,
  is_leaf tinyint(1) unsigned NOT NULL default 0,
  is_active tinyint(1) unsigned NOT NULL default 1,
  sort_order int(10) unsigned NOT NULL default 0,
  language varchar(5) NOT NULL default 'pl',
  created_at datetime default NULL,
  updated_at datetime default NULL,
  synced_at datetime default NULL,
  PRIMARY KEY  (entity_id),
  UNIQUE KEY uq_category_lang (inpost_category_id,language),
  KEY idx_inpost_parent_id (inpost_parent_id),
  KEY idx_parent_id (parent_id),
  KEY idx_level (level),
  KEY idx_is_leaf (is_leaf),
  KEY idx_is_active (is_active),
  KEY idx_language (language),
  KEY idx_active_level (is_active,level),
  KEY idx_active_leaf (is_active,is_leaf),
  KEY idx_frontier (language,level,is_leaf),
  KEY idx_synced_at (synced_at)
) {$charset};";

		/*
		 * term_id is a product_cat term. store_id is pinned to 0 (WordPress has no store views); the
		 * column and the UNIQUE triple are kept so a future WPML/multisite pass has somewhere to go.
		 */
		$sql[] = "CREATE TABLE {$t[ self::CATEGORY_LINK ]} (
  link_id bigint(20) unsigned NOT NULL auto_increment,
  mapping_id bigint(20) unsigned NOT NULL,
  term_id bigint(20) unsigned NOT NULL,
  store_id smallint(5) unsigned NOT NULL default 0,
  created_at datetime default NULL,
  PRIMARY KEY  (link_id),
  UNIQUE KEY uq_mapping_term_store (mapping_id,term_id,store_id),
  KEY idx_mapping_id (mapping_id),
  KEY idx_term_id (term_id),
  KEY idx_store_id (store_id)
) {$charset};";

		$sql[] = "CREATE TABLE {$t[ self::ATTRIBUTE ]} (
  entity_id bigint(20) unsigned NOT NULL auto_increment,
  inpost_attribute_id varchar(64) NOT NULL,
  name varchar(255) NOT NULL default '',
  type varchar(64) default NULL,
  lang varchar(10) NOT NULL default 'pl',
  expected_value varchar(64) default NULL,
  description text,
  required tinyint(1) unsigned NOT NULL default 0,
  is_active tinyint(1) unsigned NOT NULL default 1,
  created_at datetime default NULL,
  updated_at datetime default NULL,
  synced_at datetime default NULL,
  PRIMARY KEY  (entity_id),
  UNIQUE KEY uq_attribute_lang (inpost_attribute_id,lang),
  KEY idx_type (type),
  KEY idx_lang (lang),
  KEY idx_is_active (is_active),
  KEY idx_synced_at (synced_at)
) {$charset};";

		/*
		 * inpost_attribute_id here is an INT FK to attribute.entity_id, not the UUID. That trap comes
		 * straight from the source schema; CategoryAttributeRepository always returns both under
		 * unambiguous names so no caller has to remember.
		 */
		$sql[] = "CREATE TABLE {$t[ self::CATEGORY_ATTRIBUTE ]} (
  entity_id bigint(20) unsigned NOT NULL auto_increment,
  inpost_category_id varchar(64) NOT NULL default '',
  category_mapping_id bigint(20) unsigned NOT NULL default 0,
  inpost_attribute_id bigint(20) unsigned NOT NULL,
  shop_attribute_key varchar(255) default NULL,
  required tinyint(1) unsigned NOT NULL default 0,
  is_active tinyint(1) unsigned NOT NULL default 1,
  created_at datetime default NULL,
  updated_at datetime default NULL,
  synced_at datetime default NULL,
  PRIMARY KEY  (entity_id),
  UNIQUE KEY uq_category_attribute (inpost_category_id,inpost_attribute_id),
  UNIQUE KEY uq_mapping_attribute (category_mapping_id,inpost_attribute_id),
  KEY idx_inpost_category_id (inpost_category_id),
  KEY idx_category_mapping_id (category_mapping_id),
  KEY idx_inpost_attribute_id (inpost_attribute_id),
  KEY idx_is_active (is_active),
  KEY idx_synced_at (synced_at)
) {$charset};";

		$sql[] = "CREATE TABLE {$t[ self::ATTRIBUTE_DICTIONARY ]} (
  entity_id bigint(20) unsigned NOT NULL auto_increment,
  attribute_entity_id bigint(20) unsigned NOT NULL,
  inpost_dictionary_option_id varchar(64) NOT NULL,
  lang varchar(10) NOT NULL default 'pl',
  value varchar(255) NOT NULL default '',
  active tinyint(1) unsigned NOT NULL default 1,
  created_at datetime default NULL,
  updated_at datetime default NULL,
  PRIMARY KEY  (entity_id),
  UNIQUE KEY uq_dictionary_option (attribute_entity_id,inpost_dictionary_option_id,lang),
  KEY idx_attribute_entity_id (attribute_entity_id),
  KEY idx_option_id (inpost_dictionary_option_id),
  KEY idx_lang (lang),
  KEY idx_value (value)
) {$charset};";

		/*
		 * The merchant's shop value -> dictionary option mapping (GOKINT-1138). Per InPost attribute, so it
		 * serves every category the attribute appears in. shop_value_key is DictionaryValueMatcher::normalize().
		 */
		$sql[] = "CREATE TABLE {$t[ self::ATTRIBUTE_VALUE_MAP ]} (
  entity_id bigint(20) unsigned NOT NULL auto_increment,
  attribute_entity_id bigint(20) unsigned NOT NULL,
  shop_value_key varchar(191) NOT NULL,
  shop_value varchar(255) NOT NULL default '',
  inpost_dictionary_option_id varchar(64) NOT NULL,
  created_at datetime default NULL,
  updated_at datetime default NULL,
  PRIMARY KEY  (entity_id),
  UNIQUE KEY uq_value_map (attribute_entity_id,shop_value_key),
  KEY idx_option_id (inpost_dictionary_option_id)
) {$charset};";

		/*
		 * Answers of the InPost hint endpoint (GOKINT-1144), hits and misses alike, so the same EAN or name is
		 * not asked again within the TTL. payload is NULL for a miss. cache_key = sha256(type|query|language).
		 */
		$sql[] = "CREATE TABLE {$t[ self::PRODUCT_HINT_CACHE ]} (
  entity_id bigint(20) unsigned NOT NULL auto_increment,
  cache_key char(64) NOT NULL,
  query_type varchar(10) NOT NULL default 'ean',
  query_value varchar(255) NOT NULL default '',
  language varchar(10) NOT NULL default 'pl',
  payload longtext,
  is_hit tinyint(1) unsigned NOT NULL default 0,
  expires_at datetime NOT NULL,
  created_at datetime default NULL,
  PRIMARY KEY  (entity_id),
  UNIQUE KEY uq_cache_key (cache_key),
  KEY idx_expires_at (expires_at)
) {$charset};";

		/*
		 * PK is the organization id itself, as in Magento — there is no useful surrogate.
		 */
		$sql[] = "CREATE TABLE {$t[ self::ORGANIZATION ]} (
  organization_id varchar(64) NOT NULL,
  name varchar(255) NOT NULL default '',
  type varchar(100) default NULL,
  status varchar(50) default NULL,
  is_active tinyint(1) unsigned NOT NULL default 1,
  cached_at datetime default NULL,
  created_at datetime default NULL,
  updated_at datetime default NULL,
  PRIMARY KEY  (organization_id),
  KEY idx_name (name),
  KEY idx_is_active (is_active),
  KEY idx_cached_at (cached_at)
) {$charset};";

		/*
		 * ------------------------------------------------------------------ plumbing
		 *
		 * PKCE state lives in a table, not a transient or the session: the OAuth callback is a REST
		 * route with no admin session, and a transient can be evicted by an object cache under
		 * pressure. Single-use, 600s TTL, expired rows swept on insert.
		 */
		$sql[] = "CREATE TABLE {$t[ self::OAUTH_STATE ]} (
  entity_id bigint(20) unsigned NOT NULL auto_increment,
  state varchar(128) NOT NULL,
  code_verifier varchar(255) NOT NULL default '',
  return_url text,
  user_id bigint(20) unsigned NOT NULL default 0,
  expires_at datetime default NULL,
  created_at datetime default NULL,
  PRIMARY KEY  (entity_id),
  UNIQUE KEY uq_state (state),
  KEY idx_expires_at (expires_at)
) {$charset};";

		/*
		 * Three watermarks, not one. This is what makes event pagination correct:
		 *
		 *   last_event_id     - CONFIRMED: we have processed everything newer than this.
		 *   pending_newest_id - the newest id seen when the current sweep started.
		 *   resume_until_id   - the oldest id written so far; non-NULL means mid-sweep.
		 *
		 * last_event_id only advances to pending_newest_id once the sweep actually reaches the old
		 * cursor. The PrestaShop port advances its single cursor unconditionally, including when the
		 * loop bailed on an iteration cap, which permanently drops every event in the un-walked gap.
		 */
		$sql[] = "CREATE TABLE {$t[ self::SYNC_CURSOR ]} (
  cursor_id bigint(20) unsigned NOT NULL auto_increment,
  cursor_key varchar(191) NOT NULL,
  stream varchar(32) NOT NULL default '',
  organization_id varchar(64) default NULL,
  language varchar(5) NOT NULL default 'pl',
  last_event_id varchar(64) default NULL,
  pending_newest_id varchar(64) default NULL,
  resume_until_id varchar(64) default NULL,
  state varchar(16) NOT NULL default 'idle',
  lease_until datetime default NULL,
  pages_last_run smallint(5) unsigned NOT NULL default 0,
  events_seen bigint(20) unsigned NOT NULL default 0,
  last_run_at datetime default NULL,
  last_success_at datetime default NULL,
  last_error text,
  PRIMARY KEY  (cursor_id),
  UNIQUE KEY uq_cursor_key (cursor_key),
  KEY idx_stream (stream)
) {$charset};";

		/*
		 * started_at is the persisted orphan cut-off — Magento's in-memory $syncStartTime. Persisting
		 * it is what lets a run spanning 40 async batches still deactivate against its ORIGINAL start
		 * time; without it, timestamp-based soft deletion is impossible asynchronously.
		 */
		$sql[] = "CREATE TABLE {$t[ self::SYNC_RUN ]} (
  run_id bigint(20) unsigned NOT NULL auto_increment,
  run_key varchar(191) NOT NULL default '',
  type varchar(64) NOT NULL default '',
  language varchar(5) default NULL,
  phase varchar(64) NOT NULL default '',
  current_level int(10) unsigned NOT NULL default 0,
  status varchar(16) NOT NULL default 'running',
  processed bigint(20) unsigned NOT NULL default 0,
  errors bigint(20) unsigned NOT NULL default 0,
  stats longtext,
  message text,
  started_at datetime default NULL,
  heartbeat_at datetime default NULL,
  finished_at datetime default NULL,
  PRIMARY KEY  (run_id),
  KEY idx_run_key (run_key),
  KEY idx_type_status (type,status),
  KEY idx_started_at (started_at)
) {$charset};";

		return $sql;
	}
}
