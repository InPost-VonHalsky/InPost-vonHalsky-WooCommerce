#!/bin/sh
# Verifies the plugin header "Version", the INPOST_VH_VERSION constant and (optionally) a git tag agree.
# Usage: bin/check-version.sh [tag]   e.g. bin/check-version.sh v1.2.0
set -eu

FILE="$(dirname "$0")/../inpost-vonhalsky.php"

HEADER=$(sed -n 's/^[ *]*Version:[[:space:]]*\([^[:space:]]*\).*/\1/p' "$FILE" | head -n1)
CONSTANT=$(sed -n "s/^const[[:space:]]*INPOST_VH_VERSION[[:space:]]*=[[:space:]]*'\([^']*\)'.*/\1/p" "$FILE" | head -n1)

echo "Header version:   $HEADER"
echo "Constant version: $CONSTANT"

if [ -z "$HEADER" ] || [ "$HEADER" != "$CONSTANT" ]; then
	echo "ERROR: plugin header Version and INPOST_VH_VERSION differ." >&2
	exit 1
fi

if [ $# -gt 0 ] && [ -n "$1" ]; then
	TAG_VERSION=${1#v}
	echo "Tag version:      $TAG_VERSION"
	if [ "$TAG_VERSION" != "$HEADER" ]; then
		echo "ERROR: tag $1 does not match plugin version $HEADER." >&2
		exit 1
	fi
fi