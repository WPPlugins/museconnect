<?php
/**
 * Per-IP rate limit for public catalog search, lookup, and product detail.
 *
 * @package MuseConnect
 */

namespace MuseConnect\Catalog;

use MuseConnect\Checkout\Session_Limiter;

defined( 'ABSPATH' ) || exit;

/**
 * Caps unauthenticated catalog requests per client IP in a fixed one-minute window.
 *
 * A slot is reserved atomically (conditional UPDATE, or wp_cache_incr with an external object
 * cache), so parallel requests cannot all pass a stale "under the cap" read. Each IP uses one
 * counter row that expires at the next minute boundary.
 */
final class Catalog_Rate_Limiter {

	private const CACHE_GROUP = 'museconnect_limits';

	/**
	 * Reserve one request slot for this client. Returns a 429 response when the cap is reached,
	 * otherwise null (the request is counted and may run). A refused request is not counted.
	 *
	 * @param \WP_REST_Request $request Incoming catalog request.
	 */
	public static function acquire( \WP_REST_Request $request ): ?\WP_REST_Response {
		unset( $request );

		/**
		 * Filters how many catalog search/lookup/product requests one IP may make per minute.
		 *
		 * Zero or less disables the per-IP cap.
		 *
		 * @since 0.1.0
		 *
		 * @param int $cap Maximum requests per IP per minute. Default 60.
		 */
		$cap = (int) apply_filters( 'museconnect_catalog_rate_limit', 60 );
		if ( $cap < 1 ) {
			return null;
		}

		$key = self::counter_key();
		if ( '' === $key ) {
			return null;
		}

		$allowed = wp_using_ext_object_cache()
			? self::reserve_in_cache( $key, $cap )
			: self::reserve_in_db( $key, $cap );

		return $allowed ? null : self::response( self::retry_after() );
	}

	/**
	 * Atomic reserve against the external object cache.
	 *
	 * @param string $key Counter key.
	 * @param int    $cap Cap per window.
	 */
	private static function reserve_in_cache( string $key, int $cap ): bool {
		wp_cache_add( $key, 0, self::CACHE_GROUP, self::retry_after() );
		$count = wp_cache_incr( $key, 1, self::CACHE_GROUP );
		if ( false === $count ) {
			return true;
		}
		if ( (int) $count > $cap ) {
			wp_cache_decr( $key, 1, self::CACHE_GROUP );
			return false;
		}
		return true;
	}

	/**
	 * Atomic reserve against wp_options: one INSERT ... ON DUPLICATE KEY UPDATE that creates
	 * the row or increments it only while it is under the cap.
	 *
	 * @param string $key Counter key (transient name).
	 * @param int    $cap Cap per window.
	 */
	private static function reserve_in_db( string $key, int $cap ): bool {
		return Session_Limiter::bump_db_counter( $key, time() + self::retry_after(), $cap );
	}

	/**
	 * Counter key for this client, or empty when no client address is known.
	 */
	private static function counter_key(): string {
		$ip = Session_Limiter::client_ip();
		return '' === $ip ? '' : 'museconnect_catalog_' . md5( $ip );
	}

	/**
	 * Seconds until the next minute boundary. At least 1.
	 */
	private static function retry_after(): int {
		$expiry = ( (int) floor( time() / MINUTE_IN_SECONDS ) + 1 ) * MINUTE_IN_SECONDS;
		return max( 1, $expiry - time() );
	}

	/**
	 * Spec-shaped refusal. Nothing is queried.
	 *
	 * @param int $retry_after Seconds the client should wait.
	 */
	private static function response( int $retry_after ): \WP_REST_Response {
		$response = new \WP_REST_Response(
			array(
				'code'    => 'rate_limited',
				'content' => __( 'Too many catalog requests. Try again later.', 'museconnect' ),
			),
			429
		);
		$response->header( 'Retry-After', (string) max( 1, $retry_after ) );
		return $response;
	}
}
