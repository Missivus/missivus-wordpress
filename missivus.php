<?php
/**
 * Missivus — send WordPress email through the Microsoft Graph API.
 *
 * @package Missivus
 * @link    https://missivus.com
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 *
 * Plugin Name:       Missivus
 * Plugin URI:        https://missivus.com
 * Description:       Send all WordPress email through Microsoft 365 via the Graph API — application permissions and a shared mailbox; no SMTP, no user login, no paid add-on.
 * Version:           0.1.3
 * Requires at least: 6.9
 * Requires PHP:      8.3
 * Author:            Solvetus
 * Author URI:        https://solvetus.com
 * License:           GPLv3 or later
 * License URI:       https://www.gnu.org/licenses/gpl-3.0.html
 * Text Domain:       missivus
 * Domain Path:       /languages
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/*
 * Keep this file and uninstall.php parseable on PHP 7.4. WordPress refuses to activate the plugin on
 * a PHP older than "Requires PHP", but a copy over FTP or a PHP downgrade gets past that. Then
 * nothing else is loaded, and wp_mail() works as if the plugin were not there.
 */
if ( PHP_VERSION_ID < 80300 ) {
	$missivus_php_notice = static function () {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		echo '<div class="notice notice-error"><p>' . esc_html(
			sprintf(
				/* translators: %s: a PHP version number. */
				__( 'Missivus is not running: it needs PHP 8.3 or later, and this site runs PHP %s. Until PHP is upgraded, WordPress sends email with its own mailer and not through Microsoft 365.', 'missivus' ),
				PHP_VERSION
			)
		) . '</p></div>';
	};

	add_action( 'admin_notices', $missivus_php_notice );
	add_action( 'network_admin_notices', $missivus_php_notice );

	return;
}

define( 'MISSIVUS_VERSION', '0.1.3' );
define( 'MISSIVUS_PLUGIN_FILE', __FILE__ );

require_once __DIR__ . '/src/Autoloader.php';

Missivus\Autoloader::register();
Missivus\Plugin::boot();
