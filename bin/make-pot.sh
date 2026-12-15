#!/usr/bin/env bash
#
# Generates languages/inpost-vonhalsky.pot from every translatable string in the plugin.
#
# Prefers `wp i18n make-pot` (WP-CLI's i18n command) when available, since it already knows the
# full WordPress translation-function signatures and needs no keyword list kept in sync by hand.
# Falls back to xgettext with an explicit WordPress keyword map otherwise, so the script still
# works on machines without WP-CLI installed (this repo's containers included).
#
# Usage: bin/make-pot.sh   (also runnable as `composer pot`)

set -euo pipefail

PLUGIN_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
POT_FILE="$PLUGIN_DIR/languages/inpost-vonhalsky.pot"
EXCLUDE_DIRS=(vendor vendor-prefixed tests node_modules deploy infra languages)

mkdir -p "$PLUGIN_DIR/languages"

if command -v wp >/dev/null 2>&1; then
	exclude_csv="$(IFS=,; echo "${EXCLUDE_DIRS[*]}")"
	wp i18n make-pot "$PLUGIN_DIR" "$POT_FILE" \
		--domain=inpost-vonhalsky \
		--exclude="$exclude_csv" \
		--headers='{"Report-Msgid-Bugs-To":"https://inpost.pl/"}'
	echo "Wrote $POT_FILE (via wp-cli)"
	exit 0
fi

echo "wp-cli not found on PATH, falling back to xgettext" >&2

command -v xgettext >/dev/null 2>&1 || {
	echo "Neither wp-cli nor xgettext is available. Install gettext (apt-get install gettext) or WP-CLI." >&2
	exit 1
}

PLUGIN_VERSION="$(grep -oP '(?<=Version:)\s*\K\S+' "$PLUGIN_DIR/inpost-vonhalsky.php")"

prune_args=()
for dir in "${EXCLUDE_DIRS[@]}"; do
	prune_args+=(-path "./$dir" -o)
done
unset 'prune_args[${#prune_args[@]}-1]'

files_list="$(mktemp)"
trap 'rm -f "$files_list"' EXIT

# Relative paths (run from PLUGIN_DIR) so #: source comments don't leak the local checkout path.
( cd "$PLUGIN_DIR" && find . \( "${prune_args[@]}" \) -prune -o -name '*.php' -print ) \
	| sed 's|^\./||' > "$files_list"

( cd "$PLUGIN_DIR" && xgettext \
	--language=PHP \
	--from-code=UTF-8 \
	--force-po \
	--foreign-user \
	--add-comments=translators: \
	--keyword=__ \
	--keyword=_e \
	--keyword=esc_html__ \
	--keyword=esc_html_e \
	--keyword=esc_attr__ \
	--keyword=esc_attr_e \
	--keyword=_x:1,2c \
	--keyword=_ex:1,2c \
	--keyword=esc_html_x:1,2c \
	--keyword=esc_attr_x:1,2c \
	--keyword=_n:1,2 \
	--keyword=_nx:1,2,4c \
	--keyword=_n_noop:1,2 \
	--keyword=_nx_noop:1,2,3c \
	--package-name="InPost VonHalsky" \
	--package-version="$PLUGIN_VERSION" \
	--msgid-bugs-address="https://inpost.pl/" \
	--copyright-holder="InPost" \
	--output="$POT_FILE" \
	--files-from="$files_list" )

# xgettext's default header is generic FSF boilerplate; replace it with WordPress-style metadata
# (the same fields `wp i18n make-pot` would emit) so the branch taken doesn't change the output shape.
sed -i \
	-e '/^# SOME DESCRIPTIVE TITLE\.$/d' \
	-e '/^# FIRST AUTHOR <EMAIL@ADDRESS>, YEAR\.$/d' \
	-e '/^#, fuzzy$/d' \
	-e 's|^# Copyright (C) YEAR InPost$|# Copyright (C) 2026 InPost|' \
	-e "s|^# This file is distributed under the same license as the InPost VonHalsky package\.\$|# This file is distributed under the GPL-2.0-or-later license.|" \
	-e 's|^"Language: \\n"$|"Language: en_US\\n"|' \
	-e 's|^"Plural-Forms: nplurals=INTEGER; plural=EXPRESSION;\\n"$|"Plural-Forms: nplurals=2; plural=(n != 1);\\n"|' \
	"$POT_FILE"

echo "Wrote $POT_FILE (via xgettext)"
