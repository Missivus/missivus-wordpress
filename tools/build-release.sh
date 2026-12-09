#!/usr/bin/env bash
#
# Builds dist/missivus-<version>.zip from the last commit, in Docker, and prints its path.
# .github/workflows/release.yml runs it for every tag; it works the same on a laptop.
#
#     tools/build-release.sh 0.1.3
#
# It refuses if <version> is not the version inside the package. One commit always gives the same
# bytes, so the SHA-256 of a dry run is the SHA-256 of the release.

set -euo pipefail
. "$(dirname "${BASH_SOURCE[0]}")/../tests/lib.sh"
cd "$repo_root"
unset MISSIVUS_TREE # Always the last commit, never uncommitted files.

version="${1:?usage: $0 <version>}"
package="dist/missivus-$version.zip"
stamp="$(TZ=UTC0 git log -1 --format=%cd --date=format-local:%Y%m%d%H%M.%S)"

work="$(mktemp -d "${RUNNER_TEMP:-${TMPDIR:-/tmp}}/missivus-release.XXXXXX")"
trap 'rm -rf "$work"' EXIT
export_tree "$work/plugin"

# The composer image is only a toolbox here: it has bash and zip.
{
  "$work/plugin/tools/verify-vendor.sh"
  "$work/plugin/tools/verify-release.sh"
  docker run --rm --network none --user "$(id -u):$(id -g)" -e STAMP="$stamp" \
    -v "$work/plugin:/app" -w /app "$COMPOSER" bash tools/build-zip.sh
} >&2

[ -f "$work/plugin/$package" ] || { echo "This commit is not version $version" >&2; exit 1; }
inside="$(unzip -p "$work/plugin/$package" missivus/missivus.php | sed -n 's/^ \* Version: *//p')"
[ "$inside" = "$version" ] || { echo "The package says $inside, not $version" >&2; exit 1; }
# WordPress.org: translations come from translate.wordpress.org, never from the zip.
if unzip -Z1 "$work/plugin/$package" | grep -E '^missivus/languages/|\.(po|mo|pot|l10n\.php)$'; then
  echo "The package contains translation files" >&2; exit 1
fi
if unzip -p "$work/plugin/$package" missivus/missivus.php | grep -q '^ \* Domain Path:'; then
  echo "missivus.php has a Domain Path, and the package has no languages folder" >&2; exit 1
fi

mkdir -p dist
cp "$work/plugin/$package" "$package"
echo "$package"
