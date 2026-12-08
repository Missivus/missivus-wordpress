<?php
/**
 * The PHP security release line in Site Health.
 *
 * @package Missivus\Tests
 */

// phpcs:ignoreFile -- tests.

namespace Missivus\Tests\Unit;

use Missivus\SiteHealth;
use Missivus\Tests\Support\MissivusTestCase;

class SiteHealthTest extends MissivusTestCase {

	public function testPatchedAndUnknownVersionsGiveNoWarning() {
		foreach ( array( '8.3.37', '8.3.38', '8.4.28', '8.4.28-1+deb13u1', '8.5.13', '8.6.0', '9.0.0' ) as $version ) {
			$this->assertSame( 'good', SiteHealth::run( $version )['status'], $version );
		}
	}

	public function testUnpatchedVersionsGiveARecommendation() {
		foreach ( array( '8.3.36', '8.4.27', '8.4.5-1ubuntu1', '8.5.12' ) as $version ) {
			$result = SiteHealth::run( $version );
			$this->assertSame( 'recommended', $result['status'], $version );
			$this->assertStringContainsString( $version, $result['description'] );
		}
	}

	public function testTheTestNeedsTheCapabilityExceptInCron() {
		$this->assertArrayHasKey( 'missivus_php_release', SiteHealth::add_test( array() )['direct'] );

		\WpTestState::$denied_caps = array( 'view_site_health_checks' );
		$this->assertSame( array(), SiteHealth::add_test( array() ) );

		\WpTestState::$doing_cron = true;
		$this->assertArrayHasKey( 'missivus_php_release', SiteHealth::add_test( array() )['direct'] );
	}
}
