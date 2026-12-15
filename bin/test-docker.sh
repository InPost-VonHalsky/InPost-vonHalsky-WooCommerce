#!/usr/bin/env bash
#
# Spins up the docker-compose stack (MariaDB + WordPress + WooCommerce) and runs every test type this
# plugin has: phpstan, phpcs, the dependency-free tests/pure-tests.php and tests/i18n-test.php, and the
# unit and/or integration PHPUnit suites. One command, one pass/fail, instead of chasing composer
# analyse/lint/test/test:integration and the two standalone scripts separately.
#
# Usage:
#   bin/test-docker.sh [unit|integration|all] [--matrix floor|dominant|edge] [--keep]
#
#   unit|integration|all   Which PHPUnit suite(s) to run in addition to the static checks. Default: all.
#   --matrix <name>        Shorthand for a realistic WP/PHP/WooCommerce combo, picked from live
#                           wordpress.org/about/stats usage share (api.wordpress.org/stats/{wordpress,php}/1.0/),
#                           clamped to what this plugin supports (PHP 8.1+, WP 6.5+):
#                             floor    - declared minimum (WP 6.5, PHP 8.1, WooCommerce 8.0) - not a
#                                        popularity bet, a support promise
#                             dominant - the single largest real-world slice today (WP 7.1 ~55%,
#                                        PHP 8.3 ~26%)
#                             edge     - next PHP hosts are already rolling out (8.4), catches
#                                        deprecations before prod does
#                           Skip it to use whatever WORDPRESS_IMAGE/WP_CLI_IMAGE/WOOCOMMERCE_VERSION
#                           are already exported, or docker-compose.yml's own defaults if none are.
#   --keep                 Don't tear down containers on exit (for debugging a failure).
#
# Examples:
#   bin/test-docker.sh                       # defaults, both suites
#   bin/test-docker.sh unit                  # unit only, no WordPress install needed
#   bin/test-docker.sh integration --matrix floor
#   bin/test-docker.sh --matrix edge --keep

set -euo pipefail

PLUGIN_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$PLUGIN_DIR"

suite="all"
keep=0

while [[ $# -gt 0 ]]; do
	case "$1" in
	unit | integration | all)
		suite="$1"
		;;
	--matrix)
		shift
		case "${1:-}" in
		floor)
			export WORDPRESS_IMAGE=wordpress:6.5-php8.1-apache
			export WP_CLI_IMAGE=wordpress:cli-php8.1
			export WOOCOMMERCE_VERSION=8.0.0
			;;
		dominant)
			export WORDPRESS_IMAGE=wordpress:7.1-php8.3-apache
			export WP_CLI_IMAGE=wordpress:cli-php8.3
			export WOOCOMMERCE_VERSION=9.9.0
			;;
		edge)
			export WORDPRESS_IMAGE=wordpress:7.1-php8.4-apache
			export WP_CLI_IMAGE=wordpress:cli-php8.4
			export WOOCOMMERCE_VERSION=9.9.0
			;;
		*)
			echo "Unknown --matrix value: ${1:-<missing>} (expected floor, dominant, or edge)" >&2
			exit 1
			;;
		esac
		;;
	--keep)
		keep=1
		;;
	*)
		echo "Unknown argument: $1" >&2
		exit 1
		;;
	esac
	shift
done

if [[ "$keep" -eq 0 ]]; then
	trap 'docker compose down -v' EXIT
fi

echo "==> composer install (WORDPRESS_IMAGE=${WORDPRESS_IMAGE:-default}, WOOCOMMERCE_VERSION=${WOOCOMMERCE_VERSION:-default})"
docker compose run --rm composer

echo "==> build scoped SDK"
docker compose run --rm composer composer build

echo "==> phpstan"
docker compose run --rm composer vendor/bin/phpstan analyse --no-progress --memory-limit=2G

echo "==> phpcs"
docker compose run --rm composer vendor/bin/phpcs

echo "==> pure-tests.php"
docker compose run --rm composer php tests/pure-tests.php

echo "==> i18n-test.php"
docker compose run --rm composer php tests/i18n-test.php

if [[ "$suite" == "unit" ]]; then
	echo "==> unit suite (no WordPress needed)"
	docker compose run --rm composer vendor/bin/phpunit --testsuite=unit
	exit 0
fi

echo "==> starting WordPress + MariaDB"
docker compose up -d --wait db wordpress

echo "==> installing WordPress core + WooCommerce"
docker compose run --rm setup

echo "==> Guzzle 7 + scoped SDK coexistence"
docker compose run --rm --no-deps setup \
	wp eval-file wp-content/plugins/inpost-vonhalsky/tests/fixtures/guzzle-companion/assert-coexistence.php \
	--allow-root

if [[ "$suite" == "all" ]]; then
	echo "==> unit suite"
	docker compose exec -T wordpress php wp-content/plugins/inpost-vonhalsky/vendor/bin/phpunit \
		--testsuite=unit -c wp-content/plugins/inpost-vonhalsky/phpunit.xml
fi

echo "==> integration suite"
docker compose exec -T \
	-e WP_PHPUNIT__DIR=/var/www/html/wp-content/plugins/inpost-vonhalsky/vendor/wp-phpunit/wp-phpunit \
	-e WP_TESTS_DB_NAME=wordpress \
	wordpress \
	php wp-content/plugins/inpost-vonhalsky/vendor/bin/phpunit -c wp-content/plugins/inpost-vonhalsky/phpunit-integration.xml
