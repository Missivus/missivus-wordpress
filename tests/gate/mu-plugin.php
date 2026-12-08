<?php
/**
 * The gate's own plugin: trusts the mock's certificate, sends stock mail to Mailpit, and plays a
 * careless form plugin that shows visitors everything wp_mail_failed gives it.
 */

add_filter( 'http_request_args', function ( $args, $url ) {
	if ( str_ends_with( (string) wp_parse_url( $url, PHP_URL_HOST ), '.mock.test' ) ) {
		$args['sslcertificates'] = '/shared/ca.pem';
	}
	return $args;
}, 10, 2 );

add_action( 'phpmailer_init', function ( $mailer ) {
	$mailer->isSMTP();
	$mailer->Host     = 'mailpit';
	$mailer->Port     = 1025;
	$mailer->SMTPAuth = false;
} );

// The stock mailer's default From is wordpress@localhost, which PHPMailer refuses.
add_filter( 'wp_mail_from', function ( $from ) {
	return 'wordpress@localhost' === $from ? 'site@gate.test' : $from;
} );

function gate_leaky_form( $mode = '' ) {
	$gate        = json_decode( file_get_contents( '/shared/gate.json' ), true );
	$errors      = array();
	$attachments = array();

	add_action( 'wp_mail_failed', function ( $error ) use ( &$errors, $mode ) {
		$errors[] = $error;
		if ( 'listener' === $mode ) {
			throw new Exception( 'listener: ' . $error->get_error_message() );
		}
	} );

	if ( 'throwable' === $mode ) {
		add_filter( 'wp_mail_from', function () use ( $gate ) {
			throw new Error( 'filter broke: ' . $gate['body'] );
		} );
	}

	if ( 'attachment' === $mode ) {
		$path = get_temp_dir() . $gate['file'] . '.pdf';
		file_put_contents( $path, str_repeat( 'x', 4 * MB_IN_BYTES ) );
		$attachments = array( $path );
	}

	if ( 'unreadable' === $mode ) {
		$attachments = array( '/srv/' . $gate['file'] . '/' . $gate['file'] . '.pdf' );
	}

	$sent = wp_mail( 'inbox@gate.test', 'Gate', 'Hello', array( 'From: V <' . $gate['visitor'] . '@visitor.test>' ), $attachments );

	echo 'GATE sent=' . var_export( $sent, true ) . ' errors=' . count( $errors ) . "\n";
	foreach ( $errors as $error ) {
		echo $error->get_error_message() . "\n" . print_r( $error, true );
	}
}

function gate_order() {
	$order = wc_create_order();
	$order->set_billing_email( 'buyer@gate.test' );
	$order->save();
	$order->update_status( 'processing' );
	echo 'GATE order=' . (int) $order->get_id() . "\n";
}

function gate_request() {
	// phpcs:disable
	header( 'Content-Type: text/plain' );
	'order' === $_REQUEST['gate'] ? gate_order() : gate_leaky_form( $_REQUEST['gate'] );
	exit;
}

add_action( 'template_redirect', function () {
	if ( isset( $_REQUEST['gate'] ) ) {
		gate_request();
	}
} );
add_action( 'gate_cron', 'gate_leaky_form', 10, 0 );
add_action( 'wp_ajax_gate', 'gate_request' );
add_action( 'wp_ajax_nopriv_gate', 'gate_request' );
