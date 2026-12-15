#!/usr/bin/env bash
#
# Build the distributable plugin archive: dist/inpost-vonhalsky-<version>.zip
#
# The archive holds a single top-level inpost-vonhalsky/ directory that unzips straight
# into wp-content/plugins/ on a host without Composer: prefixed runtime dependencies are
# already inside, development dependencies are not.
#
# Usage: composer dist   (or: bash bin/make-dist.sh)

set -euo pipefail

readonly SLUG='inpost-vonhalsky'
ROOT="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/.." && pwd)"
readonly ROOT

# Single source of truth for the archive contents. Everything not listed here stays out:
# the development vendor/ tree, tests/, tool
# configuration and every dot file in the repository root.
readonly PACKAGE_PATHS=(
	"${SLUG}.php"
	'uninstall.php'
	'src'
	'assets'
	'templates'
	'languages'
	'vendor-prefixed'
	'vendor/woocommerce/action-scheduler'
)

# Directories WordPress expects to exist even while they are still empty in the
# repository. Shipped as-is when present, created empty otherwise.
readonly OPTIONAL_PATHS=(
	'templates'
	'languages'
)

# Build inputs that cannot be reconstructed by this script, with the command that
# produces them. Checked before anything is copied.
readonly REQUIRED_ARTIFACTS=(
	"vendor-prefixed/autoload.php|prefixed dependencies are missing|composer install && composer build"
	"vendor/woocommerce/action-scheduler/action-scheduler.php|the bundled Action Scheduler is missing|composer install --no-dev"
)

# VCS, editor and OS metadata that must never reach a released archive, pruned from
# every packaged path.
readonly PRUNE_NAMES=(
	'.git'
	'.github'
	'.gitignore'
	'.gitattributes'
	'.gitkeep'
	'.editorconfig'
	'.idea'
	'.vscode'
	'.DS_Store'
	'._*'
	'node_modules'
)

die() {
	printf 'make-dist: error: %s\n' "$1" >&2
	shift
	while (( $# )); do
		printf '  %s\n' "$1" >&2
		shift
	done
	exit 1
}



note() {
	printf 'make-dist: %s\n' "$*"
}

read_header_version() {
	sed -n '1,40s/^[[:space:]]*\*[[:space:]]*Version:[[:space:]]*\([^[:space:]]\{1,\}\).*/\1/p' \
		"${ROOT}/${SLUG}.php" | head -n 1
}

read_constant_version() {
	sed -n "s/^const[[:space:]]\{1,\}INPOST_VH_VERSION[[:space:]]*=[[:space:]]*'\([^']\{1,\}\)'.*/\1/p" \
		"${ROOT}/${SLUG}.php" | head -n 1
}

is_optional() {
	local candidate="$1" path
	for path in "${OPTIONAL_PATHS[@]}"; do
		[[ "${path}" == "${candidate}" ]] && return 0
	done
	return 1
}

command -v zip >/dev/null 2>&1 \
	|| die "'zip' is not available" 'Install it (Debian/Ubuntu: apt-get install zip) and re-run.'

version="$(read_header_version)"
[[ -n "${version}" ]] \
	|| die "no 'Version:' header found in ${SLUG}.php" 'The archive name is derived from that header.'

constant_version="$(read_constant_version)"
[[ "${constant_version}" == "${version}" ]] \
	|| die "version mismatch in ${SLUG}.php" \
		"Plugin header says ${version}, INPOST_VH_VERSION says ${constant_version:-<unset>}." \
		'Both must be bumped together before a release.'


readonly BUILD_DIR="${ROOT}/dist"
readonly STAGE_DIR="${BUILD_DIR}/.stage"
readonly ARCHIVE="${BUILD_DIR}/${SLUG}-${version}.zip"

# Idempotency and fail-closed behavior: remove the previous archive before
# running the build/smoke checks, so a failed run cannot leave a stale release.
rm -rf -- "${STAGE_DIR}"
rm -f -- "${ARCHIVE}"

command -v composer >/dev/null 2>&1 \
	|| die "'composer' is not available" 'Install Composer and re-run.'

( cd -- "${ROOT}" && composer build )
fixture_directory="${INPOST_VH_API_FIXTURE_DIR:-${ROOT}/tests/fixtures/scoped-sdk}"
php "${ROOT}/bin/smoke-scoped-sdk.php" "${ROOT}/vendor-prefixed/autoload.php" "${fixture_directory}"

for artifact in "${REQUIRED_ARTIFACTS[@]}"; do
	IFS='|' read -r probe reason command <<<"${artifact}"
	[[ -e "${ROOT}/${probe}" ]] \
		|| die "${reason} (${probe} not found)" "Run: ${command}"
done

mkdir -p -- "${STAGE_DIR}/${SLUG}"

for path in "${PACKAGE_PATHS[@]}"; do
	source_path="${ROOT}/${path}"
	target_path="${STAGE_DIR}/${SLUG}/${path}"

	if [[ ! -e "${source_path}" ]]; then
		if is_optional "${path}"; then
			note "${path}/ does not exist yet, shipping it empty"
			mkdir -p -- "${target_path}"
			continue
		fi
		die "packaged path is missing: ${path}" 'The working tree is incomplete.'
	fi

	mkdir -p -- "$(dirname -- "${target_path}")"
	cp -RL -- "${source_path}" "${target_path}"
done

for name in "${PRUNE_NAMES[@]}"; do
	find "${STAGE_DIR}/${SLUG}" -name "${name}" -prune -exec rm -rf -- {} +
done

( cd -- "${STAGE_DIR}" && zip --quiet --recurse-paths -X -9 "${ARCHIVE}" "${SLUG}" )
archive_bytes="$(stat -c '%s' -- "${ARCHIVE}")"
if (( archive_bytes >= 10 * 1024 * 1024 )); then
	rm -f -- "${ARCHIVE}"
	rm -rf -- "${STAGE_DIR}"
	die "archive is ${archive_bytes} bytes; maximum is 10 MiB" \
		'Reduce the packaged payload before releasing.'
fi


file_count="$(find "${STAGE_DIR}/${SLUG}" -type f | wc -l | tr -d ' ')"
rm -rf -- "${STAGE_DIR}"

note "built ${ARCHIVE#"${ROOT}/"} ($(du -h -- "${ARCHIVE}" | cut -f1), ${file_count} files)"
note 'archive contents:'
zip -sf "${ARCHIVE}" | sed -n "s#^[[:space:]]*\(${SLUG}/[^/][^/]*/\{0,1\}\)\$#  \1#p" | sort
