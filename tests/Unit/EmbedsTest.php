<?php
/**
 * Embedded images: the embeds argument WordPress 6.9 added to wp_mail().
 *
 * @package Missivus\Tests
 */

// phpcs:ignoreFile -- tests.

namespace Missivus\Tests\Unit;

use Missivus\Tests\Support\MissivusTestCase;
use Solvetus\Missivus\GraphMailer;

class EmbedsTest extends MissivusTestCase {

	/** A file name nobody may ever log. */
	const NAME = 'janedoe-portrait';

	private $files = array();

	protected function tearDown(): void {
		foreach ( $this->files as $file ) {
			@unlink( $file );
			@rmdir( dirname( $file ) );
		}
	}

	private function file( $name, $bytes ) {
		$dir = sys_get_temp_dir() . '/missivus-' . bin2hex( random_bytes( 4 ) );
		mkdir( $dir );
		file_put_contents( $dir . '/' . $name, $bytes );

		return $this->files[] = $dir . '/' . $name;
	}

	private function html( array $overrides ) {
		return $this->atts( array_merge( array(
			'message' => '<p><img src="cid:logo"></p>',
			'headers' => 'Content-Type: text/html; charset=UTF-8',
		), $overrides ) );
	}

	public function testAKeyedEmbedIsSentInlineWithItsContentId() {
		$this->configure();
		list( $mailer, $http, , $logger ) = $this->makeMailer();
		$http->queueToken()->queueResponse( 202 );

		$path = $this->file( 'logo.png', 'PNGBYTES' );

		$this->assertTrue( $mailer->handle( null, $this->html( array( 'embeds' => array( 'logo' => $path ) ) ) ) );

		$this->assertStringEndsWith( '/sendMail', $http->requests[1][1] );
		$attachment = $this->payload( $http, 1 )['message']['attachments'][0];
		$this->assertSame( '#microsoft.graph.fileAttachment', $attachment['@odata.type'] );
		$this->assertTrue( $attachment['isInline'] );
		$this->assertSame( 'logo', $attachment['contentId'] );
		$this->assertSame( 'logo.png', $attachment['name'] );
		$this->assertSame( 'image/png', $attachment['contentType'] );
		$this->assertSame( base64_encode( 'PNGBYTES' ), $attachment['contentBytes'] );
		$this->assertSame( array(), $logger->warnings );
	}

	public function testNumericKeysAndANewlineStringGiveTheIndexAsContentId() {
		$a = $this->file( 'a.png', 'A' );
		$b = $this->file( 'b.jpg', 'B' );

		foreach ( array( array( $a, $b ), $a . "\r\n" . $b . "\n" ) as $embeds ) {
			\WpTestState::reset();
			$this->configure();
			list( $mailer, $http ) = $this->makeMailer();
			$http->queueToken()->queueResponse( 202 );

			$mailer->handle( null, $this->html( array( 'embeds' => $embeds ) ) );

			$attachments = $this->payload( $http, 1 )['message']['attachments'];
			$this->assertCount( 2, $attachments );
			$this->assertSame( '0', $attachments[0]['contentId'] );
			$this->assertSame( '1', $attachments[1]['contentId'] );
			$this->assertSame( 'image/jpeg', $attachments[1]['contentType'] );
		}
	}

	public function testEmbedsAndAttachmentsTravelTogether() {
		$this->configure();
		list( $mailer, $http ) = $this->makeMailer();
		$http->queueToken()->queueResponse( 202 );

		$mailer->handle( null, $this->html( array(
			'attachments' => array( $this->file( 'report.pdf', 'PDF' ) ),
			'embeds'      => array( 'logo' => $this->file( 'logo.png', 'PNG' ) ),
		) ) );

		$attachments = $this->payload( $http, 1 )['message']['attachments'];
		$this->assertCount( 2, $attachments );
		$this->assertArrayNotHasKey( 'isInline', $attachments[0], 'an attachment stays an attachment' );
		$this->assertTrue( $attachments[1]['isInline'] );
	}

	public function testTheEmbedArgsFilterIsHonoured() {
		$this->configure();
		list( $mailer, $http ) = $this->makeMailer();
		$http->queueToken()->queueResponse( 202 );

		$other = $this->file( 'other.bin', 'OTHER' );
		add_filter( 'wp_mail_embed_args', function ( $args ) use ( $other ) {
			$this->assertSame( 'logo', $args['cid'] );
			$this->assertSame( 'inline', $args['disposition'] );
			$args['path'] = $other;
			$args['cid']  = 'brand@site';
			$args['name'] = 'brand.webp';
			$args['type'] = 'image/webp';
			return $args;
		} );

		$mailer->handle( null, $this->html( array( 'embeds' => array( 'logo' => $this->file( 'logo.png', 'PNG' ) ) ) ) );

		$attachment = $this->payload( $http, 1 )['message']['attachments'][0];
		$this->assertSame( 'brand@site', $attachment['contentId'] );
		$this->assertSame( 'brand.webp', $attachment['name'] );
		$this->assertSame( 'image/webp', $attachment['contentType'] );
		$this->assertSame( base64_encode( 'OTHER' ), $attachment['contentBytes'] );
	}

	public function testAnUnreadableEmbedIsSkippedWithOneWarningAndTheRestIsSent() {
		$this->configure();
		list( $mailer, $http, , $logger ) = $this->makeMailer();
		$http->queueToken()->queueResponse( 202 );

		$result = $mailer->handle( null, $this->html( array( 'embeds' => array(
			'gone'  => '/srv/' . self::NAME . '/' . self::NAME . '.png',
			'logo'  => $this->file( 'logo.png', 'PNG' ),
		) ) ) );

		$this->assertTrue( $result, 'a missing image must not block the email' );
		$this->assertSame( array(), \WpTestState::firedActions( 'wp_mail_failed' ) );
		$this->assertSame( array( 'Missivus: embed 1 (.png) is not readable and was skipped' ), $logger->warnings );
		$this->assertStringNotContainsString( self::NAME, $logger->all() );
		$this->assertStringNotContainsString( 'gone', $logger->all(), 'nor the Content-ID' );

		$attachments = $this->payload( $http, 1 )['message']['attachments'];
		$this->assertCount( 1, $attachments );
		$this->assertSame( 'logo', $attachments[0]['contentId'] );
	}

	public function testAnUnreadableAttachmentStillFailsTheSend() {
		$this->configure();
		list( $mailer, $http ) = $this->makeMailer();

		$this->assertFalse( $mailer->handle( null, $this->html( array(
			'attachments' => array( '/srv/' . self::NAME . '.pdf' ),
			'embeds'      => array( 'logo' => $this->file( 'logo.png', 'PNG' ) ),
		) ) ) );
		$this->assertCount( 1, \WpTestState::firedActions( 'wp_mail_failed' ) );
	}

	public function testOnlyEmptyEmbedsDoNothing() {
		foreach ( array( array(), '', "\n", array( '', ' ' ) ) as $embeds ) {
			\WpTestState::reset();
			$this->configure();
			list( $mailer, $http, , $logger ) = $this->makeMailer();
			$http->queueToken()->queueResponse( 202 );

			$this->assertTrue( $mailer->handle( null, $this->html( array( 'embeds' => $embeds ) ) ) );
			$this->assertArrayNotHasKey( 'attachments', $this->payload( $http, 1 )['message'] );
			$this->assertSame( array(), $logger->warnings );
		}
	}

	public function testOnTheDraftPathASmallEmbedKeepsItsContentId() {
		$this->configure();
		list( $mailer, $http ) = $this->makeMailer();
		$http->queueToken()
			->queueResponse( 201, '{"id":"draft-7"}' )
			->queueResponse( 202 );

		// Together 3 MB or more, each under it: everything rides in the draft.
		$mailer->handle( null, $this->html( array(
			'attachments' => array( $this->file( 'big.pdf', str_repeat( 'P', GraphMailer::LARGE_ATTACHMENT_THRESHOLD - 1 ) ) ),
			'embeds'      => array( 'logo' => $this->file( 'logo.png', 'PNG' ) ),
		) ) );

		$this->assertStringEndsWith( '/messages', $http->requests[1][1] );
		$attachments = $this->payload( $http, 1 )['attachments'];
		$this->assertTrue( $attachments[1]['isInline'] );
		$this->assertSame( 'logo', $attachments[1]['contentId'] );
		$this->assertStringEndsWith( '/messages/draft-7/send', $http->requests[2][1] );
	}

	public function testAnEmbedOf3MbOrMoreIsSentAsAnOrdinaryAttachment() {
		$this->configure();
		list( $mailer, $http, , $logger ) = $this->makeMailer();
		$http->queueToken()
			->queueResponse( 201, '{"id":"draft-8"}' )
			->queueResponse( 201, '{"uploadUrl":"https://upload.example/s"}' )
			->queueResponse( 201 )   // one chunk: 3 MB is under UPLOAD_CHUNK_BYTES
			->queueResponse( 202 );

		$path = $this->file( self::NAME . '.png', str_repeat( 'I', GraphMailer::LARGE_ATTACHMENT_THRESHOLD ) );

		$this->assertTrue( $mailer->handle( null, $this->html( array( 'embeds' => array( 'logo' => $path ) ) ) ) );

		$item = $this->payload( $http, 2 )['AttachmentItem'];
		$this->assertFalse( $item['isInline'] );
		$this->assertSame( 'image/png', $item['contentType'] );
		$this->assertSame(
			array( 'Missivus: embed 1 (.png) is 3 MB or larger and was sent as an ordinary attachment; Microsoft Graph cannot place it inline yet' ),
			$logger->warnings
		);
	}

	public function testAFailedUploadOfALargeEmbedNeverLogsItsName() {
		$this->configure();
		list( $mailer, $http, , $logger ) = $this->makeMailer();
		$http->queueToken()
			->queueResponse( 201, '{"id":"draft-9"}' )
			->queueResponse( 403, '{"error":{"code":"ErrorAccessDenied"}}' );

		$path = $this->file( self::NAME . '.png', str_repeat( 'I', GraphMailer::LARGE_ATTACHMENT_THRESHOLD ) );

		$this->assertFalse( $mailer->handle( null, $this->html( array( 'embeds' => array( self::NAME => $path ) ) ) ) );

		$this->assertStringContainsString( 'an attachment', implode( ' ', $logger->errors ) );
		$this->assertStringNotContainsString( self::NAME, $logger->all() );
		$this->assertStringNotContainsString( self::NAME, \WpTestState::firedActions( 'wp_mail_failed' )[0][0]->get_error_message() );
	}
}
