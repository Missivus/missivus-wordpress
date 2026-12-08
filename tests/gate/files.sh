# Runs in the "files" service: see compose.yml.
set -eu
cd /var/www/html
php -d memory_limit=512M /usr/local/bin/wp --allow-root core download --version="$WP_VERSION" --quiet
wp --allow-root core verify-checksums
curl -fsSLo /tmp/woocommerce.zip "https://downloads.wordpress.org/plugin/woocommerce.$WC_VERSION.zip"
sha256sum /tmp/woocommerce.zip
if [ -n "${WC_SHA256:-}" ]; then echo "$WC_SHA256  /tmp/woocommerce.zip" | sha256sum -c -; fi
unzip -q /tmp/woocommerce.zip -d wp-content/plugins
mkdir -p wp-content/mu-plugins wp-content/plugins/missivus
cp -R /plugin/missivus.php /plugin/uninstall.php /plugin/readme.txt /plugin/src /plugin/languages wp-content/plugins/missivus/
cp /gate/mu-plugin.php wp-content/mu-plugins/gate.php
cp /gate/wp-config.php wp-config.php
cp /usr/local/bin/wp /shared/wp-cli.phar
cp /gate/gate.json /shared/gate.json
echo ok > /shared/scenario
chown -R 33:33 /var/www/html /shared
chmod 777 /shared
