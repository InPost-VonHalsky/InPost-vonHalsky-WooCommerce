#!/usr/bin/env bash
#
# Real smoke test for a WordPress x WooCommerce combination.
#
# Spins up an ephemeral WordPress + MariaDB stack (based on docker-compose.yml, with the
# WordPress image tag and WooCommerce version overridden), mounts this worktree as the plugin,
# activates WooCommerce and inpost-vonhalsky, and checks:
#
#   1. wp-cli activation exits 0 (no fatal error during activation).
#   2. dbDelta created every one of the 21 tables from src/Db/Schema.php.
#   3. No "Deprecated:" lines appear in the WordPress debug log produced during activation.
#   4. Action Scheduler registered the plugin's recurring jobs (src/Scheduler/Scheduler.php).
#   5. The front page and wp-admin do not return a 500 (fatal error) response.
#
# The stack is torn down (containers, network, anonymous volumes) on exit, success or failure.
#
# This script FAILS LOUDLY: any missing image, network error, or failed assertion aborts with a
# non-zero exit code and a printed reason. It never prints "OK" without having observed it.
#
# Usage:
#   bin/matrix-smoke.sh <wordpress-image-tag> <woocommerce-version>
#
# Examples:
#   bin/matrix-smoke.sh 6.8-php8.3-apache 8.0.0     # plugin's declared minimum
#   bin/matrix-smoke.sh 7.1-php8.3-apache 10.9.4    # client's target environment
#
set -euo pipefail

if [[ $# -ne 2 ]]; then
	echo "Usage: $0 <wordpress-image-tag> <woocommerce-version>" >&2
	echo "Example: $0 6.8-php8.3-apache 8.0.0" >&2
	exit 2
fi

WP_TAG="$1"
WC_VERSION="$2"

ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
COMPOSE_FILE="$ROOT_DIR/docker-compose.yml"

SLUG="$(printf '%s-%s' "$WP_TAG" "$WC_VERSION" | tr -c 'A-Za-z0-9' '-' | tr '[:upper:]' '[:lower:]')"
PROJECT="inpost-vh-matrix-${SLUG}-$$"

COMPOSE=(docker compose -p "$PROJECT" -f "$COMPOSE_FILE")

FAILED=0
LOG_DIR="$(mktemp -d)"

cleanup() {
	local exit_code=$?
	echo "==> [$PROJECT] Collecting container logs before teardown" >&2
	"${COMPOSE[@]}" logs wordpress >"$LOG_DIR/wordpress.log" 2>&1 || true
	"${COMPOSE[@]}" logs setup >"$LOG_DIR/setup.log" 2>&1 || true
	echo "==> [$PROJECT] Tearing down (containers, network, volumes)" >&2
	"${COMPOSE[@]}" down -v --remove-orphans >/dev/null 2>&1 || true
	echo "==> Logs preserved at: $LOG_DIR" >&2
	exit "$exit_code"
}
trap cleanup EXIT

fail() {
	echo "FAIL: $*" >&2
	FAILED=1
	exit 1
}

echo "==> [$PROJECT] Matrix smoke test: WordPress ${WP_TAG} x WooCommerce ${WC_VERSION}" >&2

export WORDPRESS_IMAGE="wordpress:$WP_TAG"
export WOOCOMMERCE_VERSION="$WC_VERSION"
export WORDPRESS_HOST_PORT=$(( 20000 + ($$ % 20000) ))

echo "==> [$PROJECT] Pulling images (no silent skip on a missing tag)" >&2
if ! "${COMPOSE[@]}" pull db wordpress setup composer; then
	fail "could not pull one or more required images (network unreachable or tag '${WP_TAG}'/'wordpress:cli-php8.3' does not exist)"
fi

echo "==> [$PROJECT] Starting db + wordpress" >&2
if ! "${COMPOSE[@]}" up -d db wordpress; then
	fail "could not start db/wordpress containers"
fi

echo "==> [$PROJECT] Waiting for wordpress container health check" >&2
deadline=$((SECONDS + 180))
status=""
while true; do
	status="$("${COMPOSE[@]}" ps wordpress --format '{{.Health}}' 2>/dev/null || true)"
	if [[ "$status" == "healthy" ]]; then
		break
	fi
	if (( SECONDS > deadline )); then
		"${COMPOSE[@]}" logs wordpress | tail -100 >&2
		fail "wordpress container never became healthy (last health status: '${status:-unknown}')"
	fi
	sleep 3
done
echo "==> [$PROJECT] wordpress container is healthy" >&2

echo "==> [$PROJECT] Running composer install (production dependencies for the mounted worktree)" >&2
if ! "${COMPOSE[@]}" run --rm composer; then
	fail "composer install failed inside the composer container"
fi

echo "==> [$PROJECT] Provisioning: wp core install + WooCommerce ${WC_VERSION} + plugin activation" >&2
if ! "${COMPOSE[@]}" run --rm setup; then
	fail "provisioning failed (core install, WooCommerce ${WC_VERSION} download/install, or plugin activation) - see $LOG_DIR/setup.log after teardown"
fi

wpcli() {
	"${COMPOSE[@]}" run --rm -T setup wp "$@" --allow-root
}

echo "==> [$PROJECT] Re-triggering WordPress bootstrap so Scheduler::sync_all() runs on init" >&2
if ! wpcli eval 'echo "bootstrap-ok";' | grep -q 'bootstrap-ok'; then
	fail "a plain wp eval call failed after activation - WordPress bootstrap is broken"
fi

echo "==> [$PROJECT] Checking installed WordPress/WooCommerce/plugin versions" >&2
ACTUAL_WP_VERSION="$(wpcli core version)"
ACTUAL_WC_VERSION="$(wpcli plugin get woocommerce --field=version)"
echo "    WordPress: ${ACTUAL_WP_VERSION}" >&2
echo "    WooCommerce: ${ACTUAL_WC_VERSION}" >&2

echo "==> [$PROJECT] Checking plugin is active" >&2
PLUGIN_STATUS="$(wpcli plugin get inpost-vonhalsky --field=status)"
if [[ "$PLUGIN_STATUS" != "active" ]]; then
	fail "inpost-vonhalsky plugin status is '${PLUGIN_STATUS}', expected 'active'"
fi

echo "==> [$PROJECT] Checking dbDelta created all 21 tables" >&2
TABLE_COUNT="$(wpcli db query "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = 'wordpress' AND table_name LIKE 'wp\\_inpost\\_%';" --skip-column-names)"
TABLE_COUNT="$(echo "$TABLE_COUNT" | tr -d '[:space:]')"
if [[ "$TABLE_COUNT" != "21" ]]; then
	echo "--- actual tables ---" >&2
	wpcli db query "SELECT table_name FROM information_schema.tables WHERE table_schema = 'wordpress' AND table_name LIKE 'wp\\_inpost\\_%' ORDER BY table_name;" >&2 || true
	fail "expected 21 wp_inpost_* tables, found ${TABLE_COUNT}"
fi
echo "    21/21 tables present" >&2

echo "==> [$PROJECT] Checking Action Scheduler registered the plugin's recurring jobs" >&2
AS_HOOK_COUNT="$(wpcli db query "SELECT COUNT(DISTINCT a.hook) FROM wp_actionscheduler_actions a JOIN wp_actionscheduler_groups g ON a.group_id = g.group_id WHERE g.slug = 'inpost-vonhalsky';" --skip-column-names)"
AS_HOOK_COUNT="$(echo "$AS_HOOK_COUNT" | tr -d '[:space:]')"
if [[ "$AS_HOOK_COUNT" -lt 7 ]]; then
	echo "--- actual scheduled actions ---" >&2
	wpcli db query "SELECT a.hook, a.status, a.scheduled_date_gmt FROM wp_actionscheduler_actions a JOIN wp_actionscheduler_groups g ON a.group_id = g.group_id WHERE g.slug = 'inpost-vonhalsky' ORDER BY a.hook;" >&2 || true
	fail "expected at least 7 distinct Action Scheduler hooks in group 'inpost-vonhalsky', found ${AS_HOOK_COUNT}"
fi
echo "    ${AS_HOOK_COUNT} distinct recurring hooks registered under group 'inpost-vonhalsky'" >&2

echo "==> [$PROJECT] Checking for deprecation notices in the WordPress debug log" >&2
DEBUG_LOG_DEPRECATIONS="$(wpcli eval 'echo file_exists(WP_CONTENT_DIR . "/debug.log") ? (int) preg_match_all("/Deprecated:/", file_get_contents(WP_CONTENT_DIR . "/debug.log")) : 0;')"
if [[ "${DEBUG_LOG_DEPRECATIONS:-0}" -gt 0 ]]; then
	echo "--- debug.log deprecation lines ---" >&2
	wpcli eval 'echo file_exists(WP_CONTENT_DIR . "/debug.log") ? file_get_contents(WP_CONTENT_DIR . "/debug.log") : "";' | grep -i 'Deprecated:' >&2 || true
	fail "found ${DEBUG_LOG_DEPRECATIONS} 'Deprecated:' line(s) in wp-content/debug.log"
fi
echo "    no deprecation notices logged" >&2

echo "==> [$PROJECT] Checking for fatal errors in the WordPress debug log" >&2
DEBUG_LOG_FATALS="$(wpcli eval 'echo file_exists(WP_CONTENT_DIR . "/debug.log") ? (int) preg_match_all("/Fatal error:/", file_get_contents(WP_CONTENT_DIR . "/debug.log")) : 0;')"
if [[ "${DEBUG_LOG_FATALS:-0}" -gt 0 ]]; then
	echo "--- debug.log fatal error lines ---" >&2
	wpcli eval 'echo file_exists(WP_CONTENT_DIR . "/debug.log") ? file_get_contents(WP_CONTENT_DIR . "/debug.log") : "";' | grep -i 'Fatal error:' >&2 || true
	fail "found ${DEBUG_LOG_FATALS} 'Fatal error:' line(s) in wp-content/debug.log"
fi
echo "    no fatal errors logged" >&2

echo "==> [$PROJECT] Checking the front page and wp-admin do not return a 500" >&2
FRONT_CODE="$("${COMPOSE[@]}" exec -T wordpress curl -s -o /dev/null -w '%{http_code}' http://localhost/)"
if [[ "$FRONT_CODE" -ge 500 ]]; then
	fail "front page returned HTTP ${FRONT_CODE}"
fi
ADMIN_CODE="$("${COMPOSE[@]}" exec -T wordpress curl -s -o /dev/null -w '%{http_code}' http://localhost/wp-admin/plugins.php)"
if [[ "$ADMIN_CODE" -ge 500 ]]; then
	fail "wp-admin/plugins.php returned HTTP ${ADMIN_CODE}"
fi
echo "    front page: HTTP ${FRONT_CODE}, wp-admin/plugins.php: HTTP ${ADMIN_CODE}" >&2

echo "==> [$PROJECT] PASS: WordPress ${ACTUAL_WP_VERSION} x WooCommerce ${ACTUAL_WC_VERSION} (requested ${WP_TAG} / ${WC_VERSION})" >&2
