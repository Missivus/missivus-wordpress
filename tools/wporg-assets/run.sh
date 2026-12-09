#!/usr/bin/env bash
#
# Renders the WordPress.org assets into .wordpress-org/: the icon and banner from HTML, and the
# screenshots from a real WordPress in Docker, with the gate's rig and mock. Example values only:
# no real tenant, application, mailbox or secret is ever involved.
#
#     tools/wporg-assets/run.sh
#
# Needs Fraunces 600 from missivus-COM-www, or MISSIVUS_FONTS pointing at a folder holding
# fraunces-latin-600-normal.woff2. The font is used to render; it is not published.

set -euo pipefail
. "$(dirname "${BASH_SOURCE[0]}")/../../tests/lib.sh"

fonts="${MISSIVUS_FONTS:-$repo_root/../missivus-COM-www/public/fonts}"
[ -f "$fonts/fraunces-latin-600-normal.woff2" ] || { echo "No fraunces-latin-600-normal.woff2 in $fonts" >&2; exit 2; }
out="$repo_root/.wordpress-org"
mkdir -p "$out"

GATE_WORK="$(mktemp -d "${TMPDIR:-/tmp}/missivus-assets.XXXXXX")"
GATE_WP_IMAGE="$WP_83_APACHE"
WP_VERSION="$(curl -fsS https://api.wordpress.org/core/version-check/1.7/ | grep -oE '"current":"[0-9.]+"' | sed -E '1!d; s/[^0-9.]//g')"
WC_VERSION="$(curl -fsS 'https://api.wordpress.org/plugins/info/1.2/?action=plugin_information&request%5Bslug%5D=woocommerce&request%5Bfields%5D%5Bsections%5D=0&request%5Bfields%5D%5Bversions%5D=0' | sed -E 's/.*"slug":"woocommerce","version":"([0-9.]+)".*/\1/; q')"
WC_SHA256=""
export GATE_WORK GATE_WP_IMAGE WP_VERSION WC_VERSION WC_SHA256
project="missivus-assets-$$"
compose() { docker compose -p "$project" -f "$repo_root/tests/gate/compose.yml" "$@"; }
cleanup() {
  compose down -v --remove-orphans >/dev/null 2>&1 || true
  rm -rf "$GATE_WORK"
}
trap cleanup EXIT

export_tree "$GATE_WORK/plugin"
cp -R "$repo_root/tests/gate" "$GATE_WORK/gate"
tenant=11111111-2222-3333-4444-555555555555
client=66666666-7777-8888-9999-000000000000
cat > "$GATE_WORK/gate/gate.json" <<JSON
{"tenant":"$tenant","client":"$client","mailbox":"noreply@example.com","secret":"example-secret-value",
 "body":"","token":"example-token","upload":"","file":"","visitor":""}
JSON
chmod -R a+rX "$GATE_WORK"
mkdir -m 777 "$GATE_WORK/node"

echo "Missivus ${MISSIVUS_TREE:-$(git -C "$repo_root" rev-parse --short HEAD)}, WordPress $WP_VERSION"
compose up -d --quiet-pull wordpress > "$GATE_WORK/up.log" 2>&1 || { cat "$GATE_WORK/up.log"; exit 2; }
in_wp() { compose exec -T -u www-data wordpress "$@"; }
wp() { in_wp php /shared/wp-cli.phar --path=/var/www/html "$@"; }

wp core install --url=http://localhost --title='Example Site' --admin_user=admin \
  --admin_password=example-password --admin_email=admin@example.com --skip-email
wp plugin activate missivus
in_wp touch /shared/settings-in-database
wp option update missivus_settings --format=json \
  "{\"enabled\":true,\"tenant_id\":\"$tenant\",\"client_id\":\"$client\",\"client_secret\":\"example-secret-value\",\"sender_mailbox\":\"noreply@example.com\"}"

# The npm package, once, with a network; the captures run without one, beside WordPress.
docker run --rm -u "$(id -u):$(id -g)" -e HOME=/tmp -v "$GATE_WORK/node:/node" -w /node "$PLAYWRIGHT" \
  npm install --no-audit --no-fund --silent playwright-core@1.63.0
pw() {
  docker run --rm -u "$(id -u):$(id -g)" -e HOME=/tmp --network "container:$(compose ps -q wordpress)" \
    -v "$GATE_WORK/node:/node:ro" -v "$repo_root/tools/wporg-assets:/assets:ro" -v "$fonts:/fonts:ro" \
    -v "$out:/out" "$PLAYWRIGHT" node /assets/capture.mjs "$@"
}

pw art
pw saved 1
in_wp sh -c 'echo screenshot > /shared/scenario'
pw test 2
in_wp rm /shared/settings-in-database # The credentials now come from wp-config.php constants.
pw page 3

ls -l "$out"
