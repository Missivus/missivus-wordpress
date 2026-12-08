#!/usr/bin/env bash
#
# Proves that src/Vendor is exactly the Graph transport recorded in tools/vendor-manifest.txt:
# every file with its SHA-256, nothing missing, nothing extra.
#
#     tools/verify-vendor.sh                                 against the manifest (what CI runs)
#     tools/verify-vendor.sh --upstream ../missivus-matomo   also against the upstream tag itself
#
# A mismatch is never fixed here. The transport is changed in missivus-matomo first, then resynced.

set -euo pipefail

cd "$(dirname "${BASH_SOURCE[0]}")/.."

manifest=tools/vendor-manifest.txt
sha256() { if command -v sha256sum >/dev/null; then sha256sum "$@"; else shasum -a 256 "$@"; fi; }
field() { sed -n "s/^# $1: //p" "$manifest"; }

expected="$(grep -v '^#' "$manifest")"
actual="$(find src/Vendor ! -type d ! -name .DS_Store | LC_ALL=C sort | while IFS= read -r file; do sha256 "$file"; done)"

if [ -z "$expected" ] || [ "$expected" != "$actual" ]; then
  echo "src/Vendor does not match $manifest:" >&2
  diff <(echo "$expected") <(echo "$actual") >&2 || true
  exit 1
fi

if [ "${1:-}" = "--upstream" ]; then
  upstream="${2:?usage: $0 --upstream <path to missivus-matomo>}"
  tag="$(field tag)"

  [ "$(git -C "$upstream" rev-parse "$tag^{commit}")" = "$(field commit)" ] || { echo "$tag is not commit $(field commit)" >&2; exit 1; }
  [ "$(git -C "$upstream" rev-parse "$tag:libs")" = "$(field tree)" ] || { echo "$tag:libs is not tree $(field tree)" >&2; exit 1; }

  work="$(mktemp -d)"
  trap 'rm -rf "$work"' EXIT
  git -C "$upstream" archive "$tag" libs/Solvetus | tar -x -C "$work"
  diff -r -x .DS_Store "$work/libs" src/Vendor >&2 || { echo "src/Vendor differs from $tag" >&2; exit 1; }
  echo "Identical to $(field repository) $tag"
fi

echo "src/Vendor matches $manifest ($(echo "$expected" | wc -l | tr -d ' ') files, $(field tag))"
