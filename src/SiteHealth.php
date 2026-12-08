<?php
/**
 * Missivus — send WordPress email through the Microsoft Graph API.
 *
 * @package Missivus
 * @link    https://github.com/Missivus/missivus-wordpress
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Missivus;

/**
 * A line in Tools → Site Health: does this PHP have the security fixes released on
 * 19 November 2026?
 *
 * A recommendation, never a critical issue. Debian, Ubuntu and others backport fixes without
 * changing the version number, so an old number is a reason to ask, not proof of a problem.
 */
class SiteHealth {

	/**
	 * The first release of each PHP branch with the fixes. A branch that is not listed is not
	 * warned about.
	 *
	 * Mirrors PATCHED_RELEASES in missivus-matomo, Diagnostic/PhpSecurityReleaseCheck.php. That
	 * class is Matomo's, not part of the vendored transport.
	 *
	 * @var array
	 */
	const PATCHED_RELEASES = array(
		'8.3' => '8.3.37',
		'8.4' => '8.4.28',
		'8.5' => '8.5.13',
	);

	/**
	 * The site_status_tests filter. WordPress's weekly check runs from cron, with no user, and
	 * keeps only the number of results.
	 *
	 * @param array $tests The registered tests.
	 * @return array
	 */
	public static function add_test( $tests ) {
		if ( wp_doing_cron() || current_user_can( 'view_site_health_checks' ) ) {
			$tests['direct']['missivus_php_release'] = array(
				'label' => __( 'Missivus: PHP security release', 'missivus' ),
				'test'  => array( __CLASS__, 'run' ),
			);
		}

		return $tests;
	}

	/**
	 * The test itself.
	 *
	 * @param string $version A PHP version; the default is the running one.
	 * @return array
	 */
	public static function run( $version = PHP_VERSION ) {
		$patched = self::is_patched( $version );

		return array(
			'label'       => $patched
				? __( 'PHP has the November 2026 security fixes', 'missivus' )
				: __( 'PHP may be missing the November 2026 security fixes', 'missivus' ),
			'status'      => $patched ? 'good' : 'recommended',
			'badge'       => array(
				'label' => __( 'Security', 'missivus' ),
				'color' => 'blue',
			),
			'description' => '<p>' . esc_html(
				sprintf(
					/* translators: %s: a PHP version number. */
					__( 'This site runs PHP %s. Linux distributions often add security fixes without changing the version number, so if in doubt, ask your host.', 'missivus' ),
					$version
				)
			) . '</p>',
			'actions'     => '',
			'test'        => 'missivus_php_release',
		);
	}

	/**
	 * Whether a PHP version is at or past the patched release of its branch.
	 *
	 * @param string $version A PHP version, possibly with a distribution suffix.
	 * @return bool
	 */
	public static function is_patched( $version ) {
		$branch = implode( '.', array_slice( explode( '.', $version ), 0, 2 ) );

		return ! isset( self::PATCHED_RELEASES[ $branch ] )
			|| version_compare( $version, self::PATCHED_RELEASES[ $branch ], '>=' );
	}
}
