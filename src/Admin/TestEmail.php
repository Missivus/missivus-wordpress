<?php
/**
 * Missivus — send WordPress email through the Microsoft Graph API.
 *
 * @package Missivus
 * @link    https://github.com/Missivus/missivus-wordpress
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Missivus\Admin;

use Missivus\Mailer;
use Missivus\Settings;
use Solvetus\Missivus\Exception\GraphException;

/**
 * The handler behind the "Send test email" button, on the settings page itself.
 *
 * A failed test is the one place where Microsoft's full answer is shown. It is shown in the
 * response to the administrator's own request and is never stored, which is why there is no
 * redirect after the POST.
 *
 * Order matters: capability, then nonce, then input — and the send itself never takes the
 * fallback, because a test that quietly succeeded over PHPMailer would tell the operator
 * nothing about their tenant.
 */
class TestEmail {

	/**
	 * The effective configuration.
	 *
	 * @var Settings
	 */
	private $settings;

	/**
	 * The delivery path.
	 *
	 * @var Mailer
	 */
	private $mailer;

	/**
	 * The outcome of the test this request ran: 'ok' and 'text'. Null when it ran none.
	 *
	 * @var array|null
	 */
	private $result = null;

	/**
	 * Constructor.
	 *
	 * @param Settings $settings The effective configuration.
	 * @param Mailer   $mailer   The delivery path.
	 */
	public function __construct( Settings $settings, Mailer $mailer ) {
		$this->settings = $settings;
		$this->mailer   = $mailer;
	}

	/**
	 * Runs before the settings page is rendered; does nothing unless the test form was posted.
	 *
	 * @return void
	 */
	public function handle() {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- only decides whether there is anything to do; the nonce is checked below, before any input is used.
		if ( ! isset( $_POST['missivus_send_test'] ) ) {
			return;
		}

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to send a Missivus test email.', 'missivus' ), 403 );
		}

		check_admin_referer( 'missivus_send_test' );

		$raw = isset( $_POST['missivus_test_recipient'] ) ? wp_unslash( $_POST['missivus_test_recipient'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitised on the next line; sanitize_email() is the sanitiser.
		$to  = is_string( $raw ) ? sanitize_email( $raw ) : '';

		if ( ! is_email( $to ) ) {
			$this->finish( false, __( 'That is not a valid email address.', 'missivus' ) );

			return;
		}

		try {
			$this->mailer->send_test( $to );

			$this->finish(
				true,
				sprintf(
					/* translators: %s: the recipient email address. */
					__( 'Test email sent to %s. Microsoft accepted it — check the inbox to confirm delivery.', 'missivus' ),
					$to
				)
			);
		} catch ( GraphException $e ) {
			$this->finish( false, $this->describe( $e ) );
		}
	}

	/**
	 * The outcome of the test this request ran, for the settings page to show.
	 *
	 * @return array|null 'ok' (bool) and 'text' (string, unescaped), or null when no test ran.
	 */
	public function get_result() {
		return $this->result;
	}

	/**
	 * The exact Microsoft error is the single most useful thing for diagnosing a broken tenant, so
	 * whoever owns the configuration sees it, after the same redaction pass as everything else.
	 * Anybody else gets the public message, and the log gets the line it refers to.
	 *
	 * @param GraphException $e The failure, already redacted.
	 * @return string
	 */
	private function describe( GraphException $e ) {
		if ( ! $this->settings->current_user_can_see_detail() ) {
			return $this->mailer->record_failure( $e )->getMessage();
		}

		$text   = $this->mailer->redact( $e->getMessage() );
		$status = 'HTTP ' . $e->getHttpStatus();

		// The transport names the status in some of its messages and not in others.
		return $e->getHttpStatus() > 0 && false === strpos( $text, $status ) ? $status . ' — ' . $text : $text;
	}

	/**
	 * Keeps the outcome for this request only.
	 *
	 * @param bool   $ok   Whether the send succeeded.
	 * @param string $text What to show.
	 * @return void
	 */
	private function finish( $ok, $text ) {
		$this->result = array(
			'ok'   => $ok,
			'text' => $text,
		);
	}
}
