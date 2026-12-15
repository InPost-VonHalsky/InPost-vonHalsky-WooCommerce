<?php
/**
 * wp-phpunit config for the integration suite.
 *
 * Only meaningful when run inside the `wordpress` service of docker-compose.yml: ABSPATH points at that
 * container's real WordPress core (the wordpress_data volume), and DB_HOST at the `db` service. Running
 * this outside that container (e.g. on the host) will fail to find WordPress core or the database.
 *
 * @package Inpost\VonHalsky
 */

// The wordpress:*-apache image's real WordPress core, mounted into the container this config is meant to
// run in — never the host path, which has no WordPress core at all.
define( 'ABSPATH', '/var/www/html/' );

define( 'DB_NAME', getenv( 'WP_TESTS_DB_NAME' ) ?: 'wordpress_test' );
define( 'DB_USER', getenv( 'WP_TESTS_DB_USER' ) ?: 'wordpress' );
define( 'DB_PASSWORD', getenv( 'WP_TESTS_DB_PASSWORD' ) ?: 'wordpress' );
define( 'DB_HOST', getenv( 'WP_TESTS_DB_HOST' ) ?: 'db' );
define( 'DB_CHARSET', 'utf8mb4' );
define( 'DB_COLLATE', '' );

$table_prefix = 'wptests_';

define( 'WP_TESTS_DOMAIN', 'inpost-vonhalsky.test' );
define( 'WP_TESTS_EMAIL', 'admin@inpost-vonhalsky.test' );
define( 'WP_TESTS_TITLE', 'InPost VonHalsky Integration Tests' );

define( 'WP_PHP_BINARY', 'php' );
define( 'WPLANG', '' );

// Every fatal error must fail the test that triggered it, not print an HTML notice to stdout.
error_reporting( E_ALL & ~E_DEPRECATED );
define( 'WP_DEBUG', true );
