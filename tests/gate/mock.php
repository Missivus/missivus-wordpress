<?php
/**
 * A stand-in for login.microsoftonline.com and graph.microsoft.com, over TLS because the transport
 * refuses anything else. /shared/scenario says how to answer; every request goes to the journal.
 *
 *     php mock.php <journal file>
 */

$gate    = json_decode( file_get_contents( '/shared/gate.json' ), true );
$journal = $argv[1];
$names   = array( 'login.mock.test', 'graph.mock.test', 'elsewhere.mock.test' );
$pem     = '/tmp/mock.pem';

file_put_contents( '/tmp/openssl.cnf', "[req]\ndistinguished_name=dn\n[dn]\n[san]\nsubjectAltName=DNS:" . gethostname() . ',DNS:' . implode( ',DNS:', $names ) . "\nbasicConstraints=CA:TRUE\n" );
$options = array( 'config' => '/tmp/openssl.cnf', 'x509_extensions' => 'san', 'digest_alg' => 'sha256', 'private_key_bits' => 2048 );
$key     = openssl_pkey_new( $options );
$cert    = openssl_csr_sign( openssl_csr_new( array( 'commonName' => 'missivus gate ' . basename( $journal ) ), $key, $options ), null, $key, 2, $options, random_int( 1, PHP_INT_MAX ) );
openssl_x509_export( $cert, $public );
openssl_pkey_export( $key, $private, null, $options );
file_put_contents( $pem, $public . $private );

$context = stream_context_create( array( 'ssl' => array( 'local_cert' => $pem ) ) );
$server  = stream_socket_server( 'tls://0.0.0.0:443', $errno, $error, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $context );
file_put_contents( $journal, '' );
chmod( $journal, 0666 );
file_put_contents( '/shared/ca.pem', $public, FILE_APPEND | LOCK_EX );

function answer( array $gate, $host, $path, $body ) {
	$scenario = trim( (string) file_get_contents( '/shared/scenario' ) );
	$json     = array( 'Content-Type: application/json' );
	$detail   = $gate['body'] . ' tenant ' . $gate['tenant'] . ' app ' . $gate['client'] . ' mailbox ' . $gate['mailbox'];

	if ( 'login.mock.test' === $host ) {
		if ( 'token-401' === $scenario ) {
			return array( 401, $json, json_encode( array(
				'error'             => 'invalid_client',
				'error_description' => 'AADSTS7000215: Invalid client secret ' . $gate['secret'] . ' provided. ' . $detail . ' You sent: ' . $body,
				'error_uri'         => 'https://login.mock.test/error?code=7000215',
			), JSON_UNESCAPED_SLASHES ) );
		}
		if ( 'straddle' === $scenario ) {
			// Byte 2,000, where the body is cut, falls between the two halves of the secret.
			$start = '{"error":"invalid_client","error_description":"AADSTS7000215 ';
			$half  = strpos( $gate['secret'], '~' );
			return array( 401, $json, $start . str_repeat( '.', 2000 - $half - strlen( $start ) ) . $gate['secret'] . str_repeat( '.', 500 ) . '"}' );
		}
		if ( 'screenshot' === $scenario ) {
			// For tools/wporg-assets: Microsoft's wording, with the example values and nothing else.
			return array( 401, $json, json_encode( array(
				'error'             => 'invalid_client',
				'error_description' => "AADSTS7000215: Invalid client secret provided. Ensure the secret being sent in the request is the client secret value, not the client secret ID, for a secret added to app '66666666-7777-8888-9999-000000000000'. Trace ID: 00000000-0000-0000-0000-000000000001 Correlation ID: 00000000-0000-0000-0000-000000000002 Timestamp: 2026-12-09 10:00:00Z",
				'error_codes'       => array( 7000215 ),
				'error_uri'         => 'https://login.microsoftonline.com/error?code=7000215',
			), JSON_UNESCAPED_SLASHES ) );
		}
		if ( 'redirect' === $scenario ) {
			return array( 307, array( 'Location: https://elsewhere.mock.test/token' ), '' );
		}
		if ( 'redirect-302' === $scenario ) {
			return array( 302, array( 'Location: https://elsewhere.mock.test/token' ), '' );
		}
		return array( 200, $json, json_encode( array( 'access_token' => $gate['token'], 'expires_in' => 3600 ) ) );
	}

	switch ( $scenario ) {
		case 'graph-403':
			return array( 403, $json, json_encode( array( 'error' => array( 'code' => 'ErrorAccessDenied', 'message' => $detail . ' Authorization: Bearer ' . $gate['token'] ) ) ) );
		case 'graph-500-html':
			return array( 500, array( 'Content-Type: text/html' ), '<html><script>1</script><h1>' . $detail . '</h1></html>' );
		case 'redirect-graph':
			return array( 302, array( 'Location: https://elsewhere.mock.test/send' ), '' );
		case 'upload-500':
			if ( '/upload' === strtok( $path, '?' ) ) {
				return array( 500, $json, json_encode( array( 'error' => array( 'code' => 'InternalServerError', 'message' => $detail ) ) ) );
			}
			if ( str_ends_with( $path, '/createUploadSession' ) ) {
				return array( 201, $json, json_encode( array( 'uploadUrl' => 'https://graph.mock.test/upload?x=' . $gate['upload'] ) ) );
			}
			return array( 201, $json, '{"id":"GATE-DRAFT"}' );
	}

	return array( 202, $json, '' );
}

while ( true ) {
	$client = @stream_socket_accept( $server, -1 );

	if ( ! $client ) {
		continue;
	}

	$head = '';
	while ( ! str_contains( $head, "\r\n\r\n" ) && false !== ( $line = fgets( $client ) ) ) {
		$head .= $line;
	}

	if ( ! preg_match( '/^(\S+) (\S+) /', $head, $request ) ) {
		fclose( $client );
		continue;
	}

	if ( preg_match( '/^Expect: 100-continue/mi', $head ) ) {
		fwrite( $client, "HTTP/1.1 100 Continue\r\n\r\n" );
	}

	$length = preg_match( '/^Content-Length: (\d+)/mi', $head, $m ) ? (int) $m[1] : 0;
	$body   = $length > 0 ? (string) stream_get_contents( $client, $length ) : '';
	$host   = preg_match( '/^Host: ([^\s:]+)/mi', $head, $m ) ? $m[1] : '';

	file_put_contents( $journal, $request[1] . ' ' . $host . $request[2] . ' ' . strlen( $body ) . "\n", FILE_APPEND );

	// What Graph was given, for the gate to inspect. Only in this scenario: the bodies hold canaries.
	if ( 'embed' === trim( (string) file_get_contents( '/shared/scenario' ) ) && str_ends_with( $request[2], '/sendMail' ) ) {
		file_put_contents( '/shared/embed-body', $body );
	}

	if ( 'down' !== trim( (string) file_get_contents( '/shared/scenario' ) ) ) {
		list( $status, $headers, $content ) = answer( $gate, $host, $request[2], $body );
		fwrite( $client, "HTTP/1.1 $status Mock\r\n" . implode( '', array_map( function ( $h ) {
			return $h . "\r\n";
		}, $headers ) ) . 'Content-Length: ' . strlen( $content ) . "\r\nConnection: close\r\n\r\n" . $content );
	}

	fclose( $client );
}
