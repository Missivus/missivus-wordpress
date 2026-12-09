<?php
/**
 * Missivus — uninstall cleanup.
 *
 * Deletes the stored settings, on every site of a network: what stays behind includes a working
 * client secret. The token transients are not enumerated here: their keys are derived from the
 * credentials and they expire on their own within the hour.
 *
 * @package Missivus
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

if ( is_multisite() ) {
	$missivus_site_ids = get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	);

	foreach ( $missivus_site_ids as $missivus_site_id ) {
		delete_blog_option( $missivus_site_id, 'missivus_settings' );
	}
} else {
	delete_option( 'missivus_settings' );
}
