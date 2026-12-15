<?php
/**
 * PHPUnit bootstrap for the Tier-1 suite.
 *
 * Deliberately framework-free, in the same spirit as tests/pure-tests.php: this plugin has no WordPress
 * test scaffolding (wordpress-develop, WP_UnitTestCase) wired up, so every WordPress/WooCommerce/Action
 * Scheduler function the classes under test call is stubbed here to the minimum behaviour they need. Test
 * doubles that need call-recording or seedable state (the $wpdb double, the Action Scheduler double) live
 * in tests/Support/ instead of as globals, so individual tests can reset them per case.
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

require __DIR__ . '/../vendor/autoload.php';

define( 'ABSPATH', '/tmp/' );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'DAY_IN_SECONDS', 86400 );
define( 'INPOST_VH_VERSION', '1.0.0-test' );
define( 'ARRAY_A', 'ARRAY_A' );

// ----------------------------------------------------------------------- i18n / formatting

function __( $text, $domain = null ) { return $text; }
function _n( $single, $plural, $number, $domain = null ) { return 1 === $number ? $single : $plural; }
function _x( $text, $context, $domain = null ) { return $text; }
function esc_html__( $text, $domain = null ) { return $text; }
function wp_json_encode( $value, $flags = 0 ) { return json_encode( $value, $flags ); }
function is_email( $email ) { return false !== filter_var( $email, FILTER_VALIDATE_EMAIL ) ? $email : false; }
function absint( $value ) { return abs( (int) $value ); }

// ----------------------------------------------------------------------- content helpers

function strip_shortcodes( $content ) { return (string) preg_replace( '/\[[^\]]*\]/', '', (string) $content ); }
function wp_strip_all_tags( $text, $break_line = false ) {
	$text = (string) preg_replace( '/<(script|style)[^>]*>.*?<\/\1>/si', '', (string) $text );
	if ( $break_line ) {
		$text = (string) preg_replace( '/<[^>]*>/', "\n", $text );
	}
	return trim( strip_tags( $text ) );
}

function get_woocommerce_currency() { return 'PLN'; }

// ----------------------------------------------------------------------- options store

// A tiny in-memory options table. Tests reset it in setUp() by assigning $GLOBALS['inpost_vh_test_options'] = [].
$GLOBALS['inpost_vh_test_options'] = array();

function get_option( $name, $default = false ) {
	return array_key_exists( $name, $GLOBALS['inpost_vh_test_options'] ) ? $GLOBALS['inpost_vh_test_options'][ $name ] : $default;
}
function update_option( $name, $value, $autoload = null ) {
	$GLOBALS['inpost_vh_test_options'][ $name ] = $value;
	return true;
}
function delete_option( $name ) {
	unset( $GLOBALS['inpost_vh_test_options'][ $name ] );
	return true;
}

// In-memory transients; tests reset them with $GLOBALS['inpost_vh_test_transients'] = [].
$GLOBALS['inpost_vh_test_transients'] = array();

function get_transient( $name ) {
	return $GLOBALS['inpost_vh_test_transients'][ $name ] ?? false;
}
function set_transient( $name, $value, $expiration = 0 ) {
	$GLOBALS['inpost_vh_test_transients'][ $name ] = $value;
	return true;
}

// Like WordPress, the site timezone comes from the timezone_string option (here: UTC when unset).
function wp_timezone() {
	$timezone = (string) get_option( 'timezone_string', '' );
	return new DateTimeZone( '' !== $timezone ? $timezone : 'UTC' );
}
// ----------------------------------------------------------------------- attachments / WC_Product

require __DIR__ . '/Support/WC_Product.php';

// Tests seed $GLOBALS['inpost_vh_test_attachments'] = [ id => [ 'url' => ..., 'file' => ... ] ].
$GLOBALS['inpost_vh_test_attachments'] = array();

function wp_get_attachment_url( $id ) { return $GLOBALS['inpost_vh_test_attachments'][ $id ]['url'] ?? false; }
function get_attached_file( $id ) { return $GLOBALS['inpost_vh_test_attachments'][ $id ]['file'] ?? false; }
function wp_parse_url( $url, $component = -1 ) { return parse_url( $url, $component ); }

// ----------------------------------------------------------------------- sanitizers

function esc_url_raw( $url, $protocols = null ) {
	$scheme = parse_url( (string) $url, PHP_URL_SCHEME );
	return ( null !== $protocols && ! in_array( $scheme, $protocols, true ) ) ? '' : (string) $url;
}
function sanitize_text_field( $text ) { return trim( strip_tags( (string) $text ) ); }
function sanitize_textarea_field( $text ) { return trim( strip_tags( (string) $text ) ); }
function sanitize_email( $email ) { return trim( (string) $email ); }
function sanitize_key( $key ) { return strtolower( (string) preg_replace( '/[^a-zA-Z0-9_\-]/', '', (string) $key ) ); }
function wp_http_validate_url( $url ) { return false !== filter_var( $url, FILTER_VALIDATE_URL ); }

// add_settings_error() calls are recorded; tests reset with $GLOBALS['inpost_vh_test_settings_errors'] = [].
$GLOBALS['inpost_vh_test_settings_errors'] = array();

function add_settings_error( $setting, $code, $message, $type = 'error' ) {
	$GLOBALS['inpost_vh_test_settings_errors'][] = compact( 'setting', 'code', 'message', 'type' );
}

// ----------------------------------------------------------------------- hooks

// No filters are registered in the Tier-1 suite, so every filter is a passthrough.
function apply_filters( $tag, $value, ...$args ) { return $value; }

// ----------------------------------------------------------------------- Action Scheduler
//
// Delegates to Inpost\VonHalsky\Tests\Support\ActionSchedulerFake so each test can seed existing
// recurring actions and assert on schedule/unschedule calls without a real Action Scheduler queue.

use Inpost\VonHalsky\Tests\Support\ActionSchedulerFake;

function as_has_scheduled_action( $hook, $args = array(), $group = '' ) {
	return ActionSchedulerFake::instance()->has_scheduled( $hook, (array) $args, $group );
}
function as_schedule_recurring_action( $timestamp, $interval, $hook, $args = array(), $group = '', $unique = false, $priority = 10 ) {
	return ActionSchedulerFake::instance()->schedule_recurring( $hook, (array) $args, (int) $interval, $group, (int) $timestamp );
}
function as_schedule_cron_action( $timestamp, $schedule, $hook, $args = array(), $group = '', $unique = false, $priority = 10 ) {
	return ActionSchedulerFake::instance()->schedule_cron( $hook, (array) $args, (string) $schedule, $group, (int) $timestamp );
}
function as_schedule_single_action( $timestamp, $hook, $args = array(), $group = '' ) {
	return ActionSchedulerFake::instance()->schedule_single( $hook, (array) $args, $group );
}
function as_enqueue_async_action( $hook, $args = array(), $group = '' ) {
	return ActionSchedulerFake::instance()->enqueue_async( $hook, (array) $args, $group );
}
function as_unschedule_all_actions( $hook, $args = array(), $group = '' ) {
	ActionSchedulerFake::instance()->unschedule_all( $hook, (array) $args, $group );
}
function as_next_scheduled_action( $hook, $args = array(), $group = '' ) {
	return ActionSchedulerFake::instance()->next_scheduled( $hook, (array) $args, $group );
}
function as_get_scheduled_actions( $query_args, $return_format = 'OBJECT' ) {
	return ActionSchedulerFake::instance()->query( (array) $query_args );
}

class WP_Error {
	private string $code;
	private string $message;

	public function __construct( string $code = '', string $message = '' ) {
		$this->code    = $code;
		$this->message = $message;
	}

	public function get_error_code(): string { return $this->code; }
	public function get_error_message(): string { return $this->message; }
}

class ActionScheduler_Store {
	const STATUS_PENDING = 'pending';
	const STATUS_RUNNING = 'in-progress';

	public static function instance(): self {
		return new self();
	}

	public function query_actions( $args, $type = 'select' ) {
		return count( ActionSchedulerFake::instance()->query( (array) $args ) );
	}
}
