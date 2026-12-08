<?php
/**
 * Missivus — send WordPress email through the Microsoft Graph API.
 *
 * @package Missivus
 * @link    https://github.com/Missivus/missivus-wordpress
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Missivus;

use Missivus\Adapter\HttpClient;
use Missivus\Adapter\Logger;
use Missivus\Adapter\ScrubbedLogger;
use Missivus\Adapter\TokenCache;
use Solvetus\Missivus\Auth\TokenProvider;
use Solvetus\Missivus\Contract\HttpClientInterface;
use Solvetus\Missivus\Contract\LoggerInterface;
use Solvetus\Missivus\Contract\TokenCacheInterface;
use Solvetus\Missivus\Exception\GraphException;
use Solvetus\Missivus\GraphMailer;
use Solvetus\Missivus\Message;
use Solvetus\Missivus\Redactor;

/**
 * The pre_wp_mail handler: wp_mail() arguments in, Microsoft Graph send out.
 *
 * Return semantics on the filter: null means "not ours, let WordPress's own mailer run" —
 * which is both the disabled state and the optional fallback; true and false become
 * wp_mail()'s return value.
 *
 * Failures are never silent, and never talkative. Whatever goes wrong during delivery, the
 * wp_mail_failed action gets a generic message with a reference, because form plugins show it to
 * visitors and WooCommerce copies it into logs and order notes. The log gets one line under the
 * same reference. Microsoft's own words are shown only to the administrator who sends a test email.
 */
class Mailer {

	/**
	 * The effective configuration.
	 *
	 * @var Settings
	 */
	private $settings;

	/**
	 * HTTP seam, swappable in tests.
	 *
	 * @var HttpClientInterface
	 */
	private $http;

	/**
	 * Token cache seam, swappable in tests.
	 *
	 * @var TokenCacheInterface
	 */
	private $cache;

	/**
	 * Logger seam, swappable in tests.
	 *
	 * @var LoggerInterface
	 */
	private $logger;

	/**
	 * Constructor. The nulls default to the WordPress adapters; tests inject doubles.
	 *
	 * @param Settings                 $settings The effective configuration.
	 * @param HttpClientInterface|null $http     HTTP client, or null for the wp_remote_request adapter.
	 * @param TokenCacheInterface|null $cache    Token cache, or null for the transient adapter.
	 * @param LoggerInterface|null     $logger   Logger, or null for the error_log adapter.
	 */
	public function __construct(
		Settings $settings,
		?HttpClientInterface $http = null,
		?TokenCacheInterface $cache = null,
		?LoggerInterface $logger = null
	) {
		$this->settings = $settings;
		$this->http     = null === $http ? new HttpClient() : $http;
		$this->cache    = null === $cache ? new TokenCache() : $cache;
		$this->logger   = null === $logger ? new Logger() : $logger;
	}

	/**
	 * The pre_wp_mail callback.
	 *
	 * @param null|bool $short_circuit The filter value; non-null means another plugin already
	 *                                 claimed this email, and it is passed through untouched.
	 * @param array     $atts          wp_mail()'s arguments: to, subject, message, headers, attachments.
	 * @return null|bool Null to let WordPress's own mailer run; otherwise wp_mail()'s return value.
	 */
	public function handle( $short_circuit, $atts ) {
		if ( null !== $short_circuit ) {
			return $short_circuit;
		}

		if ( ! $this->settings->is_enabled() ) {
			return null;
		}

		$atts = is_array( $atts ) ? $atts : array();

		$public = null;

		try {
			$this->deliver( $atts );
		} catch ( \Throwable $e ) {
			$public = $this->record_failure( $this->to_graph_exception( $e ), $atts );
		}

		// Both announcements are outside the try, and neither is handed the original failure. A
		// listener that throws does so as it would under the core mailer, and its stack trace has
		// nothing in it that the public message does not.
		if ( null !== $public ) {
			return $this->announce_failure( $public->getMessage(), $public->getReference(), $atts );
		}

		/** This action is documented in wp-includes/pluggable.php */
		do_action( 'wp_mail_succeeded', $atts ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- deliberately firing core's own hook so observers keep working when wp_mail() is short-circuited.

		return true;
	}

	/**
	 * Sends the test email: same delivery path, but never the fallback — a test that quietly
	 * succeeded over PHPMailer would tell the operator nothing about their tenant.
	 *
	 * @param string $to The recipient address, already validated.
	 * @return void
	 * @throws GraphException On any failure, with every string in it already redacted. It carries
	 *                        Microsoft's full answer: see Settings::current_user_can_see_detail().
	 */
	public function send_test( $to ) {
		try {
			$this->deliver(
				array(
					'to'          => $to,
					'subject'     => __( 'Missivus test email', 'missivus' ),
					'message'     => __( 'This message was sent by Missivus through the Microsoft Graph API. If you are reading it, the tenant, the app registration and the shared mailbox all work.', 'missivus' ),
					'headers'     => array(),
					'attachments' => array(),
				)
			);
		} catch ( \Throwable $e ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- redacted here; escaped by whoever renders it.
			throw $this->to_graph_exception( $e );
		}
	}

	/**
	 * The single redaction pass every string leaving this class goes through, exposed because
	 * the admin screen that renders a failed test email is the one caller outside it.
	 *
	 * @param string $text Anything about to be logged, returned, or shown.
	 * @return string
	 */
	public function redact( $text ) {
		return $this->redactor()->redact( $text );
	}

	/**
	 * Logs a failure as one line that would be safe in public, and returns what may be shown to
	 * anybody. Both carry the same reference.
	 *
	 * The line holds the reference, the HTTP status, Microsoft's error codes and the step that
	 * failed. It never holds the response body.
	 *
	 * @param GraphException $failure The failure, already redacted.
	 * @param array          $atts    wp_mail()'s arguments, to replace attachment names.
	 * @return GraphException
	 */
	public function record_failure( GraphException $failure, array $atts = array() ) {
		$public = $failure->toPublic( 'PHP error log' );
		$body   = $failure->getResponseBody();
		$step   = $failure->getMessage();
		$facts  = array( 'reference: ' . $public->getReference() );

		if ( '' !== $body ) {
			$step = substr( $step, 0, -strlen( ' — response: ' . $body ) );
		}

		if ( $failure->getHttpStatus() > 0 ) {
			$facts[] = 'HTTP ' . $failure->getHttpStatus();
		}

		// Entra: "error":"invalid_client" and AADSTS7000215 in the description. Graph: "code":"ErrorAccessDenied".
		foreach ( array( '/"error"\s*:\s*"([a-z_]{1,40})"/', '/"code"\s*:\s*"([A-Za-z_]{1,64})"/', '/\b(AADSTS\d{4,10})\b/' ) as $pattern ) {
			if ( preg_match( $pattern, $body, $matches ) ) {
				$facts[] = $matches[1];
			}
		}

		$this->scrubbed_logger()->error(
			'Missivus: sending over Microsoft Graph failed (' . implode( '; ', $facts ) . '): '
			. $this->without_attachment_names( $step, $atts )
		);

		return $public;
	}

	/**
	 * The transport quotes an attachment's name in its messages. Whatever stands between the first
	 * and the last double quote is replaced, so a name with quotes in it is covered as well.
	 *
	 * @param string $step The step that failed.
	 * @param array  $atts wp_mail()'s arguments.
	 * @return string
	 */
	private function without_attachment_names( $step, array $atts ) {
		return (string) preg_replace_callback(
			'/"(.*)"/s',
			function ( $matches ) use ( $atts ) {
				try {
					foreach ( WpMailParser::list_attachments( isset( $atts['attachments'] ) ? $atts['attachments'] : array() ) as $attachment ) {
						if ( $attachment['name'] === $matches[1] ) {
							return $attachment['label'];
						}
					}
				} catch ( \Throwable $e ) {
					return 'an attachment';
				}

				return 'an attachment';
			},
			$step
		);
	}

	/**
	 * Any failure as a redacted GraphException.
	 *
	 * An unexpected one, such as an error in another plugin's filter, keeps its class, file name
	 * and line as the message. Its own text could say anything, so it takes the place of the
	 * response body, which is never logged. The original is not chained and its trace not kept.
	 *
	 * @param \Throwable $e What was thrown.
	 * @return GraphException
	 */
	private function to_graph_exception( \Throwable $e ) {
		$redactor = $this->redactor();

		if ( ! $e instanceof GraphException ) {
			$e = new GraphException(
				'Missivus: unexpected ' . strtok( get_class( $e ), "\0" ) . ' at ' . basename( $e->getFile() ) . ':' . $e->getLine(),
				0,
				$redactor->redactBody( $e->getMessage() )
			);
		}

		return $e->redactedWith( $redactor );
	}

	/**
	 * The logger for everything Missivus writes. See ScrubbedLogger.
	 *
	 * @return LoggerInterface
	 */
	private function scrubbed_logger() {
		$sender   = $this->settings->get_sender_mailbox();
		$literals = array(
			(string) $this->settings->get( 'tenant_id' ),
			(string) $this->settings->get( 'client_id' ),
			(string) $this->settings->get( 'client_secret' ),
			(string) $this->settings->get( 'certificate_passphrase' ),
			$sender,
			rawurlencode( $sender ),
		);

		return new ScrubbedLogger( $this->logger, new Redactor( $literals ) );
	}

	/**
	 * A redactor loaded with whatever literal secrets the current configuration holds.
	 *
	 * Built per call rather than cached: a configuration broken enough that get_credentials()
	 * throws must still get the shape-matching layer, and must not leave a literal-less
	 * redactor behind for the next send once it is fixed.
	 *
	 * @return Redactor
	 */
	private function redactor() {
		try {
			return new Redactor( $this->settings->get_credentials()->getSecretLiterals() );
		} catch ( \Throwable $e ) {
			// No credentials to blank by literal. The patterns still apply, and they are the
			// layer that catches a value we were never given in the first place.
			return new Redactor();
		}
	}

	/**
	 * Builds the transport from the current configuration and sends one message.
	 *
	 * @param array $atts wp_mail()'s arguments.
	 * @return void
	 * @throws GraphException On any failure, configuration included.
	 */
	private function deliver( array $atts ) {
		$problem = $this->settings->get_configuration_problem();

		if ( '' !== $problem ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- log-bound; escaped by whoever renders it.
			throw new GraphException( $problem );
		}

		$credentials = $this->settings->get_credentials();
		$redactor    = $this->redactor();
		$logger      = $this->scrubbed_logger();

		$tokens = new TokenProvider(
			$credentials,
			$this->http,
			$this->cache,
			$redactor,
			$this->settings->get_login_base_url()
		);

		$mailer = new GraphMailer(
			$tokens,
			$this->http,
			$redactor,
			$this->settings->get_sender_mailbox(),
			$this->settings->should_save_to_sent(),
			$this->settings->get_graph_base_url(),
			$logger
		);

		$parser  = new WpMailParser( $logger );
		$message = $parser->parse( $atts );

		$this->apply_forced_from( $message );

		$mailer->send( $message );
	}

	/**
	 * App-only Graph sends as /users/{sender} and Exchange rejects a mismatched From, so the
	 * configured mailbox always wins. When the site asked for something else, say so loudly and
	 * keep the requested address reachable as a Reply-To rather than dropping it.
	 *
	 * The wp_mail_from and wp_mail_from_name filters are applied first, as wp_mail() itself
	 * would, so a site that sets its From that way is honoured for the name and warned about
	 * the address. WordPress's fabricated wordpress@site default only exists inside core's own
	 * PHPMailer path and is deliberately not reproduced here — it would warn on every send.
	 *
	 * @param Message $message The parsed message, carrying any requested From.
	 * @return void
	 */
	private function apply_forced_from( Message $message ) {
		/** This filter is documented in wp-includes/pluggable.php */
		$requested = trim( (string) apply_filters( 'wp_mail_from', $message->getFromAddress() ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's own filter, applied as wp_mail() itself would.

		/** This filter is documented in wp-includes/pluggable.php */
		$name = trim( (string) apply_filters( 'wp_mail_from_name', $message->getFromName() ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's own filter, applied as wp_mail() itself would.

		$sender = $this->settings->get_sender_mailbox();

		$message->setFrom( $sender, $name );

		if ( '' === $requested || 0 === strcasecmp( $requested, $sender ) ) {
			return;
		}

		// The domain only: with a contact form, the requested address can be a visitor's.
		$domain = is_email( $requested ) ? 'an address at ' . substr( (string) strrchr( $requested, '@' ), 1 ) : 'something that is not an email address';

		$this->scrubbed_logger()->warning(
			'Missivus: forcing From to the configured sender mailbox; wp_mail asked for ' . $domain
			. '. Set the From address to the shared mailbox to silence this.'
		);

		// Only when nothing else claimed Reply-To, so an explicit one is never clobbered.
		if ( ! $message->hasReplyTo() ) {
			$message->addReplyTo( $requested, $name );
		}
	}

	/**
	 * The failure policy: announce on wp_mail_failed, then either report failure or hand the email
	 * to WordPress's own mailer — but only when the operator explicitly opted into that.
	 *
	 * Takes strings and not the exception: an exception's stack trace holds the arguments of the
	 * calls that made it, the original failure among them.
	 *
	 * @param string $message   The public message.
	 * @param string $reference Its reference.
	 * @param array  $atts      wp_mail()'s arguments.
	 * @return null|false Null to run the fallback; false to make wp_mail() report failure.
	 */
	private function announce_failure( $message, $reference, array $atts ) {
		// The same data core attaches, which is the caller's own arguments, plus the reference.
		$atts['missivus_reference'] = $reference;

		$error = new \WP_Error( 'wp_mail_failed', $message, $atts );

		/** This action is documented in wp-includes/pluggable.php */
		do_action( 'wp_mail_failed', $error ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's own failure hook; loggers listen for it.

		if ( ! $this->settings->should_fallback() ) {
			return false;
		}

		$this->scrubbed_logger()->error( 'Missivus: falling back to the WordPress default mailer' );

		return null;
	}
}
