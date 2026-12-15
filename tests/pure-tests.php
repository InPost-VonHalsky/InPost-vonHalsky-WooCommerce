<?php
/**
 * Dependency-free assertions for the framework-free classes.
 *
 * Run with:  php tests/pure-tests.php
 *
 * Deliberately requires neither Composer, PHPUnit nor WordPress: the plugin is developed on a machine
 * with no host PHP, so the ability to execute *something* against a bare "php" binary in any container is
 * worth more than elegance. The classes covered here are the ones written to be framework-free precisely
 * so they could be tested like this — encryption, token parsing, log redaction, backoff, and the
 * organization payload shapes.
 *
 * These assertions have already earned their keep: they caught mask_token() disclosing a short secret in
 * full, which review had missed.
 *
 * The Tier-1 PHPUnit suite described in the plan supersedes this file; until it exists, this runs.
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

define( 'ABSPATH', '/tmp/' );
define( 'AUTH_KEY', 'unit-test-auth-key-aaaaaaaaaaaaaaaaaaaaaaaa' );
define( 'SECURE_AUTH_KEY', 'unit-test-secure-key-bbbbbbbbbbbbbbbbbbbb' );
define( 'AUTH_SALT', 'unit-test-salt-cccccccccccccccccccccccccc' );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'DAY_IN_SECONDS', 86400 );
define( 'INPOST_VH_VERSION', '1.0.0' );

// Minimal WordPress surface used by the classes under test.
function __( $t, $d = null ) { return $t; }
function _n( $s, $p, $n, $d = null ) { return 1 === $n ? $s : $p; }
function _x( $t, $c, $d = null ) { return $t; }
function esc_html__( $t, $d = null ) { return $t; }
function wp_json_encode( $v, $f = 0 ) { return json_encode( $v, $f ); }
function wp_parse_url( $u, $c = -1 ) { return -1 === $c ? parse_url( $u ) : parse_url( $u, $c ); }
function wp_parse_str( $s, &$r ) { parse_str( $s, $r ); }
function is_email( $e ) { return filter_var( $e, FILTER_VALIDATE_EMAIL ) ? $e : false; }

$root = __DIR__ . '/../src/';
require $root . 'Config/Secrets.php';
require $root . 'Auth/TokenSet.php';
require $root . 'Log/Sanitizer.php';
require $root . 'Api/RetryPolicy.php';
require $root . 'Support/ModelData.php';
require $root . 'Organization/OrganizationNormalizer.php';
require $root . 'Organization/OrganizationOptions.php';
require $root . 'Sync/CategoryTreeCollector.php';
require $root . 'Sync/AttributeNormalizer.php';
require $root . 'Offer/OfferStatus.php';
require $root . 'Offer/CommandDecision.php';
require $root . 'Offer/BulkResult.php';
require $root . 'Offer/Validation/Rules.php';
require $root . 'Events/CursorAdvance.php';
require $root . 'Events/EventNormalizer.php';
require $root . 'Db/Query.php';
require $root . 'Orders/OrderNormalizer.php';
require $root . 'Orders/OrderStatus.php';
require $root . 'Support/Health.php';
require $root . 'Support/SiteHealth.php';
require $root . 'Orders/OrderImporter.php';

use Inpost\VonHalsky\Api\RetryPolicy;
use Inpost\VonHalsky\Auth\TokenSet;
use Inpost\VonHalsky\Config\Secrets;
use Inpost\VonHalsky\Log\Sanitizer;
use Inpost\VonHalsky\Organization\OrganizationNormalizer;
use Inpost\VonHalsky\Organization\OrganizationOptions;
use Inpost\VonHalsky\Events\CursorAdvance;
use Inpost\VonHalsky\Events\EventNormalizer;
use Inpost\VonHalsky\Orders\OrderNormalizer;
use Inpost\VonHalsky\Orders\OrderStatus;
use Inpost\VonHalsky\Offer\BulkResult;
use Inpost\VonHalsky\Orders\OrderImporter;
use Inpost\VonHalsky\Offer\CommandDecision;
use Inpost\VonHalsky\Offer\Validation\Rules;
use Inpost\VonHalsky\Offer\OfferStatus;
use Inpost\VonHalsky\Sync\AttributeNormalizer;
use Inpost\VonHalsky\Sync\CategoryTreeCollector;
use Inpost\VonHalsky\Support\Health;
use Inpost\VonHalsky\Support\SiteHealth;

$pass = 0;
$fail = 0;

function check( string $label, $actual, $expected ): void {
	global $pass, $fail;
	$ok = $actual === $expected;
	if ( $ok ) {
		++$pass;
	} else {
		++$fail;
		printf(
			"  FAIL %s\n       expected: %s\n       actual:   %s\n",
			$label,
			var_export( $expected, true ),
			var_export( $actual, true )
		);
	}
}

function ok( string $label, bool $cond ): void {
	global $pass, $fail;
	if ( $cond ) { ++$pass; } else { ++$fail; printf( "  FAIL %s\n", $label ); }
}

echo "== Secrets ==\n";
ok( 'sodium available', Secrets::has_sodium() );
check( 'key source is salt-derived', Secrets::key_source(), 'salt' );

$plain  = 'super-secret-client-value-ąęść-😀';
$cipher = Secrets::encrypt( $plain );
ok( 'ciphertext is tagged', Secrets::is_encrypted( $cipher ) );
ok( 'ciphertext differs from plaintext', $cipher !== $plain );
check( 'round trip', Secrets::decrypt( $cipher ), $plain );
check( 'empty round trip', Secrets::decrypt( Secrets::encrypt( '' ) ), '' );
ok( 'fingerprint matches', Secrets::key_fingerprint_matches( $cipher ) );

// Two encryptions of the same value must differ (random nonce) but both decrypt.
$cipher2 = Secrets::encrypt( $plain );
ok( 'nonce randomised', $cipher !== $cipher2 );
check( 'second round trip', Secrets::decrypt( $cipher2 ), $plain );

// Tampering must be detected, not silently produce garbage.
$parts = explode( ':', $cipher );
$body  = $parts[4];
// Flip the first character to a definitely-different base64url character.
$first = $body[0];
$parts[4] = ( 'A' === $first ? 'B' : 'A' ) . substr( $body, 1 );
check( 'tampered ciphertext rejected', Secrets::decrypt( implode( ':', $parts ) ), null );
// Flipping a nonce byte must also fail closed.
$nparts = explode( ':', $cipher );
$nparts[2] = ( 'A' === $nparts[2][0] ? 'B' : 'A' ) . substr( $nparts[2], 1 );
check( 'tampered nonce rejected', Secrets::decrypt( implode( ':', $nparts ) ), null );
check( 'garbage rejected', Secrets::decrypt( 'inpvh1:xx:yy:zz:ww' ), null );
check( 'non-token returns null', Secrets::decrypt( 'not-a-token-at-all' ), null );

echo "== TokenSet ==\n";
$t = TokenSet::from_response( array( 'access_token' => 'abc', 'expires_in' => 540, 'refresh_token' => 'r1' ), 1000 );
ok( 'parsed', null !== $t );
check( 'expiry computed', $t->expires_at, 1540 );
ok( 'valid before skew', $t->is_valid( 1000 ) );
ok( 'invalid inside skew window', ! $t->is_valid( 1520 ) ); // 1540 - 30 = 1510
ok( 'has refresh token', $t->has_refresh_token() );

$no_expiry = TokenSet::from_response( array( 'access_token' => 'abc' ), 1000 );
check( 'missing expires_in falls back to 540', $no_expiry->expires_at, 1000 + TokenSet::DEFAULT_LIFETIME );

check( 'zero expires_in clamped', TokenSet::from_response( array( 'access_token' => 'a', 'expires_in' => 0 ), 1000 )->expires_at, 1540 );
check( 'negative expires_in clamped', TokenSet::from_response( array( 'access_token' => 'a', 'expires_in' => -5 ), 1000 )->expires_at, 1540 );
check( 'absurd expires_in clamped', TokenSet::from_response( array( 'access_token' => 'a', 'expires_in' => 99999999 ), 1000 )->expires_at, 1540 );
check( 'no access token -> null', TokenSet::from_response( array( 'expires_in' => 540 ) ), null );

$rotated = TokenSet::from_response( array( 'access_token' => 'new', 'expires_in' => 540 ), 1000 );
ok( 'refresh omitted means none', ! $rotated->has_refresh_token() );
check( 'carry forward preserves refresh', $rotated->with_refresh_token( 'r1' )->refresh_token, 'r1' );

echo "== Sanitizer ==\n";
check( 'short secret reveals nothing', Sanitizer::mask_token( 'abcdefghijklmnop' ), '***(16)' );
check( 'long token shows a prefix', Sanitizer::mask_token( str_repeat( 'a', 8 ) . str_repeat( 'b', 24 ) ), 'aaaaaaaa…(32)' );
ok( 'short secret is not disclosed', ! str_contains( Sanitizer::mask_token( 'r_secret' ), 'r_secret' ) );
check( 'empty token', Sanitizer::mask_token( '' ), '(none)' );
check( 'null token', Sanitizer::mask_token( null ), '(none)' );
check( 'email masked', Sanitizer::mask_pii( 'marcin@example.com' ), 'm*****@example.com' );
check( 'phone masked', Sanitizer::mask_pii( '+48123456789' ), '********6789' );
check( 'short value masked', Sanitizer::mask_pii( '123' ), '***' );
ok( 'body truncated', str_contains( Sanitizer::truncate( str_repeat( 'x', 6000 ) ), '[TRUNCATED 6000 bytes]' ) );
check( 'short body untouched', Sanitizer::truncate( 'hello' ), 'hello' );

$masked = Sanitizer::mask_context(
	array(
		'client_id'     => 'public-id',
		'client_secret' => 'very-secret-value',
		'access_token'  => 'tok_abcdefghijklmno',
		'buyer_email'   => 'buyer@example.com',
		'offer_id'      => 42,
		'nested'        => array( 'refresh_token' => 'r_secret', 'keep' => 'visible' ),
	)
);
ok( 'client_id not logged verbatim', 'public-id' !== $masked['client_id'] );
ok( 'client_secret not logged verbatim', ! str_contains( (string) $masked['client_secret'], 'very-secret-value' ) );
ok( 'access_token not disclosed', ! str_contains( (string) $masked['access_token'], 'abcdefghijklmno' ) );
ok( 'access_token reports its length', str_contains( (string) $masked['access_token'], '(19)' ) );
check( 'buyer email masked', $masked['buyer_email'], 'b****@example.com' );
check( 'plain value preserved', $masked['offer_id'], 42 );
ok( 'nested secret masked', ! str_contains( (string) $masked['nested']['refresh_token'], 'r_secret' ) );
check( 'nested plain preserved', $masked['nested']['keep'], 'visible' );

check(
	'url credentials redacted',
	Sanitizer::redact_url( 'https://x.test/cb?code=SECRET&state=ST&keep=1' ),
	'https://x.test/cb?code=%5Bredacted%5D&state=%5Bredacted%5D&keep=1'
);

echo "== RetryPolicy ==\n";
check( 'backoff 0', RetryPolicy::delay( 0 ), 1 );
check( 'backoff 3', RetryPolicy::delay( 3 ), 8 );
check( 'backoff capped', RetryPolicy::delay( 20 ), 60 );
check( 'retry-after wins', RetryPolicy::delay( 1, 45 ), 45 );
check( 'inline curve capped at 10', RetryPolicy::inline_delay( 9 ), 10 );

echo "== OrganizationNormalizer ==\n";
$org = array( 'id' => 'org-1', 'name' => 'Acme', 'status' => 'ACTIVE', 'type' => 'SELLER' );

check( 'shape 1: bare list', count( OrganizationNormalizer::normalize_list( array( $org, array( 'id' => 'org-2', 'name' => 'B' ) ) ) ), 2 );
check( 'shape 2: data envelope', count( OrganizationNormalizer::normalize_list( array( 'data' => array( $org ) ) ) ), 1 );
check( 'shape 3: organizations key', count( OrganizationNormalizer::normalize_list( array( 'organizations' => array( $org ) ) ) ), 1 );
check( 'shape 4: single object', count( OrganizationNormalizer::normalize_list( $org ) ), 1 );
// This is the one Magento silently drops.
check( 'shape 5: single wrapped in data', count( OrganizationNormalizer::normalize_list( array( 'data' => $org ) ) ), 1 );
check( 'shape 6: garbage', count( OrganizationNormalizer::normalize_list( array( 'unexpected' => true ) ) ), 0 );
check( 'empty list is empty, not garbage', count( OrganizationNormalizer::normalize_list( array( 'data' => array() ) ) ), 0 );

$one = OrganizationNormalizer::normalize_one( $org );
check( 'id extracted', $one['organization_id'], 'org-1' );
check( 'name extracted', $one['name'], 'Acme' );
ok( 'active status honoured', $one['is_active'] );
ok( 'inactive status honoured', ! OrganizationNormalizer::normalize_one( array( 'id' => 'x', 'status' => 'SUSPENDED' ) )['is_active'] );
ok( 'missing status defaults active', OrganizationNormalizer::normalize_one( array( 'id' => 'x' ) )['is_active'] );
ok( 'missing name gets a placeholder', '' !== OrganizationNormalizer::normalize_one( array( 'id' => 'x' ) )['name'] );
check( 'no id and no fallback -> null', OrganizationNormalizer::normalize_one( array( 'name' => 'x' ) ), null );
check( 'fallback id used', OrganizationNormalizer::normalize_one( array( 'name' => 'x' ), 'fb-1' )['organization_id'], 'fb-1' );
check( 'dedupes repeated ids', count( OrganizationNormalizer::normalize_list( array( $org, $org ) ) ), 1 );

// camelCase variant and an SDK-style container object.
check( 'organizationId key', OrganizationNormalizer::normalize_one( array( 'organizationId' => 'o9' ) )['organization_id'], 'o9' );
$model = new class { public $container = array( 'id' => 'from-container', 'name' => 'C' ); };
check( 'SDK container object unwrapped', OrganizationNormalizer::normalize_one( $model )['organization_id'], 'from-container' );


echo "== CategoryTreeCollector ==\n";

// A three-level tree, as /v1/categories?depth=3 returns it.
$tree = array(
	array(
		'id'       => 'root-1',
		'name'     => 'Elektronika',
		'leaf'     => false,
		'children' => array(
			array(
				'id'       => 'mid-1',
				'name'     => 'Telefony',
				'leaf'     => false,
				'children' => array(
					array( 'id' => 'leaf-1', 'name' => 'Smartfony', 'leaf' => true ),
					array( 'id' => 'leaf-2', 'name' => 'Klasyczne', 'leaf' => true ),
				),
			),
			array( 'id' => 'leaf-3', 'name' => 'Kable', 'leaf' => true ),
		),
	),
	array( 'id' => 'root-2', 'name' => 'Dom', 'leaf' => true ),
);

$r = CategoryTreeCollector::collect( $tree, 'pl' );
check( 'row count', count( $r['rows'] ), 6 );
check( 'max level', $r['max_level'], 2 );
check( 'leaf count', count( $r['leaves'] ), 4 );

$rows = $r['rows'];
check( 'root level is 0', $rows['root-1_pl']['level'], 0 );
check( 'root has no parent', $rows['root-1_pl']['inpost_parent_id'], null );
check( 'mid level is 1', $rows['mid-1_pl']['level'], 1 );
check( 'mid parent is root', $rows['mid-1_pl']['inpost_parent_id'], 'root-1' );
check( 'deep leaf level is 2', $rows['leaf-1_pl']['level'], 2 );
check( 'deep leaf parent', $rows['leaf-1_pl']['inpost_parent_id'], 'mid-1' );
check( 'branch not leaf', $rows['root-1_pl']['is_leaf'], 0 );
check( 'leaf is leaf', $rows['leaf-1_pl']['is_leaf'], 1 );
check( 'language stamped', $rows['leaf-1_pl']['language'], 'pl' );
check( 'name kept', $rows['mid-1_pl']['name'], 'Telefony' );
ok( 'leaves list holds the right ids', in_array( 'leaf-3', $r['leaves'], true ) && ! in_array( 'mid-1', $r['leaves'], true ) );

// Envelope unwrapping must not shift levels.
$enveloped = CategoryTreeCollector::collect( array( 'data' => $tree ), 'pl' );
check( 'envelope yields same rows', count( $enveloped['rows'] ), 6 );
check( 'envelope keeps root at level 0', $enveloped['rows']['root-1_pl']['level'], 0 );

// A node with children but no explicit flag is a branch; a childless node with no flag is a leaf.
$implicit = CategoryTreeCollector::collect(
	array( array( 'id' => 'a', 'name' => 'A', 'children' => array( array( 'id' => 'b', 'name' => 'B' ) ) ) ),
	'pl'
);
check( 'implicit branch', $implicit['rows']['a_pl']['is_leaf'], 0 );
check( 'implicit leaf', $implicit['rows']['b_pl']['is_leaf'], 1 );

// An explicit leaf=false with no children is the depth-limited frontier case: it must stay a branch, or
// the deeper walk would never visit it.
$frontier = CategoryTreeCollector::collect( array( array( 'id' => 'f', 'name' => 'F', 'leaf' => false ) ), 'pl' );
check( 'depth-limited branch stays a branch', $frontier['rows']['f_pl']['is_leaf'], 0 );
check( 'and is not reported as a leaf', count( $frontier['leaves'] ), 0 );

// Key divergence and camelCase.
$variants = CategoryTreeCollector::collect(
	array(
		array( 'categoryId' => 'v1', 'categoryName' => 'V1', 'is_leaf' => true ),
		array( 'id' => 'v2', 'name' => 'V2', 'isLeaf' => true, 'sortOrder' => 7 ),
		array( 'id' => 'v3', 'name' => 'V3', 'leaf' => true, 'subcategories' => array() ),
	),
	'pl'
);
check( 'camelCase id/name', $variants['rows']['v1_pl']['name'], 'V1' );
check( 'is_leaf honoured', $variants['rows']['v1_pl']['is_leaf'], 1 );
check( 'isLeaf honoured', $variants['rows']['v2_pl']['is_leaf'], 1 );
check( 'sortOrder read', $variants['rows']['v2_pl']['sort_order'], 7 );
check( 'empty subcategories is a leaf', $variants['rows']['v3_pl']['is_leaf'], 1 );

// Duplicates: the shallower position wins, and revealed children downgrade a leaf to a branch.
$dupes = CategoryTreeCollector::collect(
	array(
		array( 'id' => 'x', 'name' => 'Deep', 'children' => array( array( 'id' => 'dup', 'name' => 'Dup', 'leaf' => true ) ) ),
		array( 'id' => 'dup', 'name' => 'Dup', 'leaf' => true ),
	),
	'pl'
);
check( 'duplicate collapsed to one row', count( array_filter( array_keys( $dupes['rows'] ), fn( $k ) => 'dup_pl' === $k ) ), 1 );
check( 'shallower level wins', $dupes['rows']['dup_pl']['level'], 0 );

// Garbage must be ignored rather than producing a row with an empty id.
check( 'node without id ignored', count( CategoryTreeCollector::collect( array( array( 'name' => 'no id' ) ), 'pl' )['rows'] ), 0 );
check( 'null payload ignored', count( CategoryTreeCollector::collect( null, 'pl' )['rows'] ), 0 );
check( 'scalar payload ignored', count( CategoryTreeCollector::collect( 42, 'pl' )['rows'] ), 0 );

// A cycle must terminate instead of exhausting memory.
$cyclic = array( 'id' => 'c1', 'name' => 'C1' );
$cyclic['children'] = array( &$cyclic );
$before = microtime( true );
$cycle_rows = CategoryTreeCollector::collect( $cyclic, 'pl' );
ok( 'cycle terminates quickly', ( microtime( true ) - $before ) < 2.0 );
ok( 'cycle produces at least one row', count( $cycle_rows['rows'] ) >= 1 );

// SDK-style model objects.
$model_child = new class { public $container = array( 'id' => 'm2', 'name' => 'M2', 'leaf' => true ); };
$model_root  = new class { public $container = array( 'id' => 'm1', 'name' => 'M1', 'leaf' => false, 'children' => array() ); };
$model_root->container['children'] = array( $model_child );
$models = CategoryTreeCollector::collect( array( $model_root ), 'pl' );
check( 'model root collected', $models['rows']['m1_pl']['name'], 'M1' );
check( 'model child collected at level 1', $models['rows']['m2_pl']['level'], 1 );
check( 'model child parent linked', $models['rows']['m2_pl']['inpost_parent_id'], 'm1' );

check( 'is_list detects a list', CategoryTreeCollector::is_list( array( array( 'id' => 'a' ) ) ), true );
check( 'is_list rejects a single node', CategoryTreeCollector::is_list( array( 'id' => 'a' ) ), false );


echo "== AttributeNormalizer ==\n";

// expectedValue -> required/multi. ONE / AT_LEAST_ONE / MANY are required; everything else is optional.
check( 'ONE is required',            AttributeNormalizer::is_required( 'ONE' ), true );
check( 'AT_LEAST_ONE is required',   AttributeNormalizer::is_required( 'AT_LEAST_ONE' ), true );
check( 'MANY is required',           AttributeNormalizer::is_required( 'MANY' ), true );
check( 'NULL_OR_ONE is optional',    AttributeNormalizer::is_required( 'NULL_OR_ONE' ), false );
check( 'NULL_OR_MANY is optional',   AttributeNormalizer::is_required( 'NULL_OR_MANY' ), false );
check( 'unknown future NULL_OR_X stays optional', AttributeNormalizer::is_required( 'NULL_OR_SOMETHING_NEW' ), false );
check( 'empty defaults to optional', AttributeNormalizer::is_required( '' ), false );
check( 'ANY is optional',            AttributeNormalizer::is_required( 'ANY' ), false );
check( 'unknown code is optional',   AttributeNormalizer::is_required( 'SOMETHING_NEW' ), false );
check( 'explicit flag overrides',    AttributeNormalizer::is_required( 'NULL_OR_ONE', array( 'required' => true ) ), true );
check( 'explicit false overrides',   AttributeNormalizer::is_required( 'ONE', array( 'required' => false ) ), false );

check( 'NULL_OR_MANY is multi', AttributeNormalizer::is_multi( 'NULL_OR_MANY' ), true );
check( 'MANY is multi',         AttributeNormalizer::is_multi( 'MANY' ), true );
// ANY is "none, one or many values" in the API, so it must take several values (ECOMPLUGIN-263).
check( 'ANY is multi',          AttributeNormalizer::is_multi( 'ANY' ), true );
check( 'AT_LEAST_ONE is multi', AttributeNormalizer::is_multi( 'AT_LEAST_ONE' ), true );
check( 'ONE is not multi',      AttributeNormalizer::is_multi( 'ONE' ), false );
check( 'NULL_OR_ONE is not multi', AttributeNormalizer::is_multi( 'NULL_OR_ONE' ), false );

// A dictionary attribute in the nested relation shape the API actually returns.
$relation = array(
	'expectedValue' => 'ONE',
	'attribute'     => array(
		'id'          => 'attr-colour',
		'name'        => 'Kolor',
		'type'        => 'DICTIONARY',
		'description' => 'Dominujacy kolor',
	),
	'dictionary'    => array(
		'options' => array(
			array( 'id' => 'opt-red', 'value' => 'Czerwony' ),
			array( 'id' => 'opt-green', 'value' => 'Zielony' ),
			array( 'id' => 'opt-red', 'value' => 'Czerwony' ), // duplicate
		),
	),
);
$a = AttributeNormalizer::normalize( $relation );
check( 'relation id',        $a['inpost_attribute_id'], 'attr-colour' );
check( 'relation name',      $a['name'], 'Kolor' );
check( 'relation type',      $a['type'], 'DICTIONARY' );
check( 'relation required',  $a['required'], true );
check( 'relation not multi', $a['multi'], false );
ok( 'has dictionary', $a['has_dictionary'] );
check( 'dictionary deduped', count( $a['dictionary'] ), 2 );
check( 'option id kept',    $a['dictionary'][0]['option_id'], 'opt-red' );
check( 'option value kept', $a['dictionary'][0]['value'], 'Czerwony' );

// The relation's expectedValue must win over the attribute's own.
$conflict = AttributeNormalizer::normalize(
	array( 'expectedValue' => 'ONE', 'attribute' => array( 'id' => 'a1', 'name' => 'A', 'expectedValue' => 'NULL_OR_ONE' ) )
);
check( 'relation cardinality wins', $conflict['required'], true );

// Flat shape, no relation wrapper.
$flat = AttributeNormalizer::normalize(
	array( 'id' => 'a2', 'name' => 'Material', 'type' => 'TEXT_VALUE', 'expectedValue' => 'NULL_OR_ONE' )
);
check( 'flat id', $flat['inpost_attribute_id'], 'a2' );
check( 'flat optional', $flat['required'], false );
ok( 'flat has no dictionary', ! $flat['has_dictionary'] );

// Dictionary variants: bare list, flat options, bare strings, value-as-id.
check( 'bare list dictionary', count( AttributeNormalizer::normalize( array( 'id' => 'b1', 'dictionary' => array( array( 'id' => 'o1', 'value' => 'V1' ) ) ) )['dictionary'] ), 1 );
check( 'flat options key',     count( AttributeNormalizer::normalize( array( 'id' => 'b2', 'options' => array( array( 'id' => 'o1', 'value' => 'V' ) ) ) )['dictionary'] ), 1 );
check( 'allowedValues key',    count( AttributeNormalizer::normalize( array( 'id' => 'b3', 'allowedValues' => array( 'Tak', 'Nie' ) ) )['dictionary'] ), 2 );
$bare = AttributeNormalizer::normalize( array( 'id' => 'b4', 'options' => array( 'Czerwony' ) ) );
check( 'bare string option id doubles as value', $bare['dictionary'][0]['option_id'], 'Czerwony' );
$idless = AttributeNormalizer::normalize( array( 'id' => 'b5', 'options' => array( array( 'value' => 'OnlyValue' ) ) ) );
check( 'value used as id when id absent', $idless['dictionary'][0]['option_id'], 'OnlyValue' );

// Garbage.
check( 'no id -> empty',    AttributeNormalizer::normalize( array( 'name' => 'x' ) ), array() );
check( 'null -> empty',     AttributeNormalizer::normalize( null ), array() );
check( 'scalar -> empty',   AttributeNormalizer::normalize( 7 ), array() );

// Lists and envelopes.
$list = AttributeNormalizer::normalize_list(
	array( 'data' => array(
		array( 'id' => 'l1', 'name' => 'L1', 'expectedValue' => 'ONE' ),
		array( 'name' => 'no id' ),
		array( 'id' => 'l2', 'name' => 'L2', 'expectedValue' => 'NULL_OR_ONE' ),
	) )
);
check( 'list drops unusable entries', count( $list ), 2 );
check( 'list preserves order', $list[0]['inpost_attribute_id'], 'l1' );
check( 'single attribute becomes a list', count( AttributeNormalizer::normalize_list( array( 'id' => 's1', 'name' => 'S' ) ) ), 1 );

// A repeated attribute keeps the first occurrence but gains a dictionary from the second.
$merged = AttributeNormalizer::normalize_list(
	array(
		array( 'id' => 'm1', 'name' => 'First' ),
		array( 'id' => 'm1', 'name' => 'Second', 'options' => array( array( 'id' => 'o', 'value' => 'V' ) ) ),
	)
);
check( 'duplicate attribute collapsed', count( $merged ), 1 );
check( 'first name kept', $merged[0]['name'], 'First' );
ok( 'dictionary adopted from the duplicate', $merged[0]['has_dictionary'] );

// SDK model container.
$model = new class { public $container = array( 'id' => 'sdk-1', 'name' => 'SDK', 'expectedValue' => 'ONE' ); };
check( 'SDK model normalised', AttributeNormalizer::normalize( $model )['inpost_attribute_id'], 'sdk-1' );


echo "== OfferStatus ==\n";
ok( 'PUBLISHED is live',   OfferStatus::is_live( 'PUBLISHED' ) );
ok( 'ACTIVE is live',      OfferStatus::is_live( 'ACTIVE' ) );
ok( 'lowercase tolerated', OfferStatus::is_live( 'published' ) );
ok( 'CLOSED is not live',  ! OfferStatus::is_live( 'CLOSED' ) );
ok( 'REJECTED is failed',  OfferStatus::is_failed( 'REJECTED' ) );
ok( 'ERROR_NOT_CREATED is failed', OfferStatus::is_failed( 'ERROR_NOT_CREATED' ) );

// close: needs an InPost id, and must not be offered for already-closed offers.
ok( 'close needs an id',        ! OfferStatus::can_close( 'PUBLISHED', null ) );
ok( 'close needs a non-empty id', ! OfferStatus::can_close( 'PUBLISHED', '' ) );
ok( 'close allowed when live',  OfferStatus::can_close( 'PUBLISHED', 'off-1' ) );
ok( 'close refused when closed', ! OfferStatus::can_close( 'CLOSED', 'off-1' ) );
ok( 'close refused when expired', ! OfferStatus::can_close( 'EXPIRED', 'off-1' ) );

// reopen: the requirement is explicit — closed offers with an id.
ok( 'reopen needs an id',       ! OfferStatus::can_reopen( 'CLOSED', null ) );
ok( 'reopen allowed when closed', OfferStatus::can_reopen( 'CLOSED', 'off-1' ) );
ok( 'reopen allowed when soldout', OfferStatus::can_reopen( 'SOLDOUT', 'off-1' ) );
ok( 'reopen refused when live', ! OfferStatus::can_reopen( 'PUBLISHED', 'off-1' ) );
ok( 'reopen refused for drafts', ! OfferStatus::can_reopen( 'DRAFT', null ) );

check( 'live pill',    OfferStatus::pill( 'PUBLISHED' ), 'ok' );
check( 'failed pill',  OfferStatus::pill( 'REJECTED' ), 'error' );
check( 'dormant pill', OfferStatus::pill( 'CLOSED' ), 'warning' );
check( 'other pill',   OfferStatus::pill( 'SENT' ), 'pending' );

check( 'verdict: not validated', OfferStatus::validation_verdict( array(), false ), OfferStatus::VALIDATION_PENDING );
check( 'verdict: no issues',     OfferStatus::validation_verdict( array(), true ), OfferStatus::VALIDATION_PASSED );
check( 'verdict: warnings only', OfferStatus::validation_verdict( array( array( 'severity' => 'warning' ) ), true ), OfferStatus::VALIDATION_PASSED );
check( 'verdict: an error',      OfferStatus::validation_verdict( array( array( 'severity' => 'warning' ), array( 'severity' => 'error' ) ), true ), OfferStatus::VALIDATION_ERRORS );

echo "== CommandDecision ==\n";

// SUCCESS finalises and resets the counter.
$d = CommandDecision::decide( 'SUCCESS', 2 );
check( 'success finalises',        $d['action'], CommandDecision::FINALISE );
check( 'success resets counter',   $d['retry_count'], 0 );
check( 'success keeps offer id',   $d['clear_offer_id'], false );
check( 'success costs no attempt', $d['counts_attempt'], false );
check( 'success persists SUCCESS', CommandDecision::persisted_status( $d['action'] ), 'SUCCESS' );
// Must NOT guess a status — the refresh is authoritative.
check( 'success sets no offer status', CommandDecision::offer_status( $d['action'] ), null );

// PENDING waits and changes nothing.
$d = CommandDecision::decide( 'PENDING', 1 );
check( 'pending waits',            $d['action'], CommandDecision::WAIT );
check( 'pending preserves count',  $d['retry_count'], 1 );
check( 'pending keeps offer id',   $d['clear_offer_id'], false );

// FAILURE inside budget retries and discards the optimistic id.
$d = CommandDecision::decide( 'FAILURE', 0, 3 );
check( 'failure retries',          $d['action'], CommandDecision::RETRY );
check( 'failure increments',       $d['retry_count'], 1 );
check( 'failure clears offer id',  $d['clear_offer_id'], true );
check( 'failure costs an attempt', $d['counts_attempt'], true );

// The boundary: the last attempt inside budget still retries.
check( 'retry 2 of 3 still retries', CommandDecision::decide( 'FAILURE', 2, 3 )['action'], CommandDecision::RETRY );
check( 'retry 3 of 3 gives up',      CommandDecision::decide( 'FAILURE', 3, 3 )['action'], CommandDecision::GIVE_UP );
check( 'give up count',              CommandDecision::decide( 'FAILURE', 3, 3 )['retry_count'], 4 );
check( 'give up parks the offer',    CommandDecision::offer_status( CommandDecision::GIVE_UP ), OfferStatus::ERROR_NOT_CREATED );
check( 'zero budget gives up at once', CommandDecision::decide( 'FAILURE', 0, 0 )['action'], CommandDecision::GIVE_UP );

// A failed poll must NOT consume budget — this is the bug that parks good offers.
$d = CommandDecision::decide( null, 2, 3, false );
check( 'failed poll waits',              $d['action'], CommandDecision::WAIT );
check( 'failed poll preserves count',    $d['retry_count'], 2 );
check( 'failed poll costs no attempt',   $d['counts_attempt'], false );
check( 'failed poll keeps offer id',     $d['clear_offer_id'], false );
check( 'failed poll reason',             $d['reason'], 'poll_failed' );

// Even a FAILURE body must be ignored when the poll itself did not succeed.
check( 'failed poll ignores body', CommandDecision::decide( 'FAILURE', 2, 3, false )['action'], CommandDecision::WAIT );

// Absent and unknown statuses must not be read as failure.
check( 'empty status waits',   CommandDecision::decide( '', 0 )['action'], CommandDecision::WAIT );
check( 'empty status reason',  CommandDecision::decide( '', 0 )['reason'], 'status_absent' );
check( 'null status waits',    CommandDecision::decide( null, 0 )['action'], CommandDecision::WAIT );
check( 'unknown status waits', CommandDecision::decide( 'WOBBLE', 1 )['action'], CommandDecision::WAIT );
check( 'unknown keeps offer id', CommandDecision::decide( 'WOBBLE', 1 )['clear_offer_id'], false );

// Case and whitespace tolerance: the SDK has changed serialisation before.
check( 'lowercase success',  CommandDecision::decide( 'success', 0 )['action'], CommandDecision::FINALISE );
check( 'padded failure',     CommandDecision::decide( '  FAILURE  ', 0, 3 )['action'], CommandDecision::RETRY );

// Negative stored counts must not underflow the budget.
check( 'negative count normalised', CommandDecision::decide( 'FAILURE', -5, 3 )['retry_count'], 1 );

ok( 'finalise is terminal',  CommandDecision::is_terminal( CommandDecision::FINALISE ) );
ok( 'give up is terminal',   CommandDecision::is_terminal( CommandDecision::GIVE_UP ) );
ok( 'wait is not terminal',  ! CommandDecision::is_terminal( CommandDecision::WAIT ) );
ok( 'retry is not terminal', ! CommandDecision::is_terminal( CommandDecision::RETRY ) );

ok( 'explanations are non-empty', '' !== CommandDecision::explain( CommandDecision::decide( 'FAILURE', 0, 3 ) ) );
ok( 'exhausted explanation mentions the budget', str_contains( CommandDecision::explain( CommandDecision::decide( 'FAILURE', 3, 3 ), 3 ), '3' ) );


echo "== Validation Rules ==\n";

// Real EAN-13 codes with correct check digits.
ok( 'valid EAN-13',            Rules::is_valid_gtin( '5901234123457' ) );
ok( 'valid EAN-13 (2)',        Rules::is_valid_gtin( '4006381333931' ) );
ok( 'valid EAN-8',             Rules::is_valid_gtin( '96385074' ) );
ok( 'valid UPC-A (12)',        Rules::is_valid_gtin( '036000291452' ) );
ok( 'valid GTIN-14',           Rules::is_valid_gtin( '10614141000415' ) );
ok( 'separators tolerated',    Rules::is_valid_gtin( '5901234-123457' ) );

// A wrong check digit must be caught — this is the whole point of the rule.
ok( 'bad check digit rejected',  ! Rules::is_valid_gtin( '5901234123458' ) );
ok( 'transposition rejected',    ! Rules::is_valid_gtin( '5901234132457' ) );
ok( 'wrong length rejected',     ! Rules::is_valid_gtin( '590123412345' ) );
ok( 'empty rejected',            ! Rules::is_valid_gtin( '' ) );
ok( 'letters-only rejected',     ! Rules::is_valid_gtin( 'ABCDEFGHIJKLM' ) );
ok( 'all zeros rejected',        ! Rules::is_valid_gtin( '0000000000000' ) );
check( 'check digit computed',   Rules::gtin_check_digit( '590123412345' ), 7 );

// Image URLs — the most valuable rule in the plugin.
check( 'https accepted',        Rules::image_url_problem( 'https://shop.example.com/wp-content/uploads/a.jpg' ), '' );
check( 'http rejected',         Rules::image_url_problem( 'http://shop.pl/a.jpg' ), 'not_https' );
check( 'HTTP uppercase caught', Rules::image_url_problem( 'HTTP://shop.pl/a.jpg' ), 'not_https' );
check( 'protocol-relative caught', Rules::image_url_problem( '//shop.pl/a.jpg' ), 'malformed' );
check( 'empty caught',          Rules::image_url_problem( '' ), 'empty' );
check( 'garbage caught',        Rules::image_url_problem( 'not a url' ), 'malformed' );
check( 'localhost caught',      Rules::image_url_problem( 'https://localhost/a.jpg' ), 'unreachable_host' );
check( '.local caught',         Rules::image_url_problem( 'https://shop.local/a.jpg' ), 'unreachable_host' );
check( '.test caught',          Rules::image_url_problem( 'https://shop.test/a.jpg' ), 'unreachable_host' );
check( 'private 192.168 caught', Rules::image_url_problem( 'https://192.168.1.10/a.jpg' ), 'unreachable_host' );
check( 'private 10.x caught',   Rules::image_url_problem( 'https://10.0.0.5/a.jpg' ), 'unreachable_host' );
check( 'private 172.16 caught', Rules::image_url_problem( 'https://172.16.0.1/a.jpg' ), 'unreachable_host' );
check( 'public 172.15 allowed', Rules::image_url_problem( 'https://172.15.0.1/a.jpg' ), '' );
check( 'over-long URL caught',  Rules::image_url_problem( 'https://a.pl/' . str_repeat( 'x', 2100 ) ), 'too_long' );

ok( 'unreachable: localhost', Rules::is_unreachable_host( 'localhost' ) );
ok( 'reachable: real domain', ! Rules::is_unreachable_host( 'shop.example.com' ) );

// Phones.
ok( 'E.164 accepted',          Rules::is_valid_international_phone( '+48123456789' ) );
ok( 'separators tolerated',    Rules::is_valid_international_phone( '+48 123 456 789' ) );
ok( 'no plus rejected',        ! Rules::is_valid_international_phone( '48123456789' ) );
ok( 'too short rejected',      ! Rules::is_valid_international_phone( '+4812' ) );
ok( 'too long rejected',       ! Rules::is_valid_international_phone( '+4812345678901234567' ) );
ok( 'empty rejected',          ! Rules::is_valid_international_phone( '' ) );

ok( 'PL is a country code',    Rules::is_valid_country_code( 'PL' ) );
ok( 'lowercase accepted',      Rules::is_valid_country_code( 'pl' ) );
ok( 'three letters rejected',  ! Rules::is_valid_country_code( 'POL' ) );
ok( 'digits rejected',         ! Rules::is_valid_country_code( '48' ) );

ok( 'email accepted', Rules::is_valid_email( 'a@b.pl' ) );
ok( 'bad email rejected', ! Rules::is_valid_email( 'not-an-email' ) );

// Dimensions: partial is the dangerous case.
check( 'all dimensions present', Rules::missing_dimensions( array( 'width' => 10, 'height' => 20, 'length' => 30, 'weight' => 500 ) ), array() );
check( 'one missing', Rules::missing_dimensions( array( 'width' => 10, 'height' => 20, 'length' => 30 ) ), array( 'weight' ) );
check( 'zero counts as missing', Rules::missing_dimensions( array( 'width' => 0, 'height' => 20, 'length' => 30, 'weight' => 5 ) ), array( 'width' ) );
check( 'empty string counts as missing', Rules::missing_dimensions( array( 'width' => '', 'height' => 20, 'length' => 30, 'weight' => 5 ) ), array( 'width' ) );
check( 'all missing', count( Rules::missing_dimensions( array() ) ), 4 );

ok( 'brand + MPN identifies',   Rules::has_alternative_identification( 'Acme', 'ACM-1' ) );
ok( 'brand alone does not',     ! Rules::has_alternative_identification( 'Acme', '' ) );
ok( 'whitespace does not',      ! Rules::has_alternative_identification( '  ', ' ' ) );

ok( 'positive price valid',  Rules::is_valid_price( '19.99' ) );
ok( 'zero price invalid',    ! Rules::is_valid_price( 0 ) );
ok( 'negative invalid',      ! Rules::is_valid_price( -1 ) );
ok( 'non-numeric invalid',   ! Rules::is_valid_price( 'free' ) );
ok( 'zero stock valid',      Rules::is_valid_stock( 0 ) );
ok( 'negative stock invalid', ! Rules::is_valid_stock( -3 ) );

check( 'clamp shortens', Rules::clamp( 'abcdef', 3 ), 'abc' );
check( 'clamp keeps short values', Rules::clamp( 'ab', 5 ), 'ab' );
check( 'clamp is multibyte-safe', Rules::clamp( 'ąęśćź', 3 ), 'ąęś' );
check( 'clamp to zero', Rules::clamp( 'abc', 0 ), '' );


echo "== CursorAdvance ==\n";

// Reached the previous cursor: the gap is closed, commit the newest id.
$d = CursorAdvance::decide( 'old-1', 'new-9', 'new-1', true, false, 2, 10 );
check( 'reached cursor commits',   $d['action'], CursorAdvance::COMMIT );
check( 'commits the newest id',    $d['commit_id'], 'new-9' );
check( 'no resume point',          $d['resume_until_id'], null );
check( 'run is complete',          $d['complete'], true );
check( 'reason',                   $d['reason'], 'reached_cursor' );

// First run: no previous cursor, stream ended.
$d = CursorAdvance::decide( null, 'new-9', 'new-1', false, true, 1, 10 );
check( 'first run commits', $d['action'], CursorAdvance::COMMIT );
check( 'first run reason',  $d['reason'], 'first_run' );

// Retention window discarded what we knew: stream ended without finding the cursor.
$d = CursorAdvance::decide( 'gone-1', 'new-9', 'new-1', false, true, 3, 10 );
check( 'exhausted stream commits', $d['action'], CursorAdvance::COMMIT );
check( 'exhausted reason',         $d['reason'], 'stream_exhausted' );
check( 'exhausted is complete',    $d['complete'], true );

// THE CRITICAL CASE. Page cap hit mid-walk: must NOT commit, must remember where to resume.
// Both source modules get this wrong and silently lose every event in the gap.
$d = CursorAdvance::decide( 'old-1', 'new-99', 'new-40', false, false, 10, 10 );
check( 'page cap does not commit',   $d['action'], CursorAdvance::RESUME );
check( 'page cap keeps old cursor',  $d['commit_id'], null );
check( 'page cap stores resume',     $d['resume_until_id'], 'new-40' );
check( 'page cap is incomplete',     $d['complete'], false );
check( 'page cap reason',            $d['reason'], 'page_cap' );

// Stopped early for another reason (time budget): same protection.
$d = CursorAdvance::decide( 'old-1', 'new-99', 'new-50', false, false, 3, 10 );
check( 'early stop does not commit', $d['action'], CursorAdvance::RESUME );
check( 'early stop keeps cursor',    $d['commit_id'], null );
check( 'early stop reason',          $d['reason'], 'incomplete' );

// No events: touch nothing.
$d = CursorAdvance::decide( 'old-1', null, null, false, true, 1, 10 );
check( 'no events is idle',       $d['action'], CursorAdvance::IDLE );
check( 'no events commits nothing', $d['commit_id'], null );
check( 'no events is complete',   $d['complete'], true );

// Empty strings must be treated as absent, not as a real id.
check( 'empty newest is idle',  CursorAdvance::decide( 'old-1', '', '', false, true, 1, 10 )['action'], CursorAdvance::IDLE );
check( 'whitespace newest is idle', CursorAdvance::decide( 'old-1', '   ', '  ', false, true, 1, 10 )['action'], CursorAdvance::IDLE );
check( 'empty previous cursor is a first run', CursorAdvance::decide( '', 'n-1', 'n-1', false, true, 1, 10 )['reason'], 'first_run' );

// Reaching the cursor wins over the cap: if we got there on the last allowed page, that is still a success.
check( 'cursor reached on the last page still commits', CursorAdvance::decide( 'old-1', 'n-9', 'n-1', true, false, 10, 10 )['action'], CursorAdvance::COMMIT );

// start_from
check( 'resume point is used',    CursorAdvance::start_from( 'resume-1' ), 'resume-1' );
check( 'no resume point',         CursorAdvance::start_from( null ), null );
check( 'empty resume normalised', CursorAdvance::start_from( '  ' ), null );

// last-page detection
ok( 'short page ends the stream',  CursorAdvance::is_last_page( 40, 100 ) );
ok( 'empty page ends the stream',  CursorAdvance::is_last_page( 0, 100 ) );
ok( 'full page does not',          ! CursorAdvance::is_last_page( 100, 100 ) );
ok( 'over-full page does not',     ! CursorAdvance::is_last_page( 101, 100 ) );

ok( 'page-cap explanation mentions the cursor', '' !== CursorAdvance::explain( array( 'reason' => 'page_cap' ) ) );
ok( 'every reason has an explanation', '' !== CursorAdvance::explain( array( 'reason' => 'stream_exhausted' ) ) );


echo "== EventNormalizer ==\n";

// The camelCase shape the SDK actually returns — the one the PrestaShop port reads with snake_case keys and
// therefore silently ignores.
$e = EventNormalizer::normalize(
	array( 'id' => 'ev-1', 'eventType' => 'published', 'offerId' => 'off-9', 'occuredAt' => '2026-01-02T03:04:05Z' )
);
check( 'event id',          $e['event_id'], 'ev-1' );
check( 'type upcased',      $e['type'], 'PUBLISHED' );
check( 'offerId read',      $e['entity_id'], 'off-9' );
check( 'occuredAt read',    $e['occurred_at'], '2026-01-02T03:04:05Z' );

// snake_case variants.
check( 'event_id key',   EventNormalizer::normalize( array( 'event_id' => 'e2', 'order_id' => 'o2' ) )['event_id'], 'e2' );
check( 'order_id key',   EventNormalizer::normalize( array( 'id' => 'e3', 'order_id' => 'o3' ) )['entity_id'], 'o3' );
check( 'occurred_at key (double r)', EventNormalizer::normalize( array( 'id' => 'e4', 'occurred_at' => 'X' ) )['occurred_at'], 'X' );

// Nested subject.
check( 'nested offer.id',  EventNormalizer::normalize( array( 'id' => 'e5', 'offer' => array( 'id' => 'off-5' ) ) )['entity_id'], 'off-5' );
check( 'nested order.id',  EventNormalizer::normalize( array( 'id' => 'e6', 'order' => array( 'id' => 'ord-6' ) ) )['entity_id'], 'ord-6' );

// externalId lets an offer event find our local row even before the InPost id is known.
check( 'externalId read',  EventNormalizer::normalize( array( 'id' => 'e7', 'externalId' => 'wc-ABC' ) )['external_id'], 'wc-ABC' );

// An event with no id must be dropped: it cannot be deduplicated, so it would reprocess forever.
check( 'no id dropped',    EventNormalizer::normalize( array( 'eventType' => 'PUBLISHED', 'offerId' => 'x' ) ), array() );
check( 'null dropped',     EventNormalizer::normalize( null ), array() );
check( 'scalar dropped',   EventNormalizer::normalize( 42 ), array() );
check( 'blank id dropped', EventNormalizer::normalize( array( 'id' => '   ' ) ), array() );

// Missing type is tolerated — the processor decides what to do with an unknown type.
check( 'missing type is empty', EventNormalizer::normalize( array( 'id' => 'e8' ) )['type'], '' );
check( 'missing entity is empty', EventNormalizer::normalize( array( 'id' => 'e9' ) )['entity_id'], '' );
check( 'missing date is null',   EventNormalizer::normalize( array( 'id' => 'e10' ) )['occurred_at'], null );

// Lists and envelopes.
$bare = EventNormalizer::normalize_list( array( array( 'id' => 'a' ), array( 'id' => 'b' ) ) );
check( 'bare list', count( $bare ), 2 );
check( 'order preserved (newest first)', $bare[0]['event_id'], 'a' );
check( 'data envelope',    count( EventNormalizer::normalize_list( array( 'data' => array( array( 'id' => 'a' ) ) ) ) ), 1 );
check( 'events envelope',  count( EventNormalizer::normalize_list( array( 'events' => array( array( 'id' => 'a' ) ) ) ) ), 1 );
check( 'single wrapped',   count( EventNormalizer::normalize_list( array( 'data' => array( 'id' => 'a' ) ) ) ), 1 );
check( 'bare single',      count( EventNormalizer::normalize_list( array( 'id' => 'solo' ) ) ), 1 );
check( 'empty list',       count( EventNormalizer::normalize_list( array( 'data' => array() ) ) ), 0 );
check( 'garbage',          count( EventNormalizer::normalize_list( array( 'unexpected' => 1 ) ) ), 0 );

// Duplicates within a page collapse, keeping the first.
$dupes = EventNormalizer::normalize_list( array( array( 'id' => 'd', 'eventType' => 'FIRST' ), array( 'id' => 'd', 'eventType' => 'SECOND' ) ) );
check( 'page duplicate collapsed', count( $dupes ), 1 );
check( 'first occurrence kept',    $dupes[0]['type'], 'FIRST' );

// Entries with no id are skipped without breaking the rest of the page.
check( 'unusable entry skipped', count( EventNormalizer::normalize_list( array( array( 'id' => 'ok' ), array( 'no' => 'id' ) ) ) ), 1 );

// SDK model object.
$model = new class { public $container = array( 'id' => 'sdk-e', 'eventType' => 'CLOSED', 'offerId' => 'sdk-o' ); };
check( 'SDK model normalised', EventNormalizer::normalize( $model )['entity_id'], 'sdk-o' );


echo "== OrderNormalizer ==\n";

$payload = array(
	'id'       => 'ord-1',
	'status'   => 'accepted',
	'buyer'    => array( 'firstName' => 'Anna', 'lastName' => 'Kowalska', 'email' => 'anna@example.com', 'phone' => '+48111222333' ),
	'total'    => array( 'grossPrice' => array( 'amount' => '129.90', 'currency' => 'pln' ) ),
	'items'    => array(
		array( 'offerId' => 'off-1', 'sku' => 'SKU-1', 'name' => 'Kubek', 'quantity' => 2, 'price' => array( 'amount' => '49.95', 'currency' => 'PLN' ) ),
		array( 'offer' => array( 'id' => 'off-2' ), 'product' => array( 'sku' => 'SKU-2', 'name' => 'Talerz' ), 'qty' => 1, 'unitPrice' => '30.00' ),
	),
	'delivery' => array( 'deliveryPoint' => 'KRA010', 'method' => 'parcel_locker' ),
	'shippingAddress' => array( 'street' => 'Glowna', 'buildingNumber' => '5', 'city' => 'Krakow', 'postalCode' => '30-001', 'countryCode' => 'pl' ),
);

$o = OrderNormalizer::normalize( $payload );
check( 'order id',        $o['inpost_order_id'], 'ord-1' );
check( 'status upcased',  $o['status'], 'ACCEPTED' );
check( 'buyer email',     $o['buyer_email'], 'anna@example.com' );
check( 'buyer name built from parts', $o['buyer_name'], 'Anna Kowalska' );
check( 'buyer phone',     $o['buyer_phone'], '+48111222333' );
check( 'total is a string', $o['total_amount'], '129.90' );
ok( 'total is not a float', is_string( $o['total_amount'] ) );
check( 'currency upcased',  $o['total_currency'], 'PLN' );
check( 'item count',        $o['items_count'], 2 );
check( 'offerId direct',    $o['items'][0]['offer_id'], 'off-1' );
check( 'nested offer.id',   $o['items'][1]['offer_id'], 'off-2' );
check( 'quantity',          $o['items'][0]['quantity'], 2 );
check( 'qty alias',         $o['items'][1]['quantity'], 1 );
check( 'nested line price', $o['items'][0]['unit_price'], '49.95' );
check( 'flat unitPrice',    $o['items'][1]['unit_price'], '30.00' );
check( 'sku from product',  $o['items'][1]['sku'], 'SKU-2' );
check( 'locker code',   $o['delivery']['point'], 'KRA010' );
check( 'APM inferred',  $o['delivery']['type'], 'APM' );
check( 'courier when no locker', OrderNormalizer::normalize( array( 'id' => 'x', 'delivery' => array( 'method' => 'courier' ) ) )['delivery']['type'], 'COURIER' );
check( 'address street', $o['shipping']['street'], 'Glowna' );
check( 'address country upcased', $o['shipping']['country'], 'PL' );
check( 'postal code',    $o['shipping']['postal_code'], '30-001' );
check( 'locker order ships to the locker', $o['shipping']['locker'], 'KRA010' );
ok( 'raw payload kept', isset( $o['raw']['delivery']['deliveryPoint'] ) );
check( 'orderId key',     OrderNormalizer::normalize( array( 'orderId' => 'o2' ) )['inpost_order_id'], 'o2' );
check( 'orderStatus key', OrderNormalizer::normalize( array( 'id' => 'o3', 'orderStatus' => 'sent' ) )['status'], 'SENT' );
check( 'flat total',      OrderNormalizer::normalize( array( 'id' => 'o4', 'totalPrice' => array( 'amount' => '10.00', 'currency' => 'PLN' ) ) )['total_amount'], '10.00' );
check( 'wrapped single order', OrderNormalizer::normalize( array( 'data' => array( 'id' => 'o5' ) ) )['inpost_order_id'], 'o5' );
check( 'no id dropped',   OrderNormalizer::normalize( array( 'status' => 'ACCEPTED' ) ), array() );
check( 'null dropped',    OrderNormalizer::normalize( null ), array() );
check( 'missing total defaults to 0', OrderNormalizer::normalize( array( 'id' => 'o6' ) )['total_amount'], '0' );
check( 'no items',        OrderNormalizer::normalize( array( 'id' => 'o7' ) )['items_count'], 0 );
check(
	'nested buyer email wins',
	OrderNormalizer::normalize( array( 'id' => 'o8', 'email' => 'seller@shop.pl', 'buyer' => array( 'email' => 'buyer@x.pl' ) ) )['buyer_email'],
	'buyer@x.pl'
);
check( 'bare list',      count( OrderNormalizer::normalize_list( array( array( 'id' => 'a' ), array( 'id' => 'b' ) ) ) ), 2 );
check( 'data envelope',  count( OrderNormalizer::normalize_list( array( 'data' => array( array( 'id' => 'a' ) ) ) ) ), 1 );
check( 'orders envelope',count( OrderNormalizer::normalize_list( array( 'orders' => array( array( 'id' => 'a' ) ) ) ) ), 1 );
check( 'list dedupes',   count( OrderNormalizer::normalize_list( array( array( 'id' => 'a' ), array( 'id' => 'a' ) ) ) ), 1 );
check( 'list skips unusable', count( OrderNormalizer::normalize_list( array( array( 'id' => 'a' ), array( 'x' => 1 ) ) ) ), 1 );
ok( 'ACCEPTED importable',  OrderNormalizer::is_importable( 'ACCEPTED' ) );
ok( 'PAID importable',      OrderNormalizer::is_importable( 'paid' ) );
ok( 'SENT importable',      OrderNormalizer::is_importable( 'SENT' ) );
ok( 'CREATED not yet',      ! OrderNormalizer::is_importable( 'CREATED' ) );
ok( 'CANCELLED not',        ! OrderNormalizer::is_importable( 'CANCELLED' ) );
ok( 'CANCELLED is terminal',OrderNormalizer::is_terminal_negative( 'CANCELLED' ) );
ok( 'CANCELED spelling too',OrderNormalizer::is_terminal_negative( 'CANCELED' ) );
ok( 'REFUSED is terminal',  OrderNormalizer::is_terminal_negative( 'refused' ) );
check( 'ACCEPTED -> processing', OrderNormalizer::to_wc_status( 'ACCEPTED' ), 'processing' );
check( 'accepted -> processing', OrderNormalizer::to_wc_status( 'accepted' ), 'processing' );
check( 'SENT -> completed',      OrderNormalizer::to_wc_status( 'SENT' ), 'completed' );
check( 'sent -> completed',      OrderNormalizer::to_wc_status( 'sent' ), 'completed' );
check( 'DELIVERED -> completed', OrderNormalizer::to_wc_status( 'DELIVERED' ), 'completed' );
check( 'CANCELLED -> cancelled', OrderNormalizer::to_wc_status( 'CANCELLED' ), 'cancelled' );
check( 'CANCELED -> cancelled',  OrderNormalizer::to_wc_status( 'CANCELED' ), 'cancelled' );
check( 'REFUNDED -> refunded',   OrderNormalizer::to_wc_status( 'REFUNDED' ), 'refunded' );
check( 'unknown -> processing',  OrderNormalizer::to_wc_status( 'WOBBLE' ), 'processing' );
check( 'padded status',          OrderNormalizer::to_wc_status( '  sent  ' ), 'completed' );
$model = new class {
	public function getId() { return 'sdk-ord'; }
	public function getStatus() { return 'ACCEPTED'; }
	public function getModelName() { return 'Order'; }
};
check( 'getter-only model', OrderNormalizer::normalize( $model )['inpost_order_id'], 'sdk-ord' );

echo "== OrderStatus ==\n";
check( 'lowercase, padded status',  OrderStatus::label( ' created ' ), 'Oczekuje na płatność' );
check( 'API spelling CANCELED',     OrderStatus::label( 'CANCELED' ), 'Anulowane przez kupującego' );
check( 'legacy spelling CANCELLED', OrderStatus::label( 'CANCELLED' ), 'Anulowane przez kupującego' );
check( 'unknown -> raw code',       OrderStatus::label( 'wobble' ), 'WOBBLE' );
check( 'empty -> empty',            OrderStatus::label( '' ), '' );
check( 'every API status labelled', array_diff( OrderNormalizer::API_STATUSES, array_keys( OrderStatus::labels() ) ), array() );
check( 'no tooltip for unknown',    OrderStatus::description( 'WOBBLE' ), '' );


echo "== OrderImporter::compose_item_name ==\n";

// The brief's requirement: the offer id must be readable on the order line, in one shape.
check(
	'offer id appended to the seller name',
	OrderImporter::compose_item_name( 'Kubek ceramiczny', 'off-1' ),
	'Kubek ceramiczny (oferta InPost: off-1)'
);
check( 'name is trimmed before composing', OrderImporter::compose_item_name( "  Kubek  \n", 'off-1' ), 'Kubek (oferta InPost: off-1)' );
check( 'offer id is trimmed too', OrderImporter::compose_item_name( 'Kubek', "  off-1\t" ), 'Kubek (oferta InPost: off-1)' );

// No identifier: an empty "(oferta InPost: )" on every line of a legacy payload would be pure noise.
check( 'no offer id leaves the name untouched',    OrderImporter::compose_item_name( 'Kubek ceramiczny', '' ), 'Kubek ceramiczny' );
check( 'blank offer id leaves the name untouched', OrderImporter::compose_item_name( 'Kubek ceramiczny', '   ' ), 'Kubek ceramiczny' );

// A seller who already labels their titles must not get the id twice, including on re-import of a line whose
// name we composed ourselves.
check(
	'composed name is idempotent',
	OrderImporter::compose_item_name( 'Kubek (oferta InPost: off-1)', 'off-1' ),
	'Kubek (oferta InPost: off-1)'
);
check( 'id already present, different case', OrderImporter::compose_item_name( 'Kubek OFF-1', 'off-1' ), 'Kubek OFF-1' );
check( 'id present as a bare token',         OrderImporter::compose_item_name( 'off-1 Kubek', 'off-1' ), 'off-1 Kubek' );
// A substring match would suppress the suffix here, which is the bug the token check exists to prevent.
check( 'digits inside another number are not a match', OrderImporter::compose_item_name( 'Kubek 120 ml', '12' ), 'Kubek 120 ml (oferta InPost: 12)' );
check( 'id inside a longer token is not a match',      OrderImporter::compose_item_name( 'Kubek ABC123', 'ABC' ), 'Kubek ABC123 (oferta InPost: ABC)' );

// Fallback: a line with no usable name at all still says which offer it came from.
check( 'no name yields the identifier alone', OrderImporter::compose_item_name( '', 'off-9' ), '(oferta InPost: off-9)' );
check( 'no name and no id yields nothing',    OrderImporter::compose_item_name( '', '' ), '' );

// Length sanity: the stored order_item_name is bounded, and the identifier is the part that must survive.
$long_name = str_repeat( 'ą', 400 );
$composed  = OrderImporter::compose_item_name( $long_name, 'off-1' );
ok( 'long name is capped',                        mb_strlen( $composed ) <= 255 );
ok( 'the offer id survives the cap',              str_ends_with( $composed, '(oferta InPost: off-1)' ) );
ok( 'capping does not split a multibyte char',    mb_check_encoding( $composed, 'UTF-8' ) );
check( 'long name without an id is capped as well', mb_strlen( OrderImporter::compose_item_name( $long_name, '' ) ), 255 );
// An absurd identifier must not push the name over the cap either.
ok(
	'oversized offer id is capped rather than overflowing',
	255 === mb_strlen( OrderImporter::compose_item_name( 'Kubek', str_repeat( '9', 300 ) ) )
);

echo "== Query::maybe_prepare ==\n";

// The whole point of the helper: with nothing to bind it must NOT call $wpdb->prepare(), so it returns
// the SQL untouched. This is the default state of both list screens (no filter, no search).
ok(
	'no params returns the sql verbatim',
	'SELECT COUNT(*) FROM t WHERE 1=1' === \Inpost\VonHalsky\Db\Query::maybe_prepare( 'SELECT COUNT(*) FROM t WHERE 1=1', array() )
);

echo "== SiteHealth ==\n";

// The status mapping is what a merchant actually sees in Tools -> Site Health, and getting it wrong is
// invisible in code review: a mis-mapped severity just renders a green panel over a dead integration.
check( 'error becomes critical',       SiteHealth::map_status( Health::ERROR ), 'critical' );
check( 'warning becomes recommended', SiteHealth::map_status( Health::WARNING ), 'recommended' );
check( 'ok becomes good',             SiteHealth::map_status( Health::OK ), 'good' );

// An unreadable severity must degrade towards "look at this", never towards "all clear".
check( 'unknown severity is recommended', SiteHealth::map_status( 'wobble' ), 'recommended' );
check( 'empty severity is recommended',   SiteHealth::map_status( '' ), 'recommended' );
ok( 'unknown severity is never good', 'good' !== SiteHealth::map_status( 'wobble' ) );
ok( 'empty severity is never good',   'good' !== SiteHealth::map_status( '' ) );

// Site Health keys are global to the site and end up in the DOM, so they must be namespaced and must not
// drift between requests.
check( 'test id is prefixed', SiteHealth::test_id( 'php' ), 'inpost_vh_php' );
ok( 'every test id carries the prefix', str_starts_with( SiteHealth::test_id( 'action_scheduler' ), SiteHealth::TEST_PREFIX ) );
check( 'test id is stable for the same check', SiteHealth::test_id( 'tables' ), SiteHealth::test_id( 'tables' ) );
ok( 'distinct checks get distinct ids', SiteHealth::test_id( 'cron' ) !== SiteHealth::test_id( 'credentials' ) );
check( 'id is normalised', SiteHealth::test_id( ' Category Parents ' ), 'inpost_vh_category_parents' );
check( 'separators collapse', SiteHealth::test_id( 'sync.categories' ), 'inpost_vh_sync_categories' );
check( 'unusable id yields nothing to register', SiteHealth::test_id( '  ' ), '' );

echo "== BulkResult ==\n";

$report = BulkResult::start( 'wyślij do InPost', 5 );
check( 'fresh report starts at zero done', $report['done'], 0 );
check( 'fresh report starts at zero ok',   $report['ok'], 0 );
check( 'fresh report has no failures',     $report['failures'], array() );
ok( 'fresh report is not complete',        ! BulkResult::is_complete( $report ) );

// First batch: 3 offers, 2 succeed, 1 fails.
$report = BulkResult::merge( $report, 2, array( array( 'offer_id' => 7, 'message' => 'Timeout.' ) ) );
check( 'partial batch advances done', $report['done'], 3 );
check( 'partial batch keeps ok count', $report['ok'], 2 );
check( 'partial batch records the failure', $report['failures'], array( array( 'offer_id' => 7, 'message' => 'Timeout.' ) ) );
ok( 'run with offers left is not complete', ! BulkResult::is_complete( $report ) );

// Second batch: the remaining 2 offers, both succeed.
$report = BulkResult::merge( $report, 2, array() );
check( 'second batch reaches the total', $report['done'], 5 );
check( 'second batch adds to ok count',  $report['ok'], 4 );
check( 'failures from the first batch survive a later merge', count( $report['failures'] ), 1 );
ok( 'run with every offer accounted for is complete', BulkResult::is_complete( $report ) );

// Failures from separate batches accumulate rather than overwrite.
$report = BulkResult::merge( BulkResult::start( 'zamknij', 2 ), 0, array( array( 'offer_id' => 1, 'message' => 'A' ) ) );
$report = BulkResult::merge( $report, 0, array( array( 'offer_id' => 2, 'message' => 'B' ) ) );
check( 'failures from two batches both survive', count( $report['failures'] ), 2 );
echo "== ShipX coexistence: identifier namespacing guard (W-07) ==\n";

// Every option, transient, cache group, hook, REST namespace, asset handle, admin slug and global
// constant this plugin registers must live under a reserved prefix. The plugin's own offer promises a
// "dedicated test scenario" for coexistence with InPost's own ShipX/WooCommerce plugin, and a shared
// brand makes an un-prefixed identifier the single most likely real collision. This guard fails
// the moment a new one is added without it.
require __DIR__ . '/../bin/check-namespacing.php';
$namespacing_violations = inpost_vh_scan_namespacing( __DIR__ . '/..' );
ok( 'no un-namespaced options/transients/hooks/handles/constants', array() === $namespacing_violations );
if ( array() !== $namespacing_violations ) {
	foreach ( $namespacing_violations as $violation ) {
		echo "    - {$violation}\n";
	}
}

echo "== OrganizationOptions ==\n";

// The offer promises that an organization the account has lost access to stays visible and marked,
// instead of being silently swapped for another one. Both halves are asserted here because the failure
// mode is invisible: the settings form would just post a different organization id.
$lost_format = '%s — brak dostępu';
$active_orgs = array(
	array( 'organization_id' => 'org-a', 'name' => 'Acme' ),
	array( 'organization_id' => 'org-b', 'name' => 'Bravo' ),
);

$opts = OrganizationOptions::build( $active_orgs, 'org-gone', array( 'organization_id' => 'org-gone', 'name' => 'Gone Sp. z o.o.' ), $lost_format );
ok( 'lost organization stays selectable', isset( $opts['org-gone'] ) );
check( 'lost organization is marked', $opts['org-gone'], 'Gone Sp. z o.o. — brak dostępu' );
check( 'active organizations keep their labels', $opts['org-a'], 'Acme (org-a…)' );
ok( 'marker is not applied to reachable organizations', false === strpos( $opts['org-b'], 'brak dostępu' ) );
check( 'lost organization does not displace the active ones', count( $opts ), 3 );

// An empty listing is the dangerous case: a failed or empty /organizations response must not drop the
// selection, because the repository deliberately refuses to deactivate everything on that basis either.
$empty = OrganizationOptions::build( array(), 'org-gone', array( 'organization_id' => 'org-gone', 'name' => 'Gone Sp. z o.o.' ), $lost_format );
check( 'empty listing keeps the selection', $empty, array( 'org-gone' => 'Gone Sp. z o.o. — brak dostępu' ) );

// Nothing accumulates across calls: the options are rebuilt from the rows every time, so the marker
// cannot be appended twice to a selection that stays lost for weeks.
$again = OrganizationOptions::build( $active_orgs, 'org-gone', array( 'organization_id' => 'org-gone', 'name' => 'Gone Sp. z o.o.' ), $lost_format );
check( 'repeated build is identical', $again, $opts );
check( 'marker appears exactly once', substr_count( (string) ( $again['org-gone'] ?? '' ), 'brak dostępu' ), 1 );

// Regained access: the same id back in the listing gets the normal label even if a stale row is passed.
$regained = OrganizationOptions::build(
	array_merge( $active_orgs, array( array( 'organization_id' => 'org-gone', 'name' => 'Gone Sp. z o.o.' ) ) ),
	'org-gone',
	array( 'organization_id' => 'org-gone', 'name' => 'Gone Sp. z o.o.' ),
	$lost_format
);
check( 'regained access drops the marker', $regained['org-gone'], 'Gone Sp. z o.o. (org-gone…)' );

// A row with no name must still be identifiable, and still markable.
check( 'unnamed active organization falls back to the id', OrganizationOptions::build( array( array( 'organization_id' => 'org-c' ) ) ), array( 'org-c' => 'org-c' ) );
check( 'unnamed lost organization is marked by id', OrganizationOptions::build( array(), 'org-x', null, $lost_format ), array( 'org-x' => 'org-x — brak dostępu' ) );
check( 'unknown lost organization is marked by id', OrganizationOptions::build( $active_orgs, 'org-y', null, $lost_format )['org-y'], 'org-y — brak dostępu' );

check( 'rows without an id are skipped', OrganizationOptions::build( array( array( 'name' => 'Nameless' ) ) ), array() );
check( 'no selection adds nothing', count( OrganizationOptions::build( $active_orgs ) ), 2 );

ok( 'contains finds an active organization', OrganizationOptions::contains( $active_orgs, 'org-a' ) );
ok( 'contains rejects a missing organization', ! OrganizationOptions::contains( $active_orgs, 'org-gone' ) );
ok( 'contains rejects an empty id', ! OrganizationOptions::contains( $active_orgs, '' ) );
ok( 'contains on an empty listing is false', ! OrganizationOptions::contains( array(), 'org-a' ) );

printf( "\n%d passed, %d failed\n", $pass, $fail );
exit( $fail > 0 ? 1 : 0 );
