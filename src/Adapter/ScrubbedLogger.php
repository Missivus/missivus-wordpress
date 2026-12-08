<?php
/**
 * Missivus — send WordPress email through the Microsoft Graph API.
 *
 * @package Missivus
 * @link    https://github.com/Missivus/missivus-wordpress
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Missivus\Adapter;

use Solvetus\Missivus\Contract\LoggerInterface;
use Solvetus\Missivus\Redactor;

/**
 * Puts every line through one redactor on its way to the log, the transport's own lines included.
 *
 * WordPress's default log file, wp-content/debug.log, can often be downloaded by anybody. So a log
 * line is written as if it were public: the redactor given here masks the tenant ID, the client
 * ID and the sender mailbox as well as the secrets.
 */
class ScrubbedLogger implements LoggerInterface {

	/**
	 * Where the lines go.
	 *
	 * @var LoggerInterface
	 */
	private $inner;

	/**
	 * What must not be in them.
	 *
	 * @var Redactor
	 */
	private $redactor;

	/**
	 * Constructor.
	 *
	 * @param LoggerInterface $inner    Where the lines go.
	 * @param Redactor        $redactor What must not be in them.
	 */
	public function __construct( LoggerInterface $inner, Redactor $redactor ) {
		$this->inner    = $inner;
		$this->redactor = $redactor;
	}

	/**
	 * An error.
	 *
	 * @param string $message The line.
	 * @return void
	 */
	public function error( $message ) {
		$this->inner->error( $this->redactor->redact( $message ) );
	}

	/**
	 * A warning.
	 *
	 * @param string $message The line.
	 * @return void
	 */
	public function warning( $message ) {
		$this->inner->warning( $this->redactor->redact( $message ) );
	}

	/**
	 * Debug chatter.
	 *
	 * @param string $message The line.
	 * @return void
	 */
	public function info( $message ) {
		$this->inner->info( $this->redactor->redact( $message ) );
	}
}
