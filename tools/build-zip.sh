#!/usr/bin/env bash
#
# Builds dist/missivus-<version>.zip with missivus/ as the top-level folder.
#
# Allowlist, not blocklist: only what the plugin needs at runtime ships. No tests, no tools,
# no docs-internal, no composer files, no .github, no development configs, and no translations:
# WordPress.org delivers those from translate.wordpress.org. languages/ stays in the repository
# as the source to import there.

set -euo pipefail

cd "$(dirname "$0")/.."

VERSION=$(sed -n 's/^ \* Version: *//p' missivus.php | tr -d '[:space:]')

if [ -z "$VERSION" ]; then
    echo "Could not read the version from missivus.php" >&2
    exit 1
fi

STAGE=$(mktemp -d)
trap 'rm -rf "$STAGE"' EXIT

mkdir -p "$STAGE/missivus"

# The allowlist.
cp missivus.php uninstall.php readme.txt LICENSE "$STAGE/missivus/"
cp -R src "$STAGE/missivus/src"

# Belt and braces: nothing hidden, nothing OS-droppings.
find "$STAGE" -name '.DS_Store' -delete
find "$STAGE" -name '.*' -type f -delete

mkdir -p dist
rm -f "dist/missivus-$VERSION.zip"

# STAMP is set by tools/build-release.sh: fixed times, order and permissions, so that one commit
# always gives the same bytes.
chmod -R u=rwX,go=rX "$STAGE/missivus"
[ -z "${STAMP:-}" ] || find "$STAGE/missivus" -exec touch -t "$STAMP" {} +
( cd "$STAGE" && find missivus | LC_ALL=C sort | zip -qX "missivus-$VERSION.zip" -@ )
mv "$STAGE/missivus-$VERSION.zip" "dist/missivus-$VERSION.zip"

echo "Built dist/missivus-$VERSION.zip"
unzip -l "dist/missivus-$VERSION.zip" | tail -3
