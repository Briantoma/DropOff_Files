#!/bin/sh
# Builds dist/DropOff_Files_v<version>.zip from the dropoff-files folder (no dependencies, no Composer).
set -eu
cd "$(dirname "$0")/.."

VERSION=$(sed -n "s/^define( 'DROPOFF_FILES_VERSION', '\(.*\)' );/\1/p" dropoff-files/dropoff-files.php)
[ -n "$VERSION" ] || { echo "Version not found in dropoff-files/dropoff-files.php" >&2; exit 1; }
grep -q "^ \* Version: *$VERSION\$" dropoff-files/dropoff-files.php || { echo "Version header differs from DROPOFF_FILES_VERSION" >&2; exit 1; }
grep -q "^## $VERSION " CHANGELOG.md || { echo "No CHANGELOG.md entry for $VERSION" >&2; exit 1; }

mkdir -p dist
rm -f dist/*.zip
zip -rq "dist/DropOff_Files_v$VERSION.zip" dropoff-files -x '*.DS_Store'
echo "dist/DropOff_Files_v$VERSION.zip ($(du -h "dist/DropOff_Files_v$VERSION.zip" | cut -f1))"
