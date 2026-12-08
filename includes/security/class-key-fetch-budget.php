<?php
/**
 * Caps remote key fetches so one caller cannot fill options or spend every download.
 *
 * @package MuseConnect
 */

namespace MuseConnect\Security;

use MuseConnect\Checkout\Session_Limiter;

defined( 'ABSPATH' ) || exit;

/**
 * Per-IP and global fetch budgets, plus a capped registry of failed key URLs.
 */
final class Key_Fetch_Budget {

	private const CACHE_GROUP     = 'museconnect_key_fetch';
	private const FAILED_REGISTRY = 'museconnect_key_fetch_failed';
	private const GLOBAL_PREFIX   = 'museconnect_key_fetch_g_';
	private const IP_PREFIX       = 'museconnect_key_fetch_ip_';

	/**
	 * Whether a new outbound fetch may run for this URL.
	 *
	 * Cache hits must not call this. Refusals write nothing.
	 *
	 * @param string $url HTTPS key document URL.
	 */
	public static function allow_fetch( string $url ): bool {
		unset( $url );

		$global_cap = self::global_cap();
		$ip_cap     = self::ip_cap();
		if ( $global_cap < 1 && $ip_cap < 1 ) {
			return true;
		}

		$expiry = ( (int) floor( time() / HOUR_IN_SECONDS ) + 1 ) * HOUR_IN_SECONDS;
		$ttl    = max( 1, $expiry - time() );

		// Reserve the per-IP slot first so one caller cannot spend the store budget alone.
		if ( $ip_cap >= 1 ) {
			$ip = Session_Limiter::client_ip();
			if ( '' === $ip ) {
				return false;
			}
			if ( ! self::reserve( self::IP_PREFIX . md5( $ip ) . '_' . gmdate( 'YmdH' ), $expiry, $ttl, $ip_cap ) ) {
				return false;
			}
		}

		if ( $global_cap >= 1 && ! self::reserve( self::GLOBAL_PREFIX . gmdate( 'YmdH' ), $expiry, $ttl, $global_cap ) ) {
			return false;
		}

		return true;
	}

	/**
	 * Whether a negative-cache row may be written for this URL.
	 *
	 * Successful key caches do not use this registry. Entries expire with the miss TTL.
	 *
	 * @param string $url HTTPS key document URL.
	 * @param int    $ttl Seconds the miss will live.
	 */
	public static function allow_miss_write( string $url, int $ttl ): bool {
		/**
		 * Filters how many distinct failed key URLs may be remembered at once.
		 *
		 * Zero or less disables the failed-address cap.
		 *
		 * @since 0.1.1
		 *
		 * @param int $cap Maximum failed URLs. Default 32.
		 */
		$cap = (int) apply_filters( 'museconnect_remote_key_fetch_max_urls', 32 );
		if ( $cap < 1 ) {
			return true;
		}

		$hash = self::url_hash( $url );
		$now  = time();
		$list = get_transient( self::FAILED_REGISTRY );
		if ( ! is_array( $list ) ) {
			$list = array();
		}

		$fresh = array();
		foreach ( $list as $key => $expires ) {
			if ( is_string( $key ) && is_numeric( $expires ) && (int) $expires > $now ) {
				$fresh[ $key ] = (int) $expires;
			}
		}

		if ( isset( $fresh[ $hash ] ) ) {
			$fresh[ $hash ] = $now + max( 1, $ttl );
			set_transient( self::FAILED_REGISTRY, $fresh, max( 1, $ttl ) );
			return true;
		}

		if ( count( $fresh ) >= $cap ) {
			return false;
		}

		$fresh[ $hash ] = $now + max( 1, $ttl );
		set_transient( self::FAILED_REGISTRY, $fresh, max( 1, $ttl ) );
		return true;
	}

	/**
	 * Atomically reserve one fetch against a counter.
	 *
	 * @param string $key    Counter key.
	 * @param int    $expiry Unix expiry for a new DB row.
	 * @param int    $ttl    Object-cache TTL.
	 * @param int    $cap    Maximum count in this window.
	 */
	private static function reserve( string $key, int $expiry, int $ttl, int $cap ): bool {
		if ( wp_using_ext_object_cache() ) {
			wp_cache_add( $key, 0, self::CACHE_GROUP, $ttl );
			$current = (int) wp_cache_get( $key, self::CACHE_GROUP );
			if ( $current >= $cap ) {
				return false;
			}
			$next = wp_cache_incr( $key, 1, self::CACHE_GROUP );
			return false !== $next && (int) $next <= $cap;
		}
		return Session_Limiter::bump_db_counter( $key, $expiry, $cap );
	}

	/**
	 * Store-wide hourly fetch cap.
	 */
	private static function global_cap(): int {
		/**
		 * Filters how many remote key downloads the store may make per hour.
		 *
		 * Zero or less disables the global cap.
		 *
		 * @since 0.1.1
		 *
		 * @param int $cap Maximum fetches per hour. Default 60.
		 */
		return (int) apply_filters( 'museconnect_remote_key_fetches_per_hour', 60 );
	}

	/**
	 * Per-client-IP hourly fetch cap.
	 */
	private static function ip_cap(): int {
		/**
		 * Filters how many remote key downloads one IP may make per hour.
		 *
		 * Zero or less disables the per-IP cap.
		 *
		 * @since 0.1.1
		 *
		 * @param int $cap Maximum fetches per IP per hour. Default 10.
		 */
		return (int) apply_filters( 'museconnect_remote_key_fetches_per_ip_per_hour', 10 );
	}

	/**
	 * Stable hash for a key URL.
	 *
	 * @param string $url HTTPS URL.
	 */
	private static function url_hash( string $url ): string {
		return substr( hash( 'sha256', $url ), 0, 32 );
	}
}
