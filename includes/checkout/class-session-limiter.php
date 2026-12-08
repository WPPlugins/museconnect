<?php
/**
 * Caps guest checkout creation so unfinished sessions cannot fill the table.
 *
 * @package MuseConnect
 */

namespace MuseConnect\Checkout;

use MuseConnect\Installer;

defined( 'ABSPATH' ) || exit;

/**
 * Open-session and per-IP create limits for POST /checkout-sessions.
 */
final class Session_Limiter {

	private const CACHE_GROUP = 'museconnect_limits';

	/**
	 * A 429 response when this create must not insert a row, otherwise null.
	 *
	 * @param \WP_REST_Request $request Incoming create request.
	 */
	public static function blocked( \WP_REST_Request $request ): ?\WP_REST_Response {
		unset( $request );

		/**
		 * Filters how many non-terminal checkout sessions may exist at once.
		 *
		 * Zero or less disables the open-session cap.
		 *
		 * @since 0.1.0
		 *
		 * @param int $cap Maximum open sessions. Default 5000.
		 */
		$open_cap = (int) apply_filters( 'museconnect_max_open_sessions', 5000 );

		/**
		 * Filters how many checkout creates one IP may make per hour.
		 *
		 * Zero or less disables the per-IP cap.
		 *
		 * @since 0.1.0
		 *
		 * @param int $cap Maximum creates per IP per hour. Default 50.
		 */
		$ip_cap = (int) apply_filters( 'museconnect_max_creates_per_ip_per_hour', 50 );

		if ( $ip_cap >= 1 && self::ip_count() >= $ip_cap ) {
			return self::response( self::ip_retry_after() );
		}

		$open_count = ( $open_cap >= 1 ) ? self::open_count() : 0;
		if ( $open_cap >= 1 && $open_count >= $open_cap ) {
			return self::response( 60 );
		}

		/**
		 * Filters the fraction of the open-session cap reserved for signed creates.
		 *
		 * When open sessions reach this ratio of museconnect_max_open_sessions, creates
		 * without a passing signature verdict are refused (429). Zero or less disables
		 * the soft reserve.
		 *
		 * @since 0.1.1
		 *
		 * @param float $ratio Ratio in (0, 1]. Default 0.8.
		 */
		$reserve_ratio = (float) apply_filters( 'museconnect_open_sessions_reserve_ratio', 0.8 );
		if ( $open_cap >= 1 && $reserve_ratio > 0.0 ) {
			$reserve_ratio = min( 1.0, $reserve_ratio );
			$reserve_floor = (int) ceil( $open_cap * $reserve_ratio );
			if ( $open_count >= $reserve_floor && 'pass' !== \MuseConnect\Security\Signature_Verifier::verdict() ) {
				return self::response( 60 );
			}
		}

		return null;
	}

	/**
	 * Count one accepted create against the caller's hourly window.
	 *
	 * The window is fixed: the first create of an hour sets the expiry and later ones keep it.
	 */
	public static function record_accepted(): void {
		$key = self::counter_key();
		if ( '' === $key ) {
			return;
		}
		$expiry = ( (int) floor( time() / HOUR_IN_SECONDS ) + 1 ) * HOUR_IN_SECONDS;

		if ( wp_using_ext_object_cache() ) {
			wp_cache_add( $key, 0, self::CACHE_GROUP, max( 1, $expiry - time() ) );
			wp_cache_incr( $key, 1, self::CACHE_GROUP );
			return;
		}

		self::bump_db_counter( $key, $expiry );
	}

	/**
	 * Atomically add one to a transient-backed counter in wp_options, in a single statement.
	 *
	 * The add_option() API is not used: when this request already cached the row as missing, its
	 * INSERT ... ON DUPLICATE KEY UPDATE would reset a counter that a parallel request created.
	 * Shared with Catalog_Rate_Limiter.
	 *
	 * @param string $key    Transient name (without the _transient_ prefix).
	 * @param int    $expiry Unix time the window ends; written only when the row is created.
	 * @param int    $cap    When 1 or more, only increment while the stored count is below it.
	 * @return bool True when the count was incremented (or created), false when the cap was reached.
	 */
	public static function bump_db_counter( string $key, int $expiry, int $cap = 0 ): bool {
		global $wpdb;

		// Lets core delete the row pair once the window has expired, so the next window starts fresh.
		get_transient( $key );

		$name    = '_transient_' . $key;
		$timeout = '_transient_timeout_' . $key;
		if ( $cap >= 1 ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- atomic counter; cache invalidated below.
			$affected = $wpdb->query( $wpdb->prepare( "INSERT INTO %i (option_name, option_value, autoload) VALUES (%s, '1', 'no') ON DUPLICATE KEY UPDATE option_value = IF(CAST(option_value AS UNSIGNED) < %d, CAST(option_value AS UNSIGNED) + 1, option_value)", $wpdb->options, $name, $cap ) );
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- atomic counter; cache invalidated below.
			$affected = $wpdb->query( $wpdb->prepare( "INSERT INTO %i (option_name, option_value, autoload) VALUES (%s, '1', 'no') ON DUPLICATE KEY UPDATE option_value = CAST(option_value AS UNSIGNED) + 1", $wpdb->options, $name ) );
		}
		$affected = (int) $affected;

		// 1 = row created (new window), 2 = row incremented, 0 = left unchanged at the cap.
		if ( 1 === $affected ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- paired timeout row for the counter above.
			$wpdb->query( $wpdb->prepare( "INSERT INTO %i (option_name, option_value, autoload) VALUES (%s, %s, 'no') ON DUPLICATE KEY UPDATE option_value = VALUES(option_value)", $wpdb->options, $timeout, (string) $expiry ) );
		}
		wp_cache_delete( $name, 'options' );
		wp_cache_delete( $timeout, 'options' );
		wp_cache_delete( 'notoptions', 'options' );

		return 1 === $affected || 2 === $affected;
	}

	/**
	 * Accepted creates by this client in the current hour.
	 */
	private static function ip_count(): int {
		$key = self::counter_key();
		if ( '' === $key ) {
			return 0;
		}
		if ( wp_using_ext_object_cache() ) {
			return (int) wp_cache_get( $key, self::CACHE_GROUP );
		}
		return (int) get_transient( $key );
	}

	/**
	 * Counter key for this client and hour, or empty when no client address is known.
	 */
	private static function counter_key(): string {
		$ip = self::client_ip();
		return '' === $ip ? '' : 'museconnect_create_' . md5( $ip ) . '_' . gmdate( 'YmdH' );
	}

	/**
	 * REMOTE_ADDR, or the merchant-chosen proxy header when it holds a valid IP.
	 *
	 * Public so other per-IP limiters (catalog) share the same trusted-proxy rules.
	 */
	public static function client_ip(): string {
		/**
		 * Filters the $_SERVER key that carries the real client IP behind a trusted proxy.
		 *
		 * Empty (the default) ignores proxy headers, so a client cannot choose its own counter.
		 *
		 * @since 0.1.0
		 *
		 * @param string $header Server variable name, for example HTTP_X_FORWARDED_FOR.
		 */
		$header = apply_filters( 'museconnect_trusted_proxy_header', '' );
		if ( is_string( $header ) && '' !== $header && isset( $_SERVER[ $header ] ) && is_string( $_SERVER[ $header ] ) ) {
			$parts     = explode( ',', sanitize_text_field( wp_unslash( $_SERVER[ $header ] ) ) );
			$candidate = trim( (string) end( $parts ) );
			if ( false !== filter_var( $candidate, FILTER_VALIDATE_IP ) ) {
				return $candidate;
			}
		}
		return isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
	}

	/**
	 * Unexpired sessions that are not completed or canceled.
	 */
	private static function open_count(): int {
		global $wpdb;
		$table = Installer::sessions_table();
		$count = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM %i WHERE status NOT IN ( %s, %s ) AND expires_at > UTC_TIMESTAMP()',
				$table,
				'completed',
				'canceled'
			)
		);
		return (int) $count;
	}

	/**
	 * Seconds until the per-IP counter's hour boundary. At least 1.
	 */
	private static function ip_retry_after(): int {
		$expiry = ( (int) floor( time() / HOUR_IN_SECONDS ) + 1 ) * HOUR_IN_SECONDS;
		return max( 1, $expiry - time() );
	}

	/**
	 * Spec-shaped refusal. Nothing is written.
	 *
	 * @param int $retry_after Seconds the client should wait.
	 */
	private static function response( int $retry_after ): \WP_REST_Response {
		$response = new \WP_REST_Response(
			array(
				'code'    => 'rate_limited',
				'content' => __( 'Too many open checkouts. Try again later.', 'museconnect' ),
			),
			429
		);
		$response->header( 'Retry-After', (string) max( 1, $retry_after ) );
		return $response;
	}
}
