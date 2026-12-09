#!/usr/bin/env bash
#
# One version number everywhere, the same requirements in both headers, and no mail address in the
# repository that should not be there.

set -euo pipefail
cd "$(dirname "${BASH_SOURCE[0]}")/.."

fail() { echo "$1" >&2; exit 1; }
header() { sed -n "s/^ \* $1: *//p" missivus.php; }
readme() { sed -n "s/^$1: *//p" readme.txt; }

version="$(header Version)"
[ -n "$version" ] || fail "No version in missivus.php"
grep -qF "define( 'MISSIVUS_VERSION', '$version' );" missivus.php || fail "MISSIVUS_VERSION is not $version"
[ "$(readme 'Stable tag')" = "$version" ] || fail "readme.txt: Stable tag is not $version"
grep -qF "= $version =" readme.txt || fail "readme.txt has no changelog entry for $version"
grep -qF "## [$version]" CHANGELOG.md || fail "CHANGELOG.md has no entry for $version"
[ "$(head -1 "docs/release-notes/$version.md")" = "Missivus for WordPress v$version" ] || fail "docs/release-notes/$version.md does not start with its title"
if grep -n '^#' "docs/release-notes/$version.md"; then fail "git drops lines starting with # from a tag message"; fi
grep -qF "\"Project-Id-Version: Missivus $version" languages/missivus.pot || fail "languages/missivus.pot is not $version"

# WordPress.org warns above 10 kB: https://developer.wordpress.org/plugins/wordpress-org/how-your-readme-txt-works/
size="$(wc -c < readme.txt | tr -d ' ')"
[ "$size" -le 10000 ] || fail "readme.txt is $size bytes; WordPress.org allows 10000"

for field in 'Requires at least' 'Requires PHP'; do
  [ "$(header "$field")" = "$(readme "$field")" ] || fail "'$field' differs between missivus.php and readme.txt"
done

if grep -rnIE 'hello@|@solvetus\.' --exclude-dir=.git --exclude-dir=vendor --exclude=verify-release.sh --exclude='.env*' .; then
  fail "A mail address that does not belong here"
fi
if grep -rnIoE '[a-z]+@missivus\.com' --exclude-dir=.git --exclude-dir=vendor --exclude='.env*' . | grep -vE ':(support|info|security|noreply)@missivus\.com$'; then
  fail "An unknown missivus.com address"
fi

echo "Version $version, WordPress $(header 'Requires at least'), PHP $(header 'Requires PHP'): consistent"
