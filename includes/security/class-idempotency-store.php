<?php
/**
 * Idempotency-Key store for mutating UCP routes.
 *
 * Rows are keyed by (route, idem_key). The response stays NULL while a request
 * is in flight. The raw request body is never stored.
 *
 * @package MuseConnect
 */

namespace MuseConnect\Security;

use MuseConnect\Installer;

defined( 'ABSPATH' ) || exit;

/**
 * Check-and-store against museconnect_idempotency_keys.
 */
final class Idempotency_Store {

	/**
	 * Insert a claim. False when (route, key) already exists.
	 *
	 * A duplicate key is reported as false. Any other storage failure throws, so the caller can
	 * fail closed instead of running the handler without replay protection.
	 *
	 * @param string $route         Method plus route, including the session id.
	 * @param string $key           Trimmed Idempotency-Key.
	 * @param string $request_hash  SHA-256 hex of the raw request body.
	 * @throws \RuntimeException When the row could not be stored and does not already exist.
	 */
	public function claim( string $route, string $key, string $request_hash ): bool {
		global $wpdb;

		$suppress = $wpdb->suppress_errors( true );
		$inserted = $wpdb->insert(
			Installer::idempotency_table(),
			array(
				'route'        => $route,
				'idem_key'     => $key,
				'request_hash' => $request_hash,
				'created_at'   => current_time( 'mysql', true ),
			),
			array( '%s', '%s', '%s', '%s' )
		);
		$wpdb->suppress_errors( $suppress );

		if ( false !== $inserted ) {
			return true;
		}
		if ( null !== $this->find( $route, $key ) ) {
			return false;
		}

		throw new \RuntimeException( 'Idempotency claim could not be stored.' );
	}

	/**
	 * Drop a claim whose handler did not produce a replayable response.
	 *
	 * @param string $route Method plus route.
	 * @param string $key   Idempotency-Key.
	 */
	public function release( string $route, string $key ): void {
		global $wpdb;

		$wpdb->delete(
			Installer::idempotency_table(),
			array(
				'route'    => $route,
				'idem_key' => $key,
			),
			array( '%s', '%s' )
		);
	}

	/**
	 * Record the finished response on a claimed row.
	 *
	 * @param string $route         Method plus route.
	 * @param string $key           Idempotency-Key.
	 * @param int    $response_code HTTP status.
	 * @param string $response_body JSON body.
	 * @return bool False on a database error.
	 */
	public function store( string $route, string $key, int $response_code, string $response_body ): bool {
		/**
		 * Filters whether a finished response may be written for Idempotency-Key replay.
		 *
		 * Returning false simulates a storage failure (tests / degraded DB). Default true.
		 *
		 * @since 0.1.0
		 *
		 * @param bool   $allow         Whether to write.
		 * @param string $route         Scoped route.
		 * @param string $key           Idempotency-Key.
		 * @param int    $response_code HTTP status.
		 */
		if ( ! (bool) apply_filters( 'museconnect_idempotency_allow_store', true, $route, $key, $response_code ) ) {
			return false;
		}

		global $wpdb;

		$updated = $wpdb->update(
			Installer::idempotency_table(),
			array(
				'response_code' => $response_code,
				'response_body' => $response_body,
			),
			array(
				'route'    => $route,
				'idem_key' => $key,
			),
			array( '%d', '%s' ),
			array( '%s', '%s' )
		);

		return false !== $updated;
	}

	/**
	 * Look up a claim. Null response fields mean the request is still in flight.
	 *
	 * @param string $route Method plus route.
	 * @param string $key   Idempotency-Key.
	 * @return array{request_hash: string, response_code: int|null, response_body: string|null, created_at: string}|null
	 */
	public function find( string $route, string $key ): ?array {
		global $wpdb;

		$table = Installer::idempotency_table();
		$row   = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT request_hash, response_code, response_body, created_at FROM %i WHERE route = %s AND idem_key = %s',
				$table,
				$route,
				$key
			),
			ARRAY_A
		);

		if ( ! is_array( $row ) ) {
			return null;
		}

		$code = $row['response_code'];
		$body = $row['response_body'];

		return array(
			'request_hash'  => (string) $row['request_hash'],
			'response_code' => ( null === $code || '' === $code ) ? null : (int) $code,
			'response_body' => null === $body ? null : (string) $body,
			'created_at'    => (string) ( $row['created_at'] ?? '' ),
		);
	}
}
