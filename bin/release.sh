#!/bin/sh
# Publishes the current version as a GitHub release, with the plugin zip attached.
# WordPress sites running DropOff Files then offer it as an update (includes/class-updater.php).
# 1. Checks that everything is committed and pushed (the release's tag points at main).
# 2. Builds dist/DropOff_Files_v<version>.zip (bin/build.sh).
# 3. Creates the release v<version> with that version's CHANGELOG section as its notes.
set -eu
cd "$(dirname "$0")/.."

VERSION=$(sed -n "s/^define( 'DROPOFF_FILES_VERSION', '\(.*\)' );/\1/p" dropoff-files/dropoff-files.php)
[ -n "$VERSION" ] || { echo "Version not found in dropoff-files/dropoff-files.php" >&2; exit 1; }

if [ -n "$(git status --porcelain --untracked-files=no)" ]; then
	echo "Commit your changes first." >&2
	exit 1
fi
git fetch -q origin main
if [ "$(git rev-parse HEAD)" != "$(git rev-parse origin/main)" ]; then
	echo "Push main to GitHub first (git push)." >&2
	exit 1
fi
if gh release view "v$VERSION" >/dev/null 2>&1; then
	echo "Release v$VERSION already exists." >&2
	exit 1
fi

sh bin/build.sh

# This version's section of the changelog, without its heading.
NOTES=$(mktemp)
awk -v v="$VERSION" '
	/^## / { if (found) exit; if (index($0, "## " v " ") == 1) { found = 1; next } }
	found { print }
' CHANGELOG.md > "$NOTES"

gh release create "v$VERSION" "dist/DropOff_Files_v$VERSION.zip" --target main --title "DropOff Files $VERSION" --notes-file "$NOTES"
rm -f "$NOTES"
