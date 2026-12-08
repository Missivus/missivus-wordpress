#!/usr/bin/env bash
#
# The negative gate: a real WordPress with WooCommerce, a mock Microsoft that fails in every way we
# know, and a search for canaries everywhere an error could surface. Docker is the only dependency.
#
#     tests/gate/run.sh <php> <wordpress>                  8.3, 8.4 or 8.5; "latest" or 6.9.12
#     tests/gate/run.sh <php> <wordpress> --multisite
#     tests/gate/run.sh 8.2 latest --old-php               what happens below the minimum PHP
#
# MISSIVUS_TREE picks the commit (default HEAD); "worktree" includes uncommitted files.

set -euo pipefail
. "$(dirname "${BASH_SOURCE[0]}")/../lib.sh"

[ $# -ge 2 ] || { sed -n '3,12p' "${BASH_SOURCE[0]}" >&2; exit 2; }

GATE_WP_IMAGE="$(image_for WP "$1" APACHE)"
WP_VERSION="$2"
WC_SHA256=""
case "$WP_VERSION" in
  # The oldest WordPress we support, with the newest WooCommerce that runs on it.
  6.9.12) WC_VERSION=11.0.1 WC_SHA256=da189b6616c610d15a2106f93151dab81b78f83e075bcefce221ac0d00b4fa21 ;;
  latest)
    WP_VERSION="$(curl -fsS https://api.wordpress.org/core/version-check/1.7/ | grep -oE '"current":"[0-9.]+"' | sed -E '1!d; s/[^0-9.]//g')"
    WC_VERSION="$(curl -fsS 'https://api.wordpress.org/plugins/info/1.2/?action=plugin_information&request%5Bslug%5D=woocommerce&request%5Bfields%5D%5Bsections%5D=0&request%5Bfields%5D%5Bversions%5D=0' | sed -E 's/.*"slug":"woocommerce","version":"([0-9.]+)".*/\1/; q')"
    ;;
  *) echo "Unknown WordPress version '$WP_VERSION'" >&2; exit 2 ;;
esac
case "${3:-}" in
  "") mode=single ;;
  --multisite | --old-php) mode="${3#--}" ;;
  *) echo "Unknown option '$3'" >&2; exit 2 ;;
esac

GATE_WORK="$(mktemp -d "${RUNNER_TEMP:-${TMPDIR:-/tmp}}/missivus-gate.XXXXXX")"
export GATE_WORK GATE_WP_IMAGE WP_VERSION WC_VERSION WC_SHA256
project="missivus-gate-$$"
compose() { docker compose -p "$project" -f "$repo_root/tests/gate/compose.yml" "$@"; }
cleanup() {
  compose down -v --remove-orphans >/dev/null 2>&1 || true
  rm -rf "$GATE_WORK"
}
trap cleanup EXIT

export_tree "$GATE_WORK/plugin"
cp -R "$repo_root/tests/gate" "$GATE_WORK/gate"

# New canaries every time. Letters and digits only, so no encoding can hide one.
random() { od -An -N"$1" -tx1 /dev/urandom | tr -d ' \n'; }
guid() { local r; r="$(random 16)"; echo "${r:0:8}-${r:8:4}-4${r:13:3}-a${r:17:3}-${r:20:12}"; }
cat > "$GATE_WORK/gate/gate.json" <<JSON
{"tenant":"$(guid)","client":"$(guid)","mailbox":"msvbox$(random 5)@sender.test",
 "secret":"MSVSECA$(random 8)~MSVSECB$(random 8)","body":"MSVBODY$(random 8)","token":"MSVTOK$(random 12)",
 "upload":"MSVUPL$(random 8)","file":"msvfile$(random 6)","visitor":"msvvisitor$(random 6)"}
JSON
chmod -R a+rX "$GATE_WORK"

echo "Missivus ${MISSIVUS_TREE:-$(git -C "$repo_root" rev-parse --short HEAD)}, PHP $1, WordPress $WP_VERSION, WooCommerce $WC_VERSION, $mode"
compose up -d --quiet-pull wordpress > "$GATE_WORK/up.log" 2>&1 || { cat "$GATE_WORK/up.log"; compose logs files mock elsewhere; exit 2; }
compose logs --no-log-prefix files

status=0
compose exec -T -u www-data wordpress php /gate/gate.php "$mode" || status=$?

# What the web server printed, which is where error_log() goes on a site without a debug.log.
compose logs --no-log-prefix wordpress > "$GATE_WORK/server.log" 2>&1
if grep -E 'MSV(SEC|BODY|TOK|UPL)' "$GATE_WORK/server.log"; then
  echo "GATE FAILED: a canary is in the web server's output" >&2
  status=1
fi
exit "$status"
