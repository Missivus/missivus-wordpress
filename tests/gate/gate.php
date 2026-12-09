<?php
/**
 * The negative gate. Makes sends fail in every way the mock knows, as every kind of visitor, then
 * looks for the canaries everywhere they could have ended up. Runs inside the WordPress container.
 *
 *     php gate.php single|multisite|old-php
 */

$gate     = json_decode( file_get_contents( '/shared/gate.json' ), true );
$failures = 0;
$checks   = 0;
$base     = 'http://localhost';
$log_file = '/var/www/html/wp-content/debug.log';

list( $secret_a, $rest ) = explode( '~', $gate['secret'] );

// Nobody but the administrator's own test may see these.
$private = array(
	'SECRET (first half)'  => $secret_a,
	'SECRET (second half)' => $rest,
	'BODY'                 => $gate['body'],
	'tenant ID'            => $gate['tenant'],
	'client ID'            => $gate['client'],
	'sender mailbox'       => strtok( $gate['mailbox'], '@' ),
	'access token'         => $gate['token'],
	'upload URL'           => $gate['upload'],
);
$secrets = array_intersect_key( $private, array_flip( array( 'SECRET (first half)', 'SECRET (second half)', 'access token', 'upload URL' ) ) );

// And the log must not have these either. (wp_mail_failed does: they are the caller's own arguments.)
$log_private = $private + array( 'attachment name' => $gate['file'], 'visitor address' => $gate['visitor'] );

function check( $ok, $what ) {
	global $failures, $checks;
	++$checks;
	if ( ! $ok ) {
		++$failures;
		echo "  FAIL  $what\n";
	}
	return $ok;
}

function clean( $text, array $needles, $where ) {
	foreach ( $needles as $name => $needle ) {
		$at = stripos( $text, $needle );
		check( false === $at, "$name found in $where" . ( false === $at ? '' : ': …' . preg_replace( '/\s+/', ' ', substr( $text, max( 0, $at - 80 ), 140 ) ) . '…' ) );
	}
}

function section( $title ) {
	echo "\n== $title\n";
}

function http( $who, $path, $post = null ) {
	global $base;
	$curl = curl_init( $base . $path );
	curl_setopt_array( $curl, array(
		CURLOPT_RETURNTRANSFER => true,
		CURLOPT_HEADER         => true,
		CURLOPT_TIMEOUT        => 120,
		CURLOPT_COOKIEJAR      => "/tmp/cookies-$who",
		CURLOPT_COOKIEFILE     => "/tmp/cookies-$who",
	) );
	if ( null !== $post ) {
		curl_setopt( $curl, CURLOPT_POSTFIELDS, http_build_query( $post ) );
	}
	$text   = (string) curl_exec( $curl );
	$status = curl_getinfo( $curl, CURLINFO_RESPONSE_CODE );
	unset( $curl );
	return array( $status, $text );
}

function wp( $arguments, $url = '' ) {
	$output = array();
	exec( 'cd /var/www/html && php -d memory_limit=512M -d display_errors=stderr /shared/wp-cli.phar ' . ( $url ? '--url=' . escapeshellarg( $url ) . ' ' : '' ) . $arguments . ' 2>&1', $output, $code );
	$output = implode( "\n", $output );
	if ( 0 !== $code ) {
		echo "wp $arguments\n$output\n";
		exit( 2 );
	}
	return $output;
}

function login( $who ) {
	http( $who, '/wp-login.php' );
	list( $status ) = http( $who, '/wp-login.php', array( 'log' => $who, 'pwd' => 'gate-' . $who, 'testcookie' => 1, 'wp-submit' => 1 ) );
	if ( 302 !== $status ) {
		echo "Could not log in as $who: $status\n";
		exit( 2 );
	}
}

function db() {
	static $db;
	return $db ? $db : $db = new mysqli( 'db', 'root', '', 'wordpress' );
}

function scenario( $name ) {
	file_put_contents( '/shared/scenario', $name );
	foreach ( db()->query( "SHOW TABLES LIKE '%options'" )->fetch_all() as $table ) {
		db()->query( "DELETE FROM `$table[0]` WHERE option_name LIKE '%missivus.token.%'" );
	}
}

function journal() {
	return substr_count( (string) file_get_contents( '/shared/journal' ), "\n" );
}

function debug_log() {
	global $log_file;
	return is_file( $log_file ) ? (string) file_get_contents( $log_file ) : '';
}

function references( $text ) {
	preg_match_all( '/reference: ([0-9a-f]{8})/', $text, $matches );
	return array_values( array_unique( $matches[1] ) );
}

function one_log_line( $reference, $where ) {
	check( 1 === preg_match_all( '/^.*\[missivus\] error: .*\(reference: ' . $reference . '[;)].*$/m', debug_log() ), "$where: reference $reference has exactly one log line" );
}

/** A leaky form was shown: it must hold the public message, its reference must be in the log. */
function leaky( $text, $where ) {
	global $private;
	clean( $text, $private, $where );
	check( str_contains( $text, 'GATE sent=false errors=1' ), "$where: the send failed and the error was shown" );
	$found = references( $text );
	if ( check( 1 === count( $found ), "$where: one reference" ) ) {
		one_log_line( $found[0], $where );
	}
}

function test_email( $who, $path = '/wp-admin/options-general.php?page=missivus' ) {
	list( , $page ) = http( $who, $path );
	$form = substr( $page, (int) strpos( $page, 'name="missivus_send_test"' ) );
	check( 1 === preg_match( '/name="_wpnonce" value="([0-9a-f]+)"/', $form, $nonce ), "$who: the test form is on the page" );
	return http( $who, $path, array( 'missivus_send_test' => 1, '_wpnonce' => isset( $nonce[1] ) ? $nonce[1] : '', 'missivus_test_recipient' => 'inbox@gate.test' ) );
}

function notice( $page ) {
	return preg_match( '/<div class="notice notice-(?:error|success)"><p>(.*?)<\/p><\/div>/s', $page, $m ) ? html_entity_decode( $m[1], ENT_QUOTES ) : '';
}

function mailpit( &$count = null ) {
	$list  = json_decode( file_get_contents( 'http://mailpit:8025/api/v1/messages?limit=500' ), true );
	$count = $list['total'];
	$text  = '';
	foreach ( $list['messages'] as $message ) {
		$text .= file_get_contents( 'http://mailpit:8025/api/v1/message/' . $message['ID'] );
		$text .= file_get_contents( 'http://mailpit:8025/api/v1/message/' . $message['ID'] . '/raw' );
	}
	return $text;
}

function database( array $needles, $skip_option = '' ) {
	$rows = 0;
	foreach ( db()->query( 'SHOW TABLES' )->fetch_all() as $table ) {
		foreach ( db()->query( "SELECT * FROM `$table[0]`" ) as $row ) {
			++$rows;
			$option = isset( $row['option_name'] ) ? $row['option_name'] : '';
			if ( '' !== $skip_option && $skip_option === $option ) {
				continue;
			}
			$look = $needles;
			if ( str_contains( $option, '_transient_missivus.token.' ) ) {
				unset( $look['access token'] ); // Where the live token is cached. Accepted: docs/SECURITY.md, 8.
			}
			$text = implode( "\n", array_map( 'strval', $row ) );
			foreach ( $look as $name => $needle ) {
				if ( false !== stripos( $text, $needle ) ) {
					check( false, "$name found in the database: $table[0] " . ( $option ? $option : substr( $text, 0, 60 ) ) );
				}
			}
		}
	}
	check( $rows > 100, 'the database was read' );
	echo "  $rows rows read\n";
}

function finish() {
	global $checks, $failures;
	echo "\n" . ( $failures ? "GATE FAILED: $failures of $checks checks" : "GATE PASSED: $checks checks" ) . "\n";
	exit( $failures ? 1 : 0 );
}

// ---------------------------------------------------------------------------------------------
echo 'PHP ' . PHP_VERSION . "\n";
wp( 'core install --url=http://localhost --title=Gate --admin_user=administrator --admin_password=gate-administrator --admin_email=owner@gate.test --skip-email' );
echo 'WordPress ' . wp( 'core version' ) . "\n";

if ( 'old-php' === $argv[1] ) {
	check( PHP_VERSION_ID < 80300, 'this run is for a PHP older than 8.3' );
	exec( 'cd /var/www/html && php /shared/wp-cli.phar plugin activate missivus 2>&1', $refused, $code );
	check( 0 !== $code, 'WordPress refuses to activate the plugin' );
	echo '  ' . implode( ' ', $refused ) . "\n";
	wp( "option update active_plugins '[\"missivus/missivus.php\"]' --format=json" );
	wp( "option update missivus_settings '{\"enabled\":true}' --format=json" );
	wp( 'user create editor editor@gate.test --role=editor --user_pass=gate-editor' );
	login( 'administrator' );
	login( 'editor' );

	list( $status, $page ) = http( 'anonymous', '/' );
	check( 200 === $status && ! str_contains( $page, 'Missivus' ), 'the front page works and says nothing' );
	list( $status, $page ) = http( 'administrator', '/wp-admin/' );
	check( 200 === $status && str_contains( $page, 'Missivus is not running: it needs PHP 8.3' ), 'the administrator sees the notice' );
	list( $status, $page ) = http( 'editor', '/wp-admin/' );
	check( 200 === $status && ! str_contains( $page, 'Missivus' ), 'the editor does not' );
	check( str_contains( wp( "eval 'gate_leaky_form();'" ), 'GATE sent=true errors=0' ), 'wp_mail() works' );
	mailpit( $count );
	check( 1 === $count && 0 === journal(), 'through the stock mailer, not through Graph' );
	check( ! str_contains( debug_log(), 'Fatal' ), 'no fatal error' );
	finish();
}

$patched = array( '8.3' => '8.3.37', '8.4' => '8.4.28', '8.5' => '8.5.13' )[ PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION ];
if ( version_compare( PHP_VERSION, $patched, '<' ) ) {
	echo "PHP is older than $patched, the first patched release of its branch\n";
	exit( 2 );
}

if ( 'multisite' === $argv[1] ) {
	wp( 'core multisite-convert --skip-config' );
	touch( '/shared/multisite' );
	file_put_contents( '/var/www/html/.htaccess', "RewriteEngine On\nRewriteBase /\nRewriteRule ^index\\.php$ - [L]\nRewriteRule ^([_0-9a-zA-Z-]+/)?wp-admin$ $1wp-admin/ [R=301,L]\nRewriteCond %{REQUEST_FILENAME} -f [OR]\nRewriteCond %{REQUEST_FILENAME} -d\nRewriteRule ^ - [L]\nRewriteRule ^([_0-9a-zA-Z-]+/)?(wp-(content|admin|includes).*) $2 [L]\nRewriteRule ^([_0-9a-zA-Z-]+/)?(.*\\.php)$ $2 [L]\nRewriteRule . index.php [L]\n" );
	wp( 'site create --slug=sub --title=Sub --email=owner@gate.test' );
	$sub = 'http://localhost/sub/';
	wp( 'plugin activate missivus', $sub );
	wp( "option update missivus_settings '{\"enabled\":true}' --format=json", $sub );
	wp( 'user create subadmin subadmin@gate.test --role=administrator --user_pass=gate-subadmin', $sub );
	login( 'administrator' );
	login( 'subadmin' );
	scenario( 'token-401' );

	section( 'Multisite, credentials in wp-config.php' );
	$path = '/sub/wp-admin/options-general.php?page=missivus';

	list( $status, $page ) = test_email( 'subadmin', $path );
	clean( $page, $private, 'the test result of a subsite administrator' );
	$found = references( notice( $page ) );
	if ( check( 200 === $status && 1 === count( $found ), 'the subsite administrator gets a reference' ) ) {
		one_log_line( $found[0], 'subsite administrator' );
	}
	$before = journal();
	list( , $page ) = test_email( 'administrator', $path );
	clean( $page, $secrets, 'the test result of a super administrator' );
	check( journal() > $before && str_contains( notice( $page ), 'AADSTS7000215' ) && str_contains( notice( $page ), $gate['body'] ), 'the super administrator sees the full error' );

	clean( debug_log(), $log_private, 'debug.log' );
	database( $private );

	section( 'Multisite uninstall' );
	wp( 'site create --slug=third --title=Third --email=owner@gate.test' ); // Missivus never used here.
	$settings_rows = function () {
		$rows = 0;
		foreach ( db()->query( "SHOW TABLES LIKE '%options'" )->fetch_all() as $table ) {
			$rows += db()->query( "SELECT 1 FROM `$table[0]` WHERE option_name = 'missivus_settings'" )->num_rows;
		}
		return $rows;
	};
	wp( "option update missivus_settings '{\"enabled\":true}' --format=json" );
	$before = $settings_rows();
	wp( 'plugin deactivate missivus', $sub );
	wp( 'plugin uninstall missivus --deactivate --skip-delete' );
	check( $before >= 2 && 0 === $settings_rows(), "uninstall leaves no settings on any site ($before before, " . $settings_rows() . ' after)' );
	finish();
}

wp( 'plugin activate woocommerce missivus' );
echo 'WooCommerce ' . wp( "eval 'echo WC_VERSION;'" ) . "\n";
wp( "option update missivus_settings '{\"enabled\":true}' --format=json" );
wp( 'option update users_can_register 1' );

$roles = array( 'subscriber', 'editor', 'shop_manager', 'administrator' );
foreach ( $roles as $role ) {
	if ( 'administrator' !== $role ) {
		wp( "user create $role $role@gate.test --role=$role --user_pass=gate-$role" );
	}
	login( $role );
}
http( 'administrator', '/wp-admin/' ); // WooCommerce sends the first visit after activation to its setup wizard.

section( 'The rig works: a send the mock accepts' );
scenario( 'ok' );
$before = journal();
list( , $text ) = http( 'anonymous', '/?gate=form' );
check( str_contains( $text, 'GATE sent=true errors=0' ) && journal() === $before + 2, 'sent, with one token and one send request' );
list( , $page ) = test_email( 'administrator' );
check( str_contains( notice( $page ), 'Test email sent to inbox@gate.test' ), 'the test email reports success' );

section( 'A careless form plugin, every failure, every role' );
$runs = array(
	'token-401'      => 'form',
	'straddle'       => 'form',
	'graph-403'      => 'form',
	'graph-500-html' => 'form',
	'upload-500'     => 'attachment',
	'redirect'       => 'form',
	'redirect-302'   => 'form',
	'redirect-graph' => 'form',
	'down'           => 'form',
);
foreach ( array_merge( array( 'anonymous' ), $roles ) as $who ) {
	foreach ( $runs as $name => $mode ) {
		scenario( $name );
		$before = journal();
		list( , $text ) = http( $who, 'down' === $name || 'token-401' === $name ? "/wp-admin/admin-ajax.php?action=gate&gate=$mode" : "/?gate=$mode" );
		leaky( $text, "$name as $who" );
		check( journal() > $before, "$name as $who: the mock was asked" );
	}
	scenario( 'ok' );
	foreach ( array( 'throwable', 'unreadable' ) as $mode ) {
		list( , $text ) = http( $who, "/?gate=$mode" );
		leaky( $text, "$mode as $who" );
	}
	echo "  $who done\n";
}
check( str_contains( debug_log(), 'uploading attachment 1 (.pdf) failed' ) && str_contains( debug_log(), 'attachment 1 (.pdf) is not readable' ), 'the log refers to an attachment by position and extension' );
check( str_contains( debug_log(), 'unexpected Error at gate.php' ), 'the log names the class and line of an unexpected error' );

section( 'Embedded images' );
scenario( 'embed' );
list( , $text ) = http( 'anonymous', '/?gate=embed' );
check( str_contains( $text, 'GATE sent=true errors=0' ), 'an email with an embedded image is sent' );
$sent  = json_decode( (string) @file_get_contents( '/shared/embed-body' ), true );
$embed = isset( $sent['message']['attachments'][0] ) ? $sent['message']['attachments'][0] : array();
check( true === ( $embed['isInline'] ?? null ) && 'gatelogo' === ( $embed['contentId'] ?? null ), 'Graph gets it inline, under its Content-ID' );
check( 'image/png' === ( $embed['contentType'] ?? null ) && $gate['file'] . '.png' === ( $embed['name'] ?? null ), 'with its type and name' );
check( isset( $embed['contentBytes'] ) && base64_decode( $embed['contentBytes'] ) === "\x89PNG\r\n\x1a\n" . str_repeat( 'gate-embed ', 100 ), 'and its exact bytes' );
check( str_contains( (string) ( $sent['message']['body']['content'] ?? '' ), 'cid:gatelogo' ) && 'HTML' === ( $sent['message']['body']['contentType'] ?? '' ), 'the HTML body refers to it' );
scenario( 'ok' );
list( , $text ) = http( 'anonymous', '/?gate=embed-unreadable' );
check( str_contains( $text, 'GATE sent=true errors=0' ), 'an unreadable embed does not stop the email' );
check( str_contains( debug_log(), 'embed 1 (.png) is not readable and was skipped' ), 'the log says so, by position and extension' );
foreach ( array( 'token-401' => 'embed', 'graph-403' => 'embed', 'upload-500' => 'embed-large' ) as $name => $mode ) {
	scenario( $name );
	list( , $text ) = http( 'anonymous', "/?gate=$mode" );
	leaky( $text, "$name with an embedded image" ); // The file name is checked in debug.log below; wp_mail_failed carries the caller's own arguments, as in core.
}
check( str_contains( debug_log(), 'embed 1 (.png) is 3 MB or larger and was sent as an ordinary attachment' ), 'a large embed goes as an attachment, and the log says so' );

section( 'Redirects' );
check( '' === file_get_contents( '/shared/elsewhere' ), 'the host the redirects point to was never contacted: ' . file_get_contents( '/shared/elsewhere' ) );
$curl = curl_init( 'https://elsewhere.mock.test/control' );
curl_setopt_array( $curl, array( CURLOPT_CAINFO => '/shared/ca.pem', CURLOPT_RETURNTRANSFER => true ) );
curl_exec( $curl );
check( str_contains( file_get_contents( '/shared/elsewhere' ), '/control' ), 'although it was reachable' );

section( 'A wp_mail_failed listener that throws' );
scenario( 'token-401' );
list( $status, $text ) = http( 'anonymous', '/?gate=listener' );
check( 500 === $status, 'it is still fatal, as with the core mailer' );
clean( $text, $private, 'the fatal error page' );
check( str_contains( debug_log(), 'listener: The email could not be sent.' ), 'the fatal error is in the log, and scanned below' );

section( 'WordPress core emails' );
foreach ( array(
	'lost password' => array( 'anonymous', '/wp-login.php?action=lostpassword', array( 'user_login' => 'subscriber', 'wp-submit' => 1 ) ),
	'registration'  => array( 'anonymous', '/wp-login.php?action=register', array( 'user_login' => 'newcomer', 'user_email' => 'newcomer@gate.test', 'wp-submit' => 1 ) ),
) as $name => $request ) {
	$known = references( debug_log() );
	list( , $text ) = http( ...$request );
	clean( $text, $private, "the $name page" );
	check( count( references( debug_log() ) ) > count( $known ), "$name: the failed send is in the log" );
}
$known = references( debug_log() );
clean( wp( 'user update subscriber --user_email=changed@gate.test' ), $private, 'WP-CLI output of an email change' );
check( count( references( debug_log() ) ) > count( $known ), 'email change: the failed send is in the log' );

section( 'WooCommerce' );
list( , $text ) = http( 'shop_manager', '/?gate=order' );
check( 1 === preg_match( '/GATE order=(\d+)/', $text, $order ), 'an order was placed' );
wp( 'option update woocommerce_feature_deferred_transactional_emails_enabled yes' );
list( , $text ) = http( 'anonymous', '/?gate=order' );
check( 1 === preg_match( '/GATE order=(\d+)/', $text, $deferred ), 'an order with deferred emails was placed' );
$queued = (int) db()->query( "SELECT COUNT(*) FROM wp_actionscheduler_actions WHERE status = 'pending' AND hook = 'woocommerce_send_queued_transactional_email'" )->fetch_row()[0];
check( $queued > 0, 'its emails are queued in Action Scheduler' );
clean( wp( 'action-scheduler run --force' ), $private, 'Action Scheduler output' );
foreach ( array( $order[1], $deferred[1] ) as $id ) {
	$notes = implode( "\n", array_column( db()->query( 'SELECT comment_content FROM wp_comments WHERE comment_post_ID = ' . (int) $id )->fetch_all(), 0 ) );
	if ( check( count( references( $notes ) ) > 0, "order $id: WooCommerce wrote the failure into an order note" ) ) {
		one_log_line( references( $notes )[0], "order $id" );
	}
	list( $status, $page ) = http( 'shop_manager', "/wp-admin/admin.php?page=wc-orders&action=edit&id=$id" );
	check( 200 === $status && count( references( $page ) ) > 0, "order $id: the shop manager sees the note" );
	clean( $page, $private, "order $id, as shop_manager" );
}
$wc_log = '';
foreach ( glob( '/var/www/html/wp-content/uploads/wc-logs/*.log' ) as $file ) {
	$wc_log .= file_get_contents( $file );
}
check( count( references( $wc_log ) ) > 0, 'WooCommerce wrote the failure into its log' );
clean( $wc_log, $private, 'the WooCommerce logs' );

section( 'WP-CLI and cron' );
leaky( wp( "eval 'gate_leaky_form();'" ), 'WP-CLI' );
wp( 'cron event schedule gate_cron now' );
leaky( wp( 'cron event run gate_cron' ), 'cron output' );

section( 'Screens' );
foreach ( $roles as $role ) {
	foreach ( array( '/wp-admin/', '/wp-admin/options-general.php?page=missivus', '/wp-admin/admin.php?page=wc-status&tab=logs', '/wp-admin/site-health.php', '/wp-json/wp/v2/settings' ) as $path ) {
		list( $status, $page ) = http( $role, $path );
		clean( $page, $private, "$path as $role" );
		if ( str_contains( $path, 'page=missivus' ) ) {
			check( ( 'administrator' === $role ) === str_contains( $page, 'missivus_test_recipient' ), "$role: access to the settings page ($status)" );
		}
		if ( str_contains( $path, 'site-health' ) ) {
			check( ( 'administrator' === $role ) === ( 200 === $status && str_contains( $page, 'November 2026 security fixes' ) ), "$role: the Site Health line ($status)" );
		}
	}
}

section( 'Send test email' );
$before = journal();
foreach ( array( 'anonymous', 'subscriber', 'editor', 'shop_manager', 'administrator' ) as $who ) {
	list( $status, $page ) = http( $who, '/wp-admin/options-general.php?page=missivus', array( 'missivus_send_test' => 1, 'missivus_test_recipient' => 'inbox@gate.test' ) );
	check( 200 !== $status && '' === notice( $page ), "$who without a nonce is refused ($status)" );
	clean( $page, $private, "the refusal shown to $who" );
}
check( journal() === $before, 'none of them caused a request' );

foreach ( array(
	'token-401'      => array( 'AADSTS7000215', 'HTTP 401', 'error?code=7000215', $gate['body'] ),
	'straddle'       => array( 'AADSTS7000215', 'truncated' ),
	'graph-403'      => array( 'ErrorAccessDenied', 'HTTP 403', $gate['body'] ),
	'graph-500-html' => array( 'HTTP 500', $gate['body'] ),
	'redirect'       => array( 'HTTP 307' ),
	'redirect-302'   => array( 'HTTP 302' ),
	'redirect-graph' => array( 'HTTP 302' ),
	'down'           => array( 'cURL error' ),
) as $name => $expected ) {
	scenario( $name );
	list( , $page ) = test_email( 'administrator' );
	clean( $page, $secrets, "the administrator's test result ($name)" );
	foreach ( $expected as $text ) {
		check( str_contains( notice( $page ), $text ), "$name: the administrator's test result shows \"$text\": " . notice( $page ) );
	}
	if ( 'token-401' === $name ) {
		echo '  ' . notice( $page ) . "\n";
	}
}
check( 1 === substr_count( file_get_contents( '/shared/elsewhere' ), "\n" ), 'still nothing but the control request at the redirect target' );

section( 'Fallback on: the stock mailer sends' );
wp( "option update missivus_settings '{\"enabled\":true,\"fallback_to_wp_mail\":true}' --format=json" );
scenario( 'token-401' );
mailpit( $count );
list( , $text ) = http( 'anonymous', '/?gate=form' );
clean( $text, $private, 'the form with fallback on' );
$mail = mailpit( $after );
check( str_contains( $text, 'GATE sent=true errors=1' ) && $after === $count + 1, 'the failure is announced and the email goes out' );
clean( $mail, $private, 'the emails sent' );

section( 'debug.log' );
clean( debug_log(), $log_private, 'debug.log' );
preg_match( '/^.*\[missivus\] error: .*AADSTS.*$/m', debug_log(), $line );
echo '  ' . count( references( debug_log() ) ) . " references, for example:\n  " . ( $line ? $line[0] : '' ) . "\n";

section( 'Database, credentials in wp-config.php' );
database( $private );

section( 'Credentials in the database' );
touch( '/shared/settings-in-database' );
wp( 'option update missivus_settings ' . escapeshellarg( json_encode( array(
	'enabled'        => true,
	'tenant_id'      => $gate['tenant'],
	'client_id'      => $gate['client'],
	'client_secret'  => $gate['secret'],
	'sender_mailbox' => $gate['mailbox'],
) ) ) . ' --format=json' );
foreach ( array( 'token-401', 'graph-403' ) as $name ) {
	scenario( $name );
	list( , $text ) = http( 'anonymous', '/?gate=form' );
	leaky( $text, "$name, credentials in the database" );
	list( , $page ) = test_email( 'administrator' );
	clean( $page, $secrets, 'the settings page with the credentials in the database' );
	check( str_contains( notice( $page ), $gate['body'] ), "$name: the administrator's test result is complete" );
}
// A settings notice appears once: core's options-head.php prints them on every Settings page.
list( , $page ) = http( 'administrator', '/wp-admin/options-general.php?page=missivus' );
$form = substr( $page, 0, (int) strpos( $page, 'name="missivus_send_test"' ) );
check( 1 === preg_match( '/name="_wpnonce" value="([0-9a-f]+)"/', $form, $nonce ), 'the settings form is on the page' );
list( $status ) = http( 'administrator', '/wp-admin/options.php', array(
	'option_page'       => 'missivus',
	'action'            => 'update',
	'_wpnonce'          => isset( $nonce[1] ) ? $nonce[1] : '',
	'_wp_http_referer'  => '/wp-admin/options-general.php?page=missivus',
	'missivus_settings' => array( 'enabled' => '1', 'client_id' => 'not-a-guid' ),
) );
list( , $page ) = http( 'administrator', '/wp-admin/options-general.php?page=missivus&settings-updated=true' );
check( 302 === $status && 1 === substr_count( $page, 'must be a GUID.' ), 'a settings notice appears once (' . substr_count( $page, 'must be a GUID.' ) . ')' );
list( , $page ) = http( 'administrator', '/wp-admin/options.php' );
// Core prints every string option here; the cached token is an array, shown as SERIALIZED DATA: docs/SECURITY.md, 8.
check( str_contains( $page, 'missivus.token.' ), 'the cached token is listed on /wp-admin/options.php' );
clean( $page, $secrets, '/wp-admin/options.php' );
clean( debug_log(), $log_private, 'debug.log' );
database( $private, 'missivus_settings' );

finish();
