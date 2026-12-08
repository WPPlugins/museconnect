<?php
/**
 * Idempotency-Key claim, replay, and conflict handling for mutating checkout routes.
 *
 * @package MuseConnect
 */

namespace MuseConnect\Checkout;

use MuseConnect\Installer;
use MuseConnect\Security\Idempotency_Store;
use MuseConnect\Security\Signature_Verifier;
use WP_REST_Request;
use WP_REST_Response;

defined( 'ABSPATH' ) || exit;

/**
 * Wraps a handler with Idempotency-Key replay semantics. May return WP_REST_Response
 * because replay is an HTTP concern.
 */
final class Idempotency_Guard {

	/**
	 * Idempotency-Key store.
	 *
	 * @var Idempotency_Store
	 */
	private Idempotency_Store $store;

	/**
	 * Settled Complete replay when a claim has no stored response.
	 *
	 * @var callable(WP_REST_Request): (?WP_REST_Response)
	 */
	private $settled_replay;

	/**
	 * Wire collaborators.
	 *
	 * @param Idempotency_Store                              $store          Store.
	 * @param callable(WP_REST_Request): (?WP_REST_Response) $settled_replay Complete settled-state callback.
	 */
	public function __construct( Idempotency_Store $store, callable $settled_replay ) {
		$this->store          = $store;
		$this->settled_replay = $settled_replay;
	}

	/**
	 * Trimmed Idempotency-Key, or an empty string when the header is absent.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 */
	public function idempotency_key( WP_REST_Request $request ): string {
		$raw = $request->get_header( 'idempotency_key' );
		if ( is_array( $raw ) ) {
			$raw = reset( $raw );
		}
		return trim( (string) $raw );
	}

	/**
	 * Replay or record an Idempotency-Key around a mutating handler.
	 *
	 * @param WP_REST_Request              $request Incoming request.
	 * @param callable(): WP_REST_Response $handler Route handler.
	 * @throws \Throwable Whatever the handler throws, after the claim is released.
	 */
	public function idempotent( WP_REST_Request $request, callable $handler ): WP_REST_Response {
		try {
			return $this->idempotent_inner( $request, $handler );
		} finally {
			Signature_Verifier::reset_verdict();
		}
	}

	/**
	 * Idempotency handling proper.
	 *
	 * @param WP_REST_Request              $request Incoming request.
	 * @param callable(): WP_REST_Response $handler Route handler.
	 * @throws \Throwable Whatever the handler throws, after the claim is released.
	 */
	private function idempotent_inner( WP_REST_Request $request, callable $handler ): WP_REST_Response {
		$key = $this->idempotency_key( $request );
		if ( '' === $key ) {
			return $handler();
		}
		if ( mb_strlen( $key ) > Installer::IDEMPOTENCY_KEY_MAX ) {
			return new WP_REST_Response(
				array(
					'code'    => 'invalid_idempotency_key',
					'content' => sprintf(
						/* translators: %d: maximum Idempotency-Key length in characters. */
						__( 'Idempotency-Key must be %d characters or fewer.', 'museconnect' ),
						Installer::IDEMPOTENCY_KEY_MAX
					),
				),
				400
			);
		}

		$agent  = strtolower( trim( (string) $request->get_header( 'ucp_agent' ) ) );
		$method = strtoupper( $request->get_method() );
		$route  = $method . ' ' . $request->get_route() . '#' . substr( hash( 'sha256', $agent ), 0, 16 );
		if ( strlen( $route ) > Installer::ROUTE_MAX ) {
			// Routing caps session ids so this should not happen; if a route ever outgrows the column,
			// store a deterministic hash (agent scoping included) instead of failing with a 503.
			$route = $method . ' #' . hash( 'sha256', $route );
		}
		$hash = $this->idempotency_body_hash( $request );

		for ( $attempt = 0; $attempt < 2; $attempt++ ) {
			try {
				$claimed = $this->store->claim( $route, $key, $hash );
			} catch ( \RuntimeException ) {
				$unavailable = new WP_REST_Response(
					array(
						'code'    => 'idempotency_unavailable',
						'content' => __( 'The request could not be recorded for replay protection. Nothing was done; retry shortly.', 'museconnect' ),
					),
					503
				);
				$unavailable->header( 'Retry-After', '1' );
				return $unavailable;
			}
			if ( $claimed ) {
				return $this->run_claimed( $request, $handler, $route, $key );
			}
			$replay = $this->replay_or_conflict( $request, $route, $key, $hash );
			if ( null !== $replay ) {
				return $replay;
			}
		}//end for

		return $this->key_conflict();
	}

	/**
	 * Idempotency hash: SHA-256 of the raw request bytes, so any byte difference is a different request.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 */
	private function idempotency_body_hash( WP_REST_Request $request ): string {
		return hash( 'sha256', (string) $request->get_body() );
	}

	/**
	 * Run the handler under a claim and record its response.
	 *
	 * @param WP_REST_Request              $request Incoming request.
	 * @param callable(): WP_REST_Response $handler Route handler.
	 * @param string                       $route   Scoped route.
	 * @param string                       $key     Idempotency-Key.
	 * @throws \Throwable Whatever the handler throws, after the claim is released.
	 */
	private function run_claimed( WP_REST_Request $request, callable $handler, string $route, string $key ): WP_REST_Response {
		try {
			$response = $handler();
		} catch ( \Throwable $e ) {
			$this->store->release( $route, $key );
			throw $e;
		}
		if ( $response->get_status() >= 500 || 429 === $response->get_status() ) {
			$this->store->release( $route, $key );
			return $response;
		}

		$body   = (string) wp_json_encode( $response->get_data() );
		$stored = $this->store->store( $route, $key, $response->get_status(), $body )
			|| $this->store->store( $route, $key, $response->get_status(), $body );
		if ( ! $stored ) {
			/**
			 * Fires when a response could not be recorded for Idempotency-Key replay.
			 *
			 * @since 0.1.0
			 * @param string $route  Scoped route.
			 * @param string $key    Idempotency-Key.
			 * @param int    $status HTTP status of the unrecorded response.
			 */
			do_action( 'museconnect_idempotency_store_failed', $route, $key, $response->get_status() );
			$settled = ( $this->settled_replay )( $request );
			// Complete may release when nothing settled is available to replay.
			// Create/Update/Cancel keep the claim so a same-key retry cannot re-run the handler.
			if ( null === $settled && str_ends_with( (string) $request->get_route(), '/complete' ) ) {
				$this->store->release( $route, $key );
			}
		}
		return $response;
	}

	/**
	 * Stored replay, the settled checkout state, or 409.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @param string          $route   Scoped route.
	 * @param string          $key     Idempotency-Key.
	 * @param string          $hash    SHA-256 of the raw request body.
	 */
	private function replay_or_conflict( WP_REST_Request $request, string $route, string $key, string $hash ): ?WP_REST_Response {
		$existing = $this->store->find( $route, $key );
		if ( null === $existing ) {
			return null;
		}
		$stored = (string) $existing['request_hash'];
		if ( '' === $stored || strlen( $stored ) !== strlen( $hash ) || ! hash_equals( $stored, $hash ) ) {
			return $this->key_conflict();
		}

		if ( null !== $existing['response_code'] && null !== $existing['response_body'] ) {
			$decoded = json_decode( (string) $existing['response_body'] );
			return new WP_REST_Response( is_object( $decoded ) || is_array( $decoded ) ? $decoded : array(), (int) $existing['response_code'] );
		}

		$settled = ( $this->settled_replay )( $request );
		if ( null !== $settled ) {
			return $settled;
		}

		/**
		 * Filters how many seconds an unanswered Idempotency-Key claim blocks identical retries.
		 *
		 * @since 0.1.0
		 * @param int $seconds Default 600.
		 */
		$stale_after = max( 0, (int) apply_filters( 'museconnect_idempotency_stale_seconds', 10 * MINUTE_IN_SECONDS ) );
		$created     = '' !== $existing['created_at'] ? strtotime( $existing['created_at'] . ' UTC' ) : false;
		if ( false !== $created && ( time() - $created ) >= $stale_after ) {
			$this->store->release( $route, $key );
			return null;
		}

		return $this->key_conflict();
	}

	/**
	 * 409 for a key bound to another payload or still in flight.
	 */
	private function key_conflict(): WP_REST_Response {
		return new WP_REST_Response(
			array(
				'code'    => 'idempotency_key_reused',
				'content' => __( 'This Idempotency-Key was already used with a different payload or is still in flight.', 'museconnect' ),
			),
			409
		);
	}
}
