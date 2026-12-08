<?php
/**
 * What a failed send tells whom: wp_mail_failed is public, the log gets one safe line.
 *
 * @package Missivus\Tests
 */

// phpcs:ignoreFile -- tests.

namespace Missivus\Tests\Unit;

use Missivus\Tests\Support\MissivusTestCase;

class ErrorBoundaryTest extends MissivusTestCase {

	const TENANT = '11111111-1111-1111-1111-111111111111';
	const CLIENT = '22222222-2222-2222-2222-222222222222';
	const SENDER = 'noreply@example.com';
	const BODY   = 'BODYCANARY9';

	private function entraBody() {
		return json_encode(
			array(
				'error'             => 'invalid_client',
				'error_description' => 'AADSTS7000215: Invalid client secret for app ' . self::CLIENT . ' in ' . self::TENANT . ' ' . self::BODY,
			)
		);
	}

	private function failure() {
		$fired = \WpTestState::firedActions( 'wp_mail_failed' );
		$this->assertCount( 1, $fired );

		return $fired[0][0];
	}

	private function assertPublic( \WP_Error $error ) {
		$this->assertMatchesRegularExpression(
			'/^The email could not be sent\. .*PHP error log \(reference: [0-9a-f]{8}\)\.$/',
			$error->get_error_message()
		);
	}

	private function assertNamesNobody( $text ) {
		foreach ( array( self::TENANT, self::CLIENT, self::SENDER, rawurlencode( self::SENDER ), self::SECRET, self::BODY ) as $value ) {
			$this->assertStringNotContainsString( $value, $text );
		}
	}

	private function tempFile( $name, $bytes ) {
		$dir = sys_get_temp_dir() . '/missivus-' . bin2hex( random_bytes( 4 ) );
		mkdir( $dir );
		file_put_contents( $dir . '/' . $name, $bytes );

		return $dir . '/' . $name;
	}

	public function testWpMailFailedCarriesOnlyThePublicMessage() {
		$this->configure();
		list( $mailer, $http ) = $this->makeMailer();
		$http->queueResponse( 401, $this->entraBody() );

		$atts = $this->atts();
		$this->assertFalse( $mailer->handle( null, $atts ) );

		$error = $this->failure();
		$data  = $error->get_error_data();

		$this->assertPublic( $error );
		$this->assertSame( array_merge( array_keys( $atts ), array( 'missivus_reference' ) ), array_keys( $data ) );
		$this->assertStringContainsString( $data['missivus_reference'], $error->get_error_message() );
		$this->assertNamesNobody( print_r( $error, true ) );
	}

	public function testTheLogLineHasTheSameReferenceAndTheAadstsCodeButNoBody() {
		$this->configure();
		list( $mailer, $http, , $logger ) = $this->makeMailer();
		$http->queueResponse( 401, $this->entraBody() );

		$mailer->handle( null, $this->atts() );

		$reference = $this->failure()->get_error_data()['missivus_reference'];

		$this->assertSame(
			array( 'Missivus: sending over Microsoft Graph failed (reference: ' . $reference . '; HTTP 401; invalid_client; AADSTS7000215): Missivus: Microsoft rejected the token request' ),
			$logger->errors
		);
	}

	public function testTheLogNeverNamesTenantClientOrMailbox() {
		$this->configure();
		$path = $this->tempFile( 'big.pdf', str_repeat( 'x', 3145728 ) );

		list( $mailer, $http, , $logger ) = $this->makeMailer();
		$http->queueToken()
			->queueResponse( 201, '{"id":"DRAFT-1"}' )
			->queueResponse( 403, '{"error":{"code":"ErrorAccessDenied","message":"' . self::SENDER . ' ' . self::BODY . '"}}' );
		$mailer->handle( null, $this->atts( array( 'attachments' => array( $path ) ) ) );

		$this->assertCount( 2, $logger->errors );
		$this->assertStringContainsString( 'DRAFT-1', $logger->errors[0], 'the draft can still be found' );
		$this->assertStringContainsString( 'HTTP 403; ErrorAccessDenied', $logger->errors[1] );
		$this->assertNamesNobody( $logger->all() );

		list( $mailer, $http, , $logger ) = $this->makeMailer();
		$http->throw_on = function () {
			return new \RuntimeException( 'cURL error 7 for https://h.test/' . ErrorBoundaryTest::TENANT . '/users/' . rawurlencode( ErrorBoundaryTest::SENDER ) );
		};
		$mailer->handle( null, $this->atts() );

		$this->assertStringContainsString( 'cURL error 7', $logger->all() );
		$this->assertNamesNobody( $logger->all() );
	}

	public function testAttachmentNamesAndPathsNeverReachTheLog() {
		$this->configure();
		$small = $this->tempFile( 'note.txt', 'x' );
		$big   = $this->tempFile( 'Jane "JD" Doe payslip.pdf', str_repeat( 'x', 3145728 ) );

		list( $mailer, $http, , $logger ) = $this->makeMailer();
		$http->queueToken()->queueResponse( 201, '{"id":"DRAFT-1"}' )->queueResponse( 500, '' );
		$mailer->handle( null, $this->atts( array( 'attachments' => array( $small, $big ) ) ) );

		$this->assertStringContainsString( 'upload session for attachment 2 (.pdf) (HTTP 500)', $logger->all() );
		$this->assertStringNotContainsString( 'Doe', $logger->all() );

		// A custom name, an unknown "extension" that is really part of a name, an unreadable path.
		list( $mailer, $http, , $logger ) = $this->makeMailer();
		$http->queueToken()->queueResponse( 201, '{"id":"DRAFT-2"}' )->queueResponse( 500, '' );
		$mailer->handle( null, $this->atts( array( 'attachments' => array( 'payslip.doe' => $big ) ) ) );
		$mailer->handle( null, $this->atts( array( 'attachments' => "\n/srv/uploads/jane-doe/payslip.pdf" ) ) );

		$this->assertStringContainsString( 'upload session for attachment 1 (HTTP 500)', $logger->all() );
		$this->assertStringContainsString( 'attachment 1 (.pdf) is not readable', $logger->all() );
		$this->assertStringNotContainsString( 'doe', strtolower( $logger->all() ) );
		$this->assertStringNotContainsString( '/srv/uploads', $logger->all() );
	}

	public function testAnErrorThrownByAFilterReturnsFalseAndIsNotRethrown() {
		$this->configure();
		list( $mailer, , , $logger ) = $this->makeMailer();
		add_filter( 'wp_mail_from', function () {
			throw new \Error( ErrorBoundaryTest::BODY );
		} );

		$this->assertFalse( $mailer->handle( null, $this->atts() ) );
		$this->assertPublic( $this->failure() );
		$this->assertMatchesRegularExpression( '/unexpected Error at ErrorBoundaryTest\.php:\d+$/', $logger->errors[0] );
		$this->assertNamesNobody( $logger->all() );
	}

	public function testAThrowableHonoursTheFallbackSetting() {
		$this->configure( array( 'fallback_to_wp_mail' => true ) );
		list( $mailer ) = $this->makeMailer();
		add_filter( 'wp_mail_from', function () {
			throw new \TypeError( 'x' );
		} );

		$this->assertNull( $mailer->handle( null, $this->atts() ) );
	}

	public function testAThrowingSuccessListenerPropagatesAndRecordsNoFailure() {
		$this->configure( array( 'fallback_to_wp_mail' => true ) );
		list( $mailer, $http, , $logger ) = $this->makeMailer();
		$http->queueToken()->queueResponse( 202 );
		add_action( 'wp_mail_succeeded', function () {
			throw new \LogicException( 'theirs' );
		} );

		try {
			$mailer->handle( null, $this->atts() );
			$this->fail( 'a listener may throw on purpose, as with the core mailer' );
		} catch ( \LogicException $e ) {
			$this->assertSame( 'theirs', $e->getMessage() );
		}

		$this->assertSame( array(), \WpTestState::firedActions( 'wp_mail_failed' ), 'the email was sent' );
		$this->assertSame( array(), $logger->errors );
	}

	public function testAThrowingFailureListenerCarriesNoDetailInItsTrace() {
		$this->configure();
		list( $mailer, $http ) = $this->makeMailer();
		$http->queueResponse( 401, $this->entraBody() );
		add_action( 'wp_mail_failed', function ( $error ) {
			throw new \LogicException( $error->get_error_message() );
		} );

		try {
			$mailer->handle( null, $this->atts() );
			$this->fail( 'expected the listener exception' );
		} catch ( \LogicException $e ) {
			$this->assertNull( $e->getPrevious() );
			foreach ( $e->getTrace() as $frame ) {
				foreach ( isset( $frame['args'] ) ? $frame['args'] : array() as $argument ) {
					$this->assertNotInstanceOf( \Throwable::class, $argument );
				}
			}
		}
	}

	public function testTheForcedFromWarningNamesOnlyTheRequestedDomain() {
		$this->configure();
		list( $mailer, $http, , $logger ) = $this->makeMailer();
		$http->queueToken()->queueResponse( 202 );

		$mailer->handle( null, $this->atts( array( 'headers' => 'From: visitor.name@visitor.example' ) ) );

		$this->assertCount( 1, $logger->warnings );
		$this->assertStringContainsString( 'visitor.example', $logger->warnings[0] );
		$this->assertStringNotContainsString( 'visitor.name', $logger->warnings[0] );
		$this->assertStringNotContainsString( self::SENDER, $logger->warnings[0] );
	}

	public function testEmptyHtmlAndCutOffBodiesStillGiveOneLogLine() {
		$this->configure();

		foreach ( array(
			'',
			'<html><h1>502</h1>' . self::BODY . '</html>',
			'{"error":{"code":"' . self::BODY . '","message":"' . str_repeat( self::BODY, 400 ),
		) as $body ) {
			list( $mailer, $http, , $logger ) = $this->makeMailer();
			$http->queueToken()->queueResponse( 502, $body );
			$mailer->handle( null, $this->atts() );

			$this->assertCount( 1, $logger->errors );
			$this->assertMatchesRegularExpression(
				'/^Missivus: sending over Microsoft Graph failed \(reference: [0-9a-f]{8}; HTTP 502\): Missivus: Graph rejected the message \(HTTP 502\)$/',
				$logger->errors[0]
			);
		}
	}

	public function testNonStringArgumentsFailWithoutAFatal() {
		$this->configure();
		list( $mailer ) = $this->makeMailer();

		$this->assertFalse( $mailer->handle( null, $this->atts( array( 'message' => new \stdClass() ) ) ) );
		$this->assertFalse( $mailer->handle( null, $this->atts( array( 'attachments' => array( new \stdClass() ) ) ) ) );
		$this->assertCount( 2, \WpTestState::firedActions( 'wp_mail_failed' ) );
	}

	public function testARedirectIsAFailure() {
		$this->configure();
		list( $mailer, $http, , $logger ) = $this->makeMailer();
		$http->queueResponse( 302, '', array( 'Location' => 'https://elsewhere.test/' ) );

		$this->assertFalse( $mailer->handle( null, $this->atts() ) );
		$this->assertCount( 1, $http->requests );
		$this->assertPublic( $this->failure() );
		$this->assertStringContainsString( 'HTTP 302', $logger->all() );
	}

	public function testEmbedsAreDroppedWithOneWarningAndTheRestIsSent() {
		$this->configure();

		foreach ( array(
			array( array( 'cid-jane' => '/srv/jane-1.png', '/srv/jane-2.png' ), '2 embedded images were dropped; not yet supported' ),
			array( "/srv/jane-1.png\n", '1 embedded images were dropped; not yet supported' ),
		) as $case ) {
			list( $mailer, $http, , $logger ) = $this->makeMailer();
			$http->queueToken()->queueResponse( 202 );

			$this->assertTrue( $mailer->handle( null, $this->atts( array( 'embeds' => $case[0] ) ) ) );
			$this->assertCount( 1, $logger->warnings );
			$this->assertStringContainsString( $case[1], $logger->warnings[0] );
			$this->assertStringNotContainsString( 'jane', $logger->warnings[0] );
		}

		list( $mailer, $http, , $logger ) = $this->makeMailer();
		$http->queueToken()->queueResponse( 202 );
		$mailer->handle( null, $this->atts( array( 'embeds' => array() ) ) );
		$this->assertSame( array(), $logger->warnings );
	}

	public function testOnlyARealHeaderNameIsLogged() {
		$this->configure();
		list( $mailer, $http, , $logger ) = $this->makeMailer();
		$http->queueToken()->queueResponse( 202 );

		$mailer->handle( null, $this->atts( array( 'headers' => array( 'X-Tag: 1', 'jane doe said: hello' ) ) ) );

		$this->assertStringContainsString( 'x-tag', $logger->all() );
		$this->assertStringNotContainsString( 'jane', $logger->all() );
	}
}
