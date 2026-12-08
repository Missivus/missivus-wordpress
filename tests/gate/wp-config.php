<?php
$gate = json_decode( file_get_contents( '/shared/gate.json' ), true );

define( 'DB_NAME', 'wordpress' );
define( 'DB_USER', 'root' );
define( 'DB_PASSWORD', '' );
define( 'DB_HOST', 'db' );
define( 'DB_CHARSET', 'utf8mb4' );
define( 'DB_COLLATE', '' );
define( 'WP_DEBUG', true );
define( 'WP_DEBUG_LOG', true );
define( 'WP_DEBUG_DISPLAY', false );
define( 'DISABLE_WP_CRON', true );
define( 'AUTOMATIC_UPDATER_DISABLED', true );
define( 'WP_HTTP_BLOCK_EXTERNAL', true );
define( 'WP_ACCESSIBLE_HOSTS', '*.mock.test,localhost' );

// The worst case for the log: the endpoints are constants either way, the credentials by choice.
define( 'MISSIVUS_LOGIN_BASE_URL', 'https://login.mock.test' );
define( 'MISSIVUS_GRAPH_BASE_URL', 'https://graph.mock.test' );

if ( ! file_exists( '/shared/settings-in-database' ) ) {
	define( 'MISSIVUS_TENANT_ID', $gate['tenant'] );
	define( 'MISSIVUS_CLIENT_ID', $gate['client'] );
	define( 'MISSIVUS_CLIENT_SECRET', $gate['secret'] );
	define( 'MISSIVUS_SENDER', $gate['mailbox'] );
}

if ( file_exists( '/shared/multisite' ) ) {
	define( 'MULTISITE', true );
	define( 'SUBDOMAIN_INSTALL', false );
	define( 'DOMAIN_CURRENT_SITE', 'localhost' );
	define( 'PATH_CURRENT_SITE', '/' );
	define( 'SITE_ID_CURRENT_SITE', 1 );
	define( 'BLOG_ID_CURRENT_SITE', 1 );
}

$table_prefix = 'wp_';

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ . '/' );
}

require_once ABSPATH . 'wp-settings.php';
