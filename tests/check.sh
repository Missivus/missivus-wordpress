#!/usr/bin/env bash
#
# The checks that need no WordPress. Docker is the only dependency; CI runs the same commands.
#
#     tests/check.sh static        vendor manifest, versions, addresses, php -l on 8.3/8.4/8.5, 7.4 parse
#     tests/check.sh unit <php>    PHPUnit on PHP 8.3, 8.4 or 8.5
#     tests/check.sh phpcs         WordPress Coding Standards
#
# MISSIVUS_TREE picks the commit (default HEAD); "worktree" includes uncommitted files.

set -euo pipefail
. "$(dirname "${BASH_SOURCE[0]}")/lib.sh"

work="$(mktemp -d "${RUNNER_TEMP:-${TMPDIR:-/tmp}}/missivus-check.XXXXXX")"
trap 'rm -rf "$work"' EXIT
export_tree "$work/plugin"

in_plugin() { docker run --rm --user "$(id -u):$(id -g)" -e COMPOSER_HOME=/tmp/composer -v "$work/plugin:/app" -w /app "$@"; }

case "${1:-}" in
  static)
    "$work/plugin/tools/verify-vendor.sh"
    "$work/plugin/tools/verify-release.sh"
    for php in 8.3 8.4 8.5; do
      in_plugin "$(image_for PHP "$php" CLI)" sh -ec \
        'php -v | head -1; find . -name "*.php" -not -path "./vendor/*" -print0 | xargs -0 -n1 php -d error_reporting=-1 -d display_errors=1 -l > /tmp/lint || { cat /tmp/lint; exit 1; }
         if grep -vE "^(No syntax errors|$)" /tmp/lint; then exit 1; fi; wc -l < /tmp/lint'
    done
    # What WordPress loads before the version guard must still parse on an old PHP.
    in_plugin "$PHP_74_CLI" sh -ec 'php -v | head -1; php -l missivus.php; php -l uninstall.php'
    ;;
  unit)
    in_plugin "$COMPOSER" composer install --no-interaction --no-progress --quiet
    in_plugin "$(image_for PHP "${2:?usage: $0 unit <php>}" CLI)" sh -ec 'php -v | head -1; vendor/bin/phpunit --display-deprecations --fail-on-deprecation'
    ;;
  phpcs)
    in_plugin "$COMPOSER" composer install --no-interaction --no-progress --quiet
    in_plugin "$PHP_84_CLI" vendor/bin/phpcs --report=full --report-summary
    ;;
  *)
    sed -n '3,9p' "$0" >&2
    exit 2
    ;;
esac
