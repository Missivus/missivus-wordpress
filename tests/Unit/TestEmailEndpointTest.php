<?php
/**
 * The test-email endpoint: capability, nonce, validation, and loud failures.
 *
 * @package Missivus\Tests
 */

// phpcs:ignoreFile -- tests.

namespace Missivus\Tests\Unit;

use Missivus\Admin\TestEmail;
use Missivus\Mailer;
use Missivus\Settings;
use Missivus\Tests\Support\FakeCache;
use Missivus\Tests\Support\FakeHttpClient;
use Missivus\Tests\Support\MissivusTestCase;
use Missivus\Tests\Support\RecordingLogger;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;

class TestEmailEndpointTest extends MissivusTestCase {

	/** @var FakeHttpClient */
	private $http;

	/** @var RecordingLogger */
	private $logger;

	private function makeEndpoint() {
		$settings     = new Settings();
		$this->http   = new FakeHttpClient();
		$this->logger = new RecordingLogger();
		$mailer       = new Mailer( $settings, $this->http, new FakeCache(), $this->logger );

		return new TestEmail( $settings, $mailer );
	}

	protected function setUp(): void {
		parent::setUp();
		$_POST = array( 'missivus_send_test' => '1' );
	}

	public function testWithoutManageOptionsTheEndpointDies() {
		$this->configure();
		\WpTestState::$user_can = false;

		$this->expectException( \WpDieException::class );

		$this->makeEndpoint()->handle();
	}

	public function testABadNonceDies() {
		$this->configure();
		\WpTestState::$valid_nonce = false;

		$this->expectException( \WpDieException::class );

		$this->makeEndpoint()->handle();
	}

	public function testAnInvalidRecipientIsRefusedBeforeAnythingIsSent() {
		$this->configure();
		$_POST['missivus_test_recipient'] = 'not-an-address';

		$endpoint = $this->makeEndpoint();
		$endpoint->handle();

		$result = $endpoint->get_result();
		$this->assertFalse( $result['ok'] );
		$this->assertStringContainsString( 'not a valid email address', $result['text'] );
		$this->assertSame( array(), $this->http->requests );
	}

	public function testAnArrayRecipientIsRejected() {
		$this->configure();
		$_POST['missivus_test_recipient'] = array( 'inbox@example.test' );

		$endpoint = $this->makeEndpoint();
		$endpoint->handle();

		$result = $endpoint->get_result();
		$this->assertFalse( $result['ok'] );
		$this->assertStringContainsString( 'not a valid email address', $result['text'] );
		$this->assertSame( array(), $this->http->requests );
	}

	public function testASuccessfulTestReportsThatMicrosoftAccepted() {
		$this->configure();
		$_POST['missivus_test_recipient'] = 'owner@example.org';

		$endpoint = $this->makeEndpoint();
		$this->http->queueToken()->queueResponse( 202 );

		$endpoint->handle();

		$result = $endpoint->get_result();
		$this->assertTrue( $result['ok'] );
		$this->assertStringContainsString( 'owner@example.org', $result['text'] );
	}

	public function testAFailedTestShowsTheMicrosoftErrorBodyRedacted() {
		$this->configure();
		$_POST['missivus_test_recipient'] = 'owner@example.org';

		$endpoint = $this->makeEndpoint();
		$this->http->queueResponse( 401, '{"error":"invalid_client","error_description":"secret ' . self::SECRET . ' expired"}' );

		$endpoint->handle();

		$result = $endpoint->get_result();
		$this->assertFalse( $result['ok'] );
		$this->assertStringContainsString( 'invalid_client', $result['text'], 'the Microsoft error is shown to the operator' );
		$this->assertStringContainsString( 'HTTP 401', $result['text'] );
		$this->assertStringNotContainsString( self::SECRET, $result['text'], 'but never a secret' );
		$this->assertSame( array(), \WpTestState::$transients, 'the full error is never stored' );
	}

	public function testTheTestNeverTakesTheFallback() {
		// Fallback ON, and Graph failing: wp_mail() would fall through, but the test must not.
		$this->configure( array( 'fallback_to_wp_mail' => true ) );
		$_POST['missivus_test_recipient'] = 'owner@example.org';

		$endpoint = $this->makeEndpoint();
		$this->http->queueToken()->queueResponse( 503, '{"error":{"code":"ServiceUnavailable"}}' );

		$endpoint->handle();

		$result = $endpoint->get_result();
		$this->assertFalse( $result['ok'], 'a failing tenant must show as a failure, fallback or not' );
		$this->assertStringContainsString( 'ServiceUnavailable', $result['text'] );
	}

	public function testNothingHappensWhenTheFormWasNotPosted() {
		$_POST = array();
		\WpTestState::$valid_nonce = false;

		$endpoint = $this->makeEndpoint();
		$endpoint->handle();

		$this->assertNull( $endpoint->get_result() );
	}

	public function testAnUnexpectedErrorIsShownToo() {
		$this->configure();
		$_POST['missivus_test_recipient'] = 'owner@example.org';
		add_filter( 'wp_mail_from', function () {
			throw new \Error( 'a filter broke' );
		} );

		$endpoint = $this->makeEndpoint();
		$endpoint->handle();

		$this->assertStringContainsString( 'a filter broke', $endpoint->get_result()['text'] );
	}

	private function failOnMultisite( $super_admin ) {
		\WpTestState::$multisite   = true;
		\WpTestState::$denied_caps = $super_admin ? array() : array( 'manage_network_options' );
		$this->configure();
		$_POST['missivus_test_recipient'] = 'owner@example.org';

		$endpoint = $this->makeEndpoint();
		$this->http->queueResponse( 401, '{"error":"invalid_client","error_description":"AADSTS7000215"}' );
		$endpoint->handle();

		return $endpoint->get_result()['text'];
	}

	public function testASubsiteAdminWithTheirOwnSettingsSeesTheDetail() {
		$this->assertStringContainsString( 'AADSTS7000215', $this->failOnMultisite( false ) );
		$this->assertSame( array(), $this->logger->errors );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function testASubsiteAdminOnNetworkConstantsSeesOnlyTheReference() {
		define( 'MISSIVUS_TENANT_ID', 'network-tenant.example' );

		$text = $this->failOnMultisite( false );

		$this->assertSame( 1, preg_match( '/^The email could not be sent\..*\(reference: ([0-9a-f]{8})\)\.$/', $text, $matches ) );
		$this->assertCount( 1, $this->logger->errors );
		$this->assertStringContainsString( $matches[1], $this->logger->errors[0] );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function testASuperAdminSeesTheDetailEvenOnConstants() {
		define( 'MISSIVUS_TENANT_ID', 'network-tenant.example' );

		$this->assertStringContainsString( 'AADSTS7000215', $this->failOnMultisite( true ) );
	}
}
