<?php
/**
 * Missivus — send WordPress email through the Microsoft Graph API.
 *
 * @package Missivus
 * @link    https://github.com/Missivus/missivus-wordpress
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Missivus\Adapter;

use Solvetus\Missivus\Contract\TokenCacheInterface;

/**
 * TokenCacheInterface over transients, which persist across requests — a token cached only for
 * the lifetime of one PHP request would mean a token round-trip on every single email.
 *
 * The key arrives as `missivus.token.<sha1>` — 55 characters, comfortably under the transient
 * name ceiling, and per-site on multisite, which matches per-site configuration.
 */
class TokenCache implements TokenCacheInterface {

	/**
	 * Reads one cached token.
	 *
	 * @param string $key Cache key.
	 * @return string|null The cached value, or null when absent or expired.
	 */
	public function get( $key ) {
		$value = get_transient( $key );

		// A plain string is a token cached by 0.1.3: ignored, and replaced on the next request.
		return is_array( $value ) && isset( $value['token'] ) && is_string( $value['token'] ) && '' !== $value['token']
			? $value['token']
			: null;
	}

	/**
	 * Stores one token.
	 *
	 * @param string $key        Cache key.
	 * @param string $value      The token.
	 * @param int    $ttl_seconds Seconds until the entry must be treated as absent.
	 * @return void
	 */
	public function set( $key, $value, $ttl_seconds ) {
		$ttl_seconds = (int) $ttl_seconds;

		// A TTL of zero would mean "never expire", which must not happen to a bearer token.
		if ( $ttl_seconds <= 0 ) {
			return;
		}

		// Wrapped, because Settings → All Settings (/wp-admin/options.php) prints string options in
		// full and shows an array only as SERIALIZED DATA. Not encryption: docs/SECURITY.md, 8.
		set_transient( $key, array( 'token' => $value ), $ttl_seconds );
	}

	/**
	 * Drops one token. Called after a 401, so the single retry uses a fresh one.
	 *
	 * @param string $key Cache key.
	 * @return void
	 */
	public function delete( $key ) {
		delete_transient( $key );
	}
}
