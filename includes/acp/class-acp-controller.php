<?php
/**
 * REST routes for ACP checkout sessions (API-Version 2026-04-17).
 *
 * Thin ACP adapter over Checkout_Service, Charge_Orchestrator, and Idempotency_Guard.
 * Does not implement product feed, cart, orders, or delegate_payment.
 *
 * @package MuseConnect
 */

namespace MuseConnect\Acp;

use MuseConnect\Catalog\Catalog_Query;
use MuseConnect\Checkout\Cart_Calculator;
use MuseConnect\Checkout\Charge_Orchestrator;
use MuseConnect\Checkout\Checkout_Service;
use MuseConnect\Checkout\Checkout_Session;
use MuseConnect\Checkout\Checkout_To_Order;
use MuseConnect\Checkout\Handoff_Controller;
use MuseConnect\Checkout\Idempotency_Guard;
use MuseConnect\Checkout\Session_Limiter;
use MuseConnect\Checkout\Session_Repository;
use MuseConnect\Checkout\Status_Lifecycle;
use MuseConnect\Order_Meta;
use MuseConnect\Payments\Instrument_Sanitizer;
use MuseConnect\Plugin;
use MuseConnect\Security\Agent_Policy;
use MuseConnect\Security\Idempotency_Store;
use MuseConnect\Settings;
use WC_Order;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * POST/GET ACP /checkout_sessions routes under Plugin::ACP_REST_NAMESPACE.
 */
final class Acp_Controller {

	/**
	 * Session store.
	 *
	 * @var Session_Repository
	 */
	private Session_Repository $sessions;

	/**
	 * Status rules.
	 *
	 * @var Status_Lifecycle
	 */
	private Status_Lifecycle $lifecycle;

	/**
	 * Cart totals.
	 *
	 * @var Cart_Calculator
	 */
	private Cart_Calculator $cart;

	/**
	 * Catalog visibility.
	 *
	 * @var Catalog_Query
	 */
	private Catalog_Query $catalog;

	/**
	 * Session to WC_Order.
	 *
	 * @var Checkout_To_Order
	 */
	private Checkout_To_Order $orders;

	/**
	 * Idempotency-Key store.
	 *
	 * @var Idempotency_Store
	 */
	private Idempotency_Store $idempotency;

	/**
	 * Protocol-neutral quoting.
	 *
	 * @var Checkout_Service
	 */
	private Checkout_Service $checkout;

	/**
	 * Protocol-neutral charge path.
	 *
	 * @var Charge_Orchestrator
	 */
	private Charge_Orchestrator $charges;

	/**
	 * Idempotency wrapper.
	 *
	 * @var Idempotency_Guard
	 */
	private Idempotency_Guard $idempotency_guard;

	/**
	 * Wire collaborators.
	 *
	 * @param Session_Repository|null $sessions    Session store.
	 * @param Status_Lifecycle|null   $lifecycle   Status rules.
	 * @param Cart_Calculator|null    $cart        Totals.
	 * @param Catalog_Query|null      $catalog     Visibility.
	 * @param Checkout_To_Order|null  $orders      Order conversion.
	 * @param Idempotency_Store|null  $idempotency Idempotency store.
	 */
	public function __construct(
		?Session_Repository $sessions = null,
		?Status_Lifecycle $lifecycle = null,
		?Cart_Calculator $cart = null,
		?Catalog_Query $catalog = null,
		?Checkout_To_Order $orders = null,
		?Idempotency_Store $idempotency = null
	) {
		$this->sessions    = $sessions ?? new Session_Repository();
		$this->lifecycle   = $lifecycle ?? new Status_Lifecycle();
		$this->cart        = $cart ?? new Cart_Calculator();
		$this->catalog     = $catalog ?? new Catalog_Query();
		$this->orders      = $orders ?? new Checkout_To_Order();
		$this->idempotency = $idempotency ?? new Idempotency_Store();

		$this->checkout          = new Checkout_Service( $this->sessions, $this->lifecycle, $this->cart, $this->catalog );
		$this->charges           = new Charge_Orchestrator( $this->sessions, $this->lifecycle, $this->orders, $this->checkout );
		$this->idempotency_guard = new Idempotency_Guard(
			$this->idempotency,
			function ( WP_REST_Request $request ): ?WP_REST_Response {
				return $this->settled_replay( $request );
			}
		);
	}

	/**
	 * Register ACP checkout routes.
	 */
	public function register_routes(): void {
		add_filter( 'rest_request_after_callbacks', array( $this, 'blocked_envelope' ), 10, 3 );

		$ns = Plugin::ACP_REST_NAMESPACE;
		$id = '(?P<id>' . Session_Repository::ID_PATTERN . ')';

		register_rest_route(
			$ns,
			'/checkout_sessions',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'create_checkout' ),
				'permission_callback' => array( $this, 'permission_check' ),
			)
		);

		register_rest_route(
			$ns,
			'/checkout_sessions/' . $id,
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_checkout' ),
					'permission_callback' => array( $this, 'permission_check' ),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'update_checkout' ),
					'permission_callback' => array( $this, 'permission_check' ),
				),
			)
		);

		register_rest_route(
			$ns,
			'/checkout_sessions/' . $id . '/complete',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'complete_checkout' ),
				'permission_callback' => array( $this, 'permission_check' ),
			)
		);

		register_rest_route(
			$ns,
			'/checkout_sessions/' . $id . '/cancel',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'cancel_checkout' ),
				'permission_callback' => array( $this, 'permission_check' ),
			)
		);
	}

	/**
	 * Bearer token + API-Version. Empty hash means ACP is disabled (401).
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return true|WP_Error
	 */
	public function permission_check( WP_REST_Request $request ) {
		$version = trim( (string) $request->get_header( 'api_version' ) );
		if ( Acp_Serializer::API_VERSION !== $version ) {
			return new WP_Error(
				'acp_api_version',
				$version,
				array( 'status' => 400 )
			);
		}

		$hash = (string) Settings::get( 'acp_bearer_hash' );
		if ( '' === $hash ) {
			return new WP_Error(
				'acp_unauthorized',
				__( 'ACP is not enabled on this store.', 'museconnect' ),
				array( 'status' => 401 )
			);
		}

		$token = $this->bearer_token( $request );
		if ( '' === $token || ! hash_equals( $hash, hash( 'sha256', $token ) ) ) {
			return new WP_Error(
				'acp_unauthorized',
				__( 'Invalid or missing Authorization bearer token.', 'museconnect' ),
				array( 'status' => 401 )
			);
		}

		$policy = $this->caller_policy();
		if ( $policy['blocked'] ) {
			return new WP_Error(
				'agent_blocked',
				__( 'This agent is not allowed to use this store.', 'museconnect' ),
				array( 'status' => 403 )
			);
		}

		return true;
	}

	/**
	 * Turn permission WP_Errors into ACP Error envelopes.
	 *
	 * @param WP_REST_Response|WP_Error|mixed $response Dispatch result so far.
	 * @param array<string, mixed>            $handler  Matched route handler.
	 * @param WP_REST_Request                 $request  Request.
	 * @return mixed
	 */
	public function blocked_envelope( $response, $handler, $request ) {
		unset( $handler );
		if ( ! $response instanceof WP_Error || ! $request instanceof WP_REST_Request ) {
			return $response;
		}
		if ( ! str_starts_with( $request->get_route(), '/' . Plugin::ACP_REST_NAMESPACE . '/' ) ) {
			return $response;
		}

		$code = $response->get_error_code();
		if ( 'acp_api_version' === $code ) {
			return Acp_Serializer::version_error( (string) $response->get_error_message() );
		}
		if ( 'acp_unauthorized' === $code ) {
			return Acp_Serializer::error(
				401,
				'invalid_request',
				'unauthorized',
				(string) $response->get_error_message()
			);
		}
		if ( 'agent_blocked' === $code ) {
			return Acp_Serializer::error(
				403,
				'invalid_request',
				'forbidden',
				(string) $response->get_error_message()
			);
		}
		return $response;
	}

	/**
	 * POST /checkout_sessions → 201.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 */
	public function create_checkout( WP_REST_Request $request ): WP_REST_Response {
		$missing = $this->require_idempotency_key( $request );
		if ( $missing instanceof WP_REST_Response ) {
			return $missing;
		}

		return $this->with_idempotency(
			$request,
			function () use ( $request ) {
				return $this->run_create_checkout( $request );
			}
		);
	}

	/**
	 * Create after idempotency claim.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 */
	private function run_create_checkout( WP_REST_Request $request ): WP_REST_Response {
		$limited = Session_Limiter::blocked( $request );
		if ( $limited instanceof WP_REST_Response ) {
			return $this->reshape_limiter( $limited );
		}

		$body = $this->json_body( $request );
		if ( $body instanceof WP_REST_Response ) {
			return $body;
		}

		$adapted = $this->adapt_body( $body );
		$built   = $this->checkout->build( $adapted, true, $this->caller_policy() );
		if ( isset( $built['error'] ) ) {
			return $this->application_error( $built['error'] );
		}

		$session            = $built['session'];
		$session->agent     = $this->agent_identity();
		$session->signature = 'pass';
		$session->protocol  = 'acp';
		$session->currency  = get_woocommerce_currency();
		if ( ! $this->sessions->insert( $session ) ) {
			return $this->server_error();
		}
		Session_Limiter::record_accepted();

		return new WP_REST_Response( Acp_Serializer::session( $session ), 201 );
	}

	/**
	 * GET /checkout_sessions/{id}.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 */
	public function get_checkout( WP_REST_Request $request ): WP_REST_Response {
		$session = $this->sessions->find_for_protocol( (string) $request->get_param( 'id' ), 'acp' );
		if ( null === $session ) {
			return $this->not_found();
		}
		$session = $this->expire_if_needed( $session );
		$session = $this->resolve_in_progress( $session );
		$session = $this->checkout->apply_mode( $session );
		return new WP_REST_Response( Acp_Serializer::session( $session ), 200 );
	}

	/**
	 * POST /checkout_sessions/{id} (update).
	 *
	 * @param WP_REST_Request $request Incoming request.
	 */
	public function update_checkout( WP_REST_Request $request ): WP_REST_Response {
		$missing = $this->require_idempotency_key( $request );
		if ( $missing instanceof WP_REST_Response ) {
			return $missing;
		}

		return $this->with_idempotency(
			$request,
			function () use ( $request ) {
				return $this->run_update_checkout( $request );
			}
		);
	}

	/**
	 * Update after idempotency claim.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 */
	private function run_update_checkout( WP_REST_Request $request ): WP_REST_Response {
		$body = $this->json_body( $request );
		if ( $body instanceof WP_REST_Response ) {
			return $body;
		}

		$session = $this->sessions->find_for_protocol( (string) $request->get_param( 'id' ), 'acp' );
		if ( null === $session ) {
			return $this->not_found();
		}

		$session = $this->resolve_in_progress( $this->expire_if_needed( $session ) );
		$frozen  = $this->refuse_if_frozen( $session, true );
		if ( $frozen instanceof WP_REST_Response ) {
			return $frozen;
		}
		if ( Status_Lifecycle::CANCELED === $session->status ) {
			return new WP_REST_Response(
				Acp_Serializer::session( $session, $this->lifecycle->canceled_messages() ),
				200
			);
		}

		if ( Status_Lifecycle::REQUIRES_ESCALATION === $session->status && $session->order_id ) {
			return new WP_REST_Response( Acp_Serializer::session( $session ), 200 );
		}

		$adapted = $this->adapt_body( $body, $session );
		$built   = $this->checkout->build( $adapted, true, $this->request_policy( $session ) );
		if ( isset( $built['error'] ) ) {
			return $this->application_error( $built['error'] );
		}

		$policy           = $this->request_policy( $session );
		$next             = $built['session'];
		$next->id         = $session->id;
		$next->agent      = $session->agent;
		$next->currency   = get_woocommerce_currency();
		$next->expires_at = $session->expires_at;
		$next->order_id   = $session->order_id;
		$next->version    = $session->version;
		$next->signature  = $session->signature;
		$next->signer     = $session->signer;
		$next->protocol   = $session->protocol;
		$next->ap2_locked = $session->ap2_locked;
		if ( Status_Lifecycle::REQUIRES_ESCALATION === $next->status && $policy['force_handoff'] && ! Agent_Policy::for_session( $session )['force_handoff'] ) {
			$next->messages = $this->lifecycle->with_sticky_handoff( $next->messages );
		}
		if ( ! $this->sessions->save_unless_locked( $next ) ) {
			return $this->write_refused( $session->id, true );
		}

		return new WP_REST_Response( Acp_Serializer::session( $next ), 200 );
	}

	/**
	 * POST /checkout_sessions/{id}/cancel.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 */
	public function cancel_checkout( WP_REST_Request $request ): WP_REST_Response {
		$missing = $this->require_idempotency_key( $request );
		if ( $missing instanceof WP_REST_Response ) {
			return $missing;
		}

		return $this->with_idempotency(
			$request,
			function () use ( $request ) {
				return $this->run_cancel_checkout( $request );
			}
		);
	}

	/**
	 * Cancel after idempotency claim. 405 when the session is not cancelable.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 */
	private function run_cancel_checkout( WP_REST_Request $request ): WP_REST_Response {
		$session = $this->sessions->find_for_protocol( (string) $request->get_param( 'id' ), 'acp' );
		if ( null === $session ) {
			return $this->not_found();
		}

		$session = $this->resolve_in_progress( $this->expire_if_needed( $session ) );

		if ( $this->is_locked( $session->status ) || Status_Lifecycle::CANCELED === $session->status || $this->is_held( $session ) ) {
			return Acp_Serializer::error(
				405,
				'invalid_request',
				'not_cancelable',
				__( 'This checkout session cannot be canceled.', 'museconnect' )
			);
		}

		$session->status   = Status_Lifecycle::CANCELED;
		$session->messages = $this->lifecycle->canceled_messages();
		if ( ! $this->sessions->save_unless_locked( $session ) ) {
			return $this->write_refused( $session->id, true );
		}
		$this->discard_draft_order( $session );

		return new WP_REST_Response( Acp_Serializer::session( $session ), 200 );
	}

	/**
	 * POST /checkout_sessions/{id}/complete.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 */
	public function complete_checkout( WP_REST_Request $request ): WP_REST_Response {
		$missing = $this->require_idempotency_key( $request );
		if ( $missing instanceof WP_REST_Response ) {
			return $missing;
		}

		return $this->with_idempotency(
			$request,
			function () use ( $request ) {
				return $this->run_complete_checkout( $request );
			}
		);
	}

	/**
	 * Complete against the stored session using payment_data (schema) or payment.instruments.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 */
	private function run_complete_checkout( WP_REST_Request $request ): WP_REST_Response {
		$session = $this->sessions->find_for_protocol( (string) $request->get_param( 'id' ), 'acp' );
		if ( null === $session ) {
			return $this->not_found();
		}

		$session = $this->resolve_in_progress( $this->expire_if_needed( $session ) );
		$frozen  = $this->refuse_if_frozen( $session, false );
		if ( $frozen instanceof WP_REST_Response ) {
			return $frozen;
		}
		if ( Status_Lifecycle::CANCELED === $session->status ) {
			return new WP_REST_Response(
				Acp_Serializer::session( $session, $this->lifecycle->canceled_messages() ),
				200
			);
		}
		if ( $this->is_held( $session ) ) {
			return new WP_REST_Response( Acp_Serializer::session( $session ), 200 );
		}
		if ( $this->lifecycle->is_sticky_escalation( $session->status, $session->messages ) ) {
			return new WP_REST_Response( Acp_Serializer::session( $session ), 200 );
		}

		$parsed = $this->parse_body( $request, true );
		if ( isset( $parsed['error'] ) ) {
			return new WP_REST_Response( Acp_Serializer::session( $session, array( $parsed['error'] ) ), 200 );
		}
		$body = $parsed['body'];

		$scan = $body;
		unset( $scan['payment'], $scan['payment_data'], $scan['affiliate_attribution'], $scan['risk_signals'] );
		if ( $this->checkout->card_like( $scan ) ) {
			return new WP_REST_Response( Acp_Serializer::session( $session, array( $this->checkout->raw_card_message( null ) ) ), 200 );
		}

		$supplied = $this->payment_from_body( $body );
		if ( isset( $supplied['error'] ) ) {
			return new WP_REST_Response( Acp_Serializer::session( $session, array( $supplied['error'] ) ), 200 );
		}
		$payment_override = $supplied['payment'];
		$payment_unusable = $supplied['present'] && null === $payment_override;
		$dropped          = (int) ( $supplied['dropped'] ?? 0 );

		$stored_status = $session->status;
		$policy        = $this->request_policy( $session );
		$built         = $this->checkout->build(
			array(
				'line_items'  => $session->line_items,
				'buyer'       => $session->buyer,
				'fulfillment' => $session->fulfillment,
			),
			false,
			$policy
		);
		if ( isset( $built['error'] ) ) {
			$session->status   = Status_Lifecycle::INCOMPLETE;
			$session->messages = $this->recoverable_out_of_stock( $built['error'] );
			$session->order_id = null;
			return $this->save_and_respond( $session );
		}

		$next             = $built['session'];
		$next->id         = $session->id;
		$next->agent      = $session->agent;
		$next->expires_at = $session->expires_at;
		$next->payment    = $payment_override ?? $session->payment;
		$next->order_id   = null;
		$next->version    = $session->version;
		$next->currency   = '' !== $session->currency ? $session->currency : get_woocommerce_currency();
		$next->signature  = $session->signature;
		$next->signer     = $session->signer;
		if ( Status_Lifecycle::REQUIRES_ESCALATION === $next->status && $policy['force_handoff'] && ! Agent_Policy::for_session( $session )['force_handoff'] ) {
			$next->messages = $this->lifecycle->with_sticky_handoff( $next->messages );
		}
		if ( $dropped > 0 ) {
			$next->messages[] = $this->checkout->instrument_invalid_message( $dropped );
		}

		if ( Status_Lifecycle::READY_FOR_COMPLETE !== $next->status ) {
			return $this->save_and_respond( $next );
		}

		if ( $payment_unusable ) {
			$next->payment    = $session->payment;
			$next->status     = Status_Lifecycle::INCOMPLETE;
			$next->messages[] = Status_Lifecycle::payment_required_message();
			return $this->save_and_respond( $next );
		}

		if ( $this->totals_signature( $session->totals ) !== $this->totals_signature( $next->totals ) ) {
			$next->status     = Status_Lifecycle::INCOMPLETE;
			$next->messages[] = Status_Lifecycle::totals_changed_message();
			return $this->save_and_respond( $next );
		}

		if ( 0 === $this->checkout->total_amount( $next->totals ) ) {
			return $this->respond_charge( $this->charges->finish_zero_total( $next, $stored_status ) );
		}

		return $this->respond_charge( $this->charges->finish_with_charge( $next, $stored_status ) );
	}

	/**
	 * Map Charge_Orchestrator outcome to an ACP REST response.
	 *
	 * @param array{session?: Checkout_Session, claim_refused?: string, save_refused?: string} $result Orchestrator result.
	 */
	private function respond_charge( array $result ): WP_REST_Response {
		if ( isset( $result['claim_refused'] ) ) {
			return $this->refuse_current( $result['claim_refused'], false );
		}
		if ( isset( $result['save_refused'] ) ) {
			return $this->write_refused( $result['save_refused'], false );
		}
		return new WP_REST_Response( Acp_Serializer::session( $result['session'] ), 200 );
	}

	/**
	 * Normalize the payment_data schema or payment.instruments input into a sanitized UCP payment.
	 *
	 * @param array<string, mixed> $body Decoded body.
	 * @return array{present: bool, payment: array<string, mixed>|null, dropped?: int}|array{error: array<string, mixed>}
	 */
	private function payment_from_body( array $body ): array {
		$ucp_payment = null;

		if ( array_key_exists( 'payment', $body ) ) {
			$object = $this->checkout->object_or_null( $body['payment'] );
			if ( null !== $object ) {
				$ucp_payment = $object;
			} elseif ( array_key_exists( 'payment', $body ) ) {
				return array(
					'present' => true,
					'payment' => null,
				);
			}
		}

		if ( null === $ucp_payment && array_key_exists( 'payment_data', $body ) ) {
			$pd = $this->checkout->object_or_null( $body['payment_data'] );
			if ( null === $pd ) {
				return array(
					'present' => true,
					'payment' => null,
				);
			}
			if ( Instrument_Sanitizer::looks_like_card( $pd ) || Instrument_Sanitizer::payment_looks_like_card( $pd ) ) {
				return array( 'error' => $this->checkout->raw_card_message( '$.payment_data' ) );
			}
			$ucp_payment = $this->payment_data_to_ucp( $pd );
			if ( null === $ucp_payment ) {
				return array(
					'present' => true,
					'payment' => null,
				);
			}
		}

		if ( null === $ucp_payment ) {
			return array(
				'present' => false,
				'payment' => null,
			);
		}

		if ( Instrument_Sanitizer::payment_looks_like_card( $ucp_payment ) ) {
			return array( 'error' => $this->checkout->raw_card_message( '$.payment_data' ) );
		}

		$clean = Instrument_Sanitizer::sanitize( $ucp_payment );
		if ( ! $clean['valid'] ) {
			if ( 'card' === ( $clean['reason'] ?? '' ) ) {
				return array( 'error' => $this->checkout->raw_card_message( '$.payment_data' ) );
			}
			return array(
				'present' => true,
				'payment' => null,
			);
		}
		return array(
			'present' => true,
			'payment' => $clean['payment'] ? $clean['payment'] : null,
			'dropped' => (int) ( $clean['dropped'] ?? 0 ),
		);
	}

	/**
	 * Adapt ACP PaymentData to the UCP payment.instruments shape.
	 *
	 * @param array<string, mixed> $payment_data ACP payment_data.
	 * @return array<string, mixed>|null
	 */
	private function payment_data_to_ucp( array $payment_data ): ?array {
		$handler_id = isset( $payment_data['handler_id'] ) && is_string( $payment_data['handler_id'] )
			? $payment_data['handler_id']
			: '';
		$instrument = is_array( $payment_data['instrument'] ?? null ) ? $payment_data['instrument'] : null;
		if ( null === $instrument ) {
			return null;
		}
		$type       = isset( $instrument['type'] ) && is_string( $instrument['type'] ) ? $instrument['type'] : '';
		$credential = is_array( $instrument['credential'] ?? null ) ? $instrument['credential'] : null;
		if ( '' === $handler_id || '' === $type || null === $credential ) {
			return null;
		}
		$token = isset( $credential['token'] ) && is_string( $credential['token'] ) ? $credential['token'] : '';
		$ctype = isset( $credential['type'] ) && is_string( $credential['type'] ) ? $credential['type'] : '';
		if ( '' === $token || '' === $ctype ) {
			return null;
		}
		if ( Instrument_Sanitizer::looks_like_card( $token ) ) {
			return null;
		}

		return array(
			'instruments' => array(
				array(
					'id'         => 'acp_1',
					'handler_id' => $handler_id,
					'type'       => $type,
					'credential' => array(
						'type'  => $ctype,
						'token' => $token,
					),
				),
			),
		);
	}

	/**
	 * Adapt ACP create/update body fields onto the UCP shape Checkout_Service expects.
	 *
	 * @param array<string, mixed>  $body    Decoded ACP body.
	 * @param Checkout_Session|null $session Existing session for partial updates.
	 * @return array<string, mixed>
	 */
	private function adapt_body( array $body, ?Checkout_Session $session = null ): array {
		$out = array();

		if ( isset( $body['buyer'] ) && is_array( $body['buyer'] ) ) {
			$out['buyer'] = $this->adapt_buyer( $body['buyer'] );
		} elseif ( null !== $session && is_array( $session->buyer ) ) {
			$out['buyer'] = $session->buyer;
		}

		$lines = $this->adapt_line_items( $body );
		if ( null !== $lines ) {
			$out['line_items'] = $lines;
		} elseif ( null !== $session ) {
			$out['line_items'] = $session->line_items;
		}

		$fulfillment = $this->adapt_fulfillment( $body );
		if ( null !== $fulfillment ) {
			$out['fulfillment'] = $fulfillment;
		} elseif ( null !== $session && is_array( $session->fulfillment ) ) {
			$out['fulfillment'] = $session->fulfillment;
		}

		if ( isset( $body['payment'] ) && is_array( $body['payment'] ) ) {
			$out['payment'] = $body['payment'];
		} elseif ( isset( $body['payment_data'] ) && is_array( $body['payment_data'] ) ) {
			$mapped = $this->payment_data_to_ucp( $body['payment_data'] );
			if ( null !== $mapped ) {
				$out['payment'] = $mapped;
			}
		} elseif ( null !== $session && is_array( $session->payment ) ) {
			$out['payment'] = $session->payment;
		}

		return $out;
	}

	/**
	 * ACP buyer → UCP buyer (pass-through with address aliasing).
	 *
	 * @param array<string, mixed> $buyer ACP buyer.
	 * @return array<string, mixed>
	 */
	private function adapt_buyer( array $buyer ): array {
		if ( isset( $buyer['address'] ) && is_array( $buyer['address'] ) ) {
			$buyer['address'] = $this->adapt_address( $buyer['address'] );
		}
		return $buyer;
	}

	/**
	 * ACP line_items / items → UCP line_items[{item:{id}, quantity}].
	 *
	 * @param array<string, mixed> $body ACP body.
	 * @return array<int, array<string, mixed>>|null
	 */
	private function adapt_line_items( array $body ): ?array {
		$raw = null;
		if ( isset( $body['line_items'] ) && is_array( $body['line_items'] ) ) {
			$raw = $body['line_items'];
		} elseif ( isset( $body['items'] ) && is_array( $body['items'] ) ) {
			$raw = $body['items'];
		}
		if ( null === $raw ) {
			return null;
		}

		$out = array();
		foreach ( array_values( $raw ) as $index => $entry ) {
			if ( ! is_array( $entry ) ) {
				continue;
			}
			// Already UCP-shaped.
			if ( isset( $entry['item'] ) && is_array( $entry['item'] ) ) {
				$out[] = array(
					'id'       => isset( $entry['id'] ) && is_scalar( $entry['id'] ) ? (string) $entry['id'] : 'li_' . $index,
					'item'     => array( 'id' => (string) ( $entry['item']['id'] ?? '' ) ),
					'quantity' => isset( $entry['quantity'] ) ? $entry['quantity'] : 1,
				);
				continue;
			}
			$id    = (string) ( $entry['id'] ?? $entry['product_id'] ?? '' );
			$qty   = $entry['quantity'] ?? 1;
			$out[] = array(
				'id'       => 'li_' . $index,
				'item'     => array( 'id' => $id ),
				'quantity' => $qty,
			);
		}//end foreach
		return $out;
	}

	/**
	 * ACP fulfillment_details → UCP fulfillment.address / methods shape.
	 *
	 * @param array<string, mixed> $body ACP body.
	 * @return array<string, mixed>|null
	 */
	private function adapt_fulfillment( array $body ): ?array {
		$details = null;
		if ( isset( $body['fulfillment_details'] ) && is_array( $body['fulfillment_details'] ) ) {
			$details = $body['fulfillment_details'];
		} elseif ( isset( $body['fulfillment_address'] ) && is_array( $body['fulfillment_address'] ) ) {
			$details = array( 'address' => $body['fulfillment_address'] );
		} elseif ( isset( $body['fulfillment'] ) && is_array( $body['fulfillment'] ) ) {
			return $body['fulfillment'];
		}
		if ( null === $details ) {
			return null;
		}

		$address = is_array( $details['address'] ?? null ) ? $this->adapt_address( $details['address'] ) : null;
		if ( null === $address && isset( $details['line_one'] ) ) {
			$address = $this->adapt_address( $details );
		}
		if ( null === $address ) {
			return array();
		}

		return array(
			'methods' => array(
				array(
					'type'                    => 'shipping',
					'selected_destination_id' => 'dest_1',
					'destinations'            => array(
						array_merge(
							array(
								'id'   => 'dest_1',
								'type' => 'shipping_address',
							),
							$address
						),
					),
				),
			),
		);
	}

	/**
	 * Map ACP Address field names onto aliases Address_Normalizer understands.
	 *
	 * @param array<string, mixed> $address ACP address.
	 * @return array<string, mixed>
	 */
	private function adapt_address( array $address ): array {
		if ( isset( $address['line_one'] ) && ! isset( $address['street_address'] ) && ! isset( $address['address_line_1'] ) ) {
			$address['address_line_1'] = $address['line_one'];
		}
		if ( isset( $address['line_two'] ) && ! isset( $address['extended_address'] ) && ! isset( $address['address_line_2'] ) ) {
			$address['address_line_2'] = $address['line_two'];
		}
		return $address;
	}

	/**
	 * Persist then respond with ACP session JSON.
	 *
	 * @param Checkout_Session $session Session to store.
	 */
	private function save_and_respond( Checkout_Session $session ): WP_REST_Response {
		if ( ! $this->sessions->save_unless_locked( $session ) ) {
			return $this->write_refused( $session->id, false );
		}
		return new WP_REST_Response( Acp_Serializer::session( $session ), 200 );
	}

	/**
	 * Return the response for a write that the session store refused.
	 *
	 * @param string $id      Session id.
	 * @param bool   $explain Whether to add the Update/Cancel explanation.
	 */
	private function write_refused( string $id, bool $explain ): WP_REST_Response {
		if ( $this->sessions->had_error() ) {
			return $this->server_error();
		}
		return $this->refuse_current( $id, $explain );
	}

	/**
	 * Build the refusal response for the currently stored state of a session.
	 *
	 * @param string $id      Session id.
	 * @param bool   $explain Whether to add the Update/Cancel explanation.
	 */
	private function refuse_current( string $id, bool $explain ): WP_REST_Response {
		$current = $this->sessions->find( $id );
		if ( null === $current ) {
			return $this->not_found();
		}
		$frozen = $this->refuse_if_frozen( $current, $explain );
		if ( $frozen instanceof WP_REST_Response ) {
			return $frozen;
		}
		return new WP_REST_Response(
			Acp_Serializer::session( $current, array_merge( array( Status_Lifecycle::checkout_changed_message() ), $current->messages ) ),
			200
		);
	}

	/**
	 * Sorted (type, amount) pairs so WooCommerce reordering alone is not a drift.
	 *
	 * @param array<int, array<string, mixed>> $totals UCP totals.
	 * @return array<int, string>
	 */
	private function totals_signature( array $totals ): array {
		$by_type = array();
		foreach ( $totals as $entry ) {
			if ( ! is_array( $entry ) ) {
				continue;
			}
			$type             = (string) ( $entry['type'] ?? '' );
			$by_type[ $type ] = $type . ':' . (int) ( $entry['amount'] ?? 0 );
		}
		ksort( $by_type, SORT_STRING );
		return array_values( $by_type );
	}

	/**
	 * Settle a complete_in_progress session from its linked order.
	 *
	 * @param Checkout_Session $session Loaded session.
	 */
	private function resolve_in_progress( Checkout_Session $session ): Checkout_Session {
		if ( $this->is_held( $session ) ) {
			return $this->resolve_held( $session );
		}
		if ( Status_Lifecycle::COMPLETE_IN_PROGRESS !== $session->status ) {
			return $session;
		}
		if ( ! $session->order_id ) {
			return $this->unlock_if_abandoned( $session );
		}
		$order = wc_get_order( $session->order_id );
		if ( ! $order instanceof WC_Order ) {
			return $session;
		}

		if ( $order->is_paid() || $order->has_status( array( 'processing', 'completed' ) ) ) {
			$session->status   = Status_Lifecycle::COMPLETED;
			$session->order_id = $order->get_id();
			$session->messages = array();
		} elseif ( ! $this->charge_attempted( $order ) && $order->has_status( array( 'failed', 'cancelled', 'refunded' ) ) ) {
			$session->status   = Status_Lifecycle::INCOMPLETE;
			$session->order_id = null;
			$session->messages = array( Status_Lifecycle::payment_failed_message() );
		} else {
			return $session;
		}

		if ( ! $this->sessions->save_if_version( $session ) ) {
			return $this->sessions->find( $session->id ) ?? $session;
		}
		return $session;
	}

	/**
	 * Whether a session is held for human review with a linked order.
	 *
	 * @param Checkout_Session $session Loaded session.
	 */
	private function is_held( Checkout_Session $session ): bool {
		return Status_Lifecycle::REQUIRES_ESCALATION === $session->status && (bool) $session->order_id;
	}

	/**
	 * Settle a requires_escalation session from its linked order. A failed order keeps the hold,
	 * because the buyer can still pay it.
	 *
	 * @param Checkout_Session $session Held session.
	 */
	private function resolve_held( Checkout_Session $session ): Checkout_Session {
		$order = wc_get_order( $session->order_id );
		if ( ! $order instanceof WC_Order ) {
			return $session;
		}

		if ( $order->is_paid() || $order->has_status( array( 'processing', 'completed' ) ) ) {
			$session->status   = Status_Lifecycle::COMPLETED;
			$session->order_id = $order->get_id();
			$session->messages = array();
		} elseif ( $order->has_status( array( 'cancelled', 'refunded', 'trash' ) ) ) {
			$released = Handoff_Controller::release_agent_checkout_hold( $session, $order, false );
			if ( null !== $released ) {
				return $released;
			}
		} else {
			return $session;
		}

		if ( ! $this->sessions->save_if_version( $session ) ) {
			return $this->sessions->find( $session->id ) ?? $session;
		}
		return $session;
	}

	/**
	 * Release a complete_in_progress lock on a session abandoned before any order was linked.
	 *
	 * @param Checkout_Session $session Locked session without a linked order.
	 */
	private function unlock_if_abandoned( Checkout_Session $session ): Checkout_Session {
		/** This filter is documented in includes/checkout/class-checkout-controller.php */
		$threshold = max( 0, (int) apply_filters( 'museconnect_complete_unlock_seconds', 5 * MINUTE_IN_SECONDS, $session->id ) );
		$updated   = '' !== $session->updated_at ? strtotime( $session->updated_at . ' UTC' ) : false;
		if ( false === $updated || ( time() - $updated ) < $threshold ) {
			return $session;
		}
		if ( $this->order_for_session( $session->id ) instanceof WC_Order ) {
			return $session;
		}

		$session->status   = Status_Lifecycle::INCOMPLETE;
		$session->messages = array( Status_Lifecycle::order_failed_message() );
		if ( ! $this->sessions->save_if_version( $session ) ) {
			return $this->sessions->find( $session->id ) ?? $session;
		}
		return $session;
	}

	/**
	 * Whether a payment charge has already been attempted for an order.
	 *
	 * @param WC_Order $order Order.
	 */
	private function charge_attempted( WC_Order $order ): bool {
		return '' !== (string) $order->get_meta( Order_Meta::PAYMENT_BRIDGE ) || '' !== (string) $order->get_meta( Order_Meta::CHARGE_OUTCOME );
	}

	/**
	 * Find the plugin-created order linked to a checkout session, if any.
	 *
	 * @param string $session_id Session id.
	 */
	private function order_for_session( string $session_id ): ?WC_Order {
		$ids   = wc_get_orders(
			array(
				'limit'      => 1,
				'return'     => 'ids',
				'status'     => 'any',
				'orderby'    => 'ID',
				'order'      => 'DESC',
				'meta_key'   => Order_Meta::SESSION_ID, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value' => $session_id, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			)
		);
		$order = $ids ? wc_get_order( $ids[0] ) : null;
		return $order instanceof WC_Order ? $order : null;
	}

	/**
	 * Discard the draft order linked to a canceled checkout session.
	 *
	 * @param Checkout_Session $session Canceled session.
	 */
	private function discard_draft_order( Checkout_Session $session ): void {
		$stored = $this->sessions->find( $session->id );
		if ( null === $stored || Status_Lifecycle::CANCELED !== $stored->status ) {
			return;
		}
		$order = $session->order_id ? wc_get_order( $session->order_id ) : null;
		if ( ! $order instanceof WC_Order ) {
			$ids   = wc_get_orders(
				array(
					'limit'      => 1,
					'return'     => 'ids',
					'status'     => array( 'pending', 'checkout-draft' ),
					'meta_key'   => Order_Meta::SESSION_ID, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
					'meta_value' => $session->id, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
				)
			);
			$order = $ids ? wc_get_order( $ids[0] ) : null;
		}
		if ( ! $order instanceof WC_Order ) {
			return;
		}
		if ( '1' !== (string) $order->get_meta( Order_Meta::PLUGIN_ORDER ) ) {
			return;
		}
		if ( $order->is_paid() || '' !== (string) $order->get_meta( Order_Meta::CHARGE_OUTCOME ) || ! $order->has_status( array( 'pending', 'checkout-draft', 'auto-draft' ) ) ) {
			return;
		}
		$this->charges->discard_order( $order );
		$session->order_id = null;
		$this->sessions->save_unless_locked( $session );
	}

	/**
	 * Cancel a session whose validity window has passed, unless it is locked or held.
	 *
	 * @param Checkout_Session $session Loaded session.
	 */
	private function expire_if_needed( Checkout_Session $session ): Checkout_Session {
		if ( ! $session->is_expired() || Status_Lifecycle::CANCELED === $session->status || $this->is_locked( $session->status ) || $this->is_held( $session ) ) {
			return $session;
		}
		$session->status   = Status_Lifecycle::CANCELED;
		$session->messages = array(
			Status_Lifecycle::message(
				'canceled',
				'unrecoverable',
				__( 'This checkout session has expired.', 'museconnect' )
			),
		);
		return $this->persist( $session );
	}

	/**
	 * Save a changed session unless it is locked, returning the stored copy when the save is refused.
	 *
	 * @param Checkout_Session $session Changed session.
	 */
	private function persist( Checkout_Session $session ): Checkout_Session {
		if ( $this->sessions->save_unless_locked( $session ) ) {
			return $session;
		}
		return $this->sessions->find( $session->id ) ?? $session;
	}

	/**
	 * Build a refusal response when a session is locked against changes.
	 *
	 * @param Checkout_Session $session Loaded session.
	 * @param bool             $explain True for Update and Cancel.
	 */
	private function refuse_if_frozen( Checkout_Session $session, bool $explain ): ?WP_REST_Response {
		if ( ! $this->is_locked( $session->status ) ) {
			return null;
		}

		$messages = null;
		if ( Status_Lifecycle::COMPLETE_IN_PROGRESS === $session->status ) {
			$messages = array_merge( array( Status_Lifecycle::complete_in_progress_message() ), $session->messages );
		} elseif ( $explain ) {
			$messages = array( Status_Lifecycle::checkout_immutable_message() );
		}

		return new WP_REST_Response( Acp_Serializer::session( $session, $messages ), 200 );
	}

	/**
	 * Mark out_of_stock line errors as recoverable so the agent can retry.
	 *
	 * @param array<int, array<string, mixed>> $messages Line errors from build().
	 * @return array<int, array<string, mixed>>
	 */
	private function recoverable_out_of_stock( array $messages ): array {
		foreach ( $messages as &$message ) {
			if ( 'out_of_stock' === ( $message['code'] ?? '' ) ) {
				$message['severity'] = 'recoverable';
			}
		}
		unset( $message );
		return $messages;
	}

	/**
	 * Whether a session status is one that forbids further changes.
	 *
	 * @param string $status Session status.
	 */
	private function is_locked( string $status ): bool {
		return Status_Lifecycle::COMPLETED === $status || Status_Lifecycle::COMPLETE_IN_PROGRESS === $status;
	}

	/**
	 * Settled Complete replay when a claim has no stored response.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 */
	private function settled_replay( WP_REST_Request $request ): ?WP_REST_Response {
		if ( ! str_ends_with( $request->get_route(), '/complete' ) ) {
			return null;
		}
		$session = $this->sessions->find_for_protocol( (string) $request->get_param( 'id' ), 'acp' );
		if ( null === $session ) {
			return null;
		}
		$session = $this->resolve_in_progress( $session );
		$frozen  = $this->refuse_if_frozen( $session, false );
		if ( $frozen instanceof WP_REST_Response ) {
			return $frozen;
		}
		return $session->order_id ? new WP_REST_Response( Acp_Serializer::session( $session ), 200 ) : null;
	}

	/**
	 * Agent_Policy for the configured ACP identity (bearer-verified → pass).
	 *
	 * @return array{blocked:bool,force_handoff:bool,max_total:int|null}
	 */
	private function caller_policy(): array {
		return Agent_Policy::for_session( $this->agent_identity(), 'pass' );
	}

	/**
	 * Strictest of caller policy and the stored session's policy.
	 *
	 * @param Checkout_Session $session Stored session.
	 * @return array{blocked:bool,force_handoff:bool,max_total:int|null}
	 */
	private function request_policy( Checkout_Session $session ): array {
		return Agent_Policy::strictest(
			$this->caller_policy(),
			Agent_Policy::for_session( $session, 'pass' )
		);
	}

	/**
	 * Configured ACP agent profile URL for Agent_Policy matching.
	 */
	private function agent_identity(): string {
		$value  = sanitize_text_field( (string) Settings::get( 'acp_agent_identity' ) );
		$length = strlen( $value );
		while ( $length > 255 ) {
			$value  = function_exists( 'mb_substr' )
				? mb_substr( $value, 0, -1, 'UTF-8' )
				: substr( $value, 0, -1 );
			$length = strlen( $value );
		}
		return $value;
	}

	/**
	 * Authorization: Bearer <token>.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 */
	private function bearer_token( WP_REST_Request $request ): string {
		$header = (string) $request->get_header( 'authorization' );
		if ( 1 === preg_match( '/^\s*Bearer\s+(\S+)\s*$/i', $header, $matches ) ) {
			return $matches[1];
		}
		return '';
	}

	/**
	 * ACP requires Idempotency-Key on every POST.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 */
	private function require_idempotency_key( WP_REST_Request $request ): ?WP_REST_Response {
		if ( '' !== $this->idempotency_guard->idempotency_key( $request ) ) {
			return null;
		}
		return Acp_Serializer::error(
			400,
			'invalid_request',
			'idempotency_key_required',
			__( 'Idempotency-Key header is required.', 'museconnect' )
		);
	}

	/**
	 * Run under Idempotency_Guard and reshape guard-native error bodies to ACP Error.
	 *
	 * @param WP_REST_Request              $request Incoming request.
	 * @param callable(): WP_REST_Response $handler Route handler.
	 */
	private function with_idempotency( WP_REST_Request $request, callable $handler ): WP_REST_Response {
		// Scope idempotency rows to the configured ACP identity (guard keys off UCP-Agent).
		$request->set_header( 'UCP-Agent', $this->agent_identity() );
		$response = $this->idempotency_guard->idempotent( $request, $handler );
		return $this->reshape_idempotency_error( $response );
	}

	/**
	 * Convert Idempotency_Guard's {code,content} errors into ACP Error envelopes.
	 *
	 * @param WP_REST_Response $response Guard or handler response.
	 */
	private function reshape_idempotency_error( WP_REST_Response $response ): WP_REST_Response {
		$status = $response->get_status();
		$data   = $response->get_data();
		if ( ! is_array( $data ) || ! isset( $data['code'], $data['content'] ) || isset( $data['id'] ) ) {
			return $response;
		}
		$code = (string) $data['code'];
		$map  = array(
			'invalid_idempotency_key'  => array( 400, 'invalid_request', 'invalid_idempotency_key' ),
			'idempotency_key_reused'   => array( 409, 'invalid_request', 'idempotency_conflict' ),
			'idempotency_unavailable'  => array( 503, 'service_unavailable', 'service_unavailable' ),
			'idempotency_key_required' => array( 400, 'invalid_request', 'idempotency_key_required' ),
		);
		if ( ! isset( $map[ $code ] ) ) {
			return $response;
		}
		list( $http, $type, $acp_code ) = $map[ $code ];
		unset( $status );
		$out = Acp_Serializer::error( $http, $type, $acp_code, (string) $data['content'] );
		foreach ( $response->get_headers() as $name => $value ) {
			$out->header( $name, $value );
		}
		return $out;
	}

	/**
	 * Reshape Session_Limiter's UCP 429 into an ACP Error.
	 *
	 * @param WP_REST_Response $limited Limiter response.
	 */
	private function reshape_limiter( WP_REST_Response $limited ): WP_REST_Response {
		$out = Acp_Serializer::error(
			429,
			'service_unavailable',
			'rate_limited',
			__( 'Too many open checkouts. Try again later.', 'museconnect' )
		);
		foreach ( $limited->get_headers() as $name => $value ) {
			$out->header( $name, $value );
		}
		return $out;
	}

	/**
	 * Decode the request body as a JSON object, returning an error when it is not one.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @param bool            $strict  Refuse a form-encoded body that has no JSON payload.
	 * @return array{body: array<string, mixed>}|array{error: array<string, mixed>}
	 */
	private function parse_body( WP_REST_Request $request, bool $strict = false ): array {
		$raw = (string) $request->get_body();
		if ( '' === $raw ) {
			if ( $strict && $request->get_body_params() ) {
				return array(
					'error' => Status_Lifecycle::message(
						'invalid_request',
						'unrecoverable',
						__( 'Request body must be application/json.', 'museconnect' )
					),
				);
			}
			return array( 'body' => array() );
		}
		$data = json_decode( $raw, true );
		if ( ! is_array( $data ) || $this->checkout->is_list( $data ) ) {
			return array(
				'error' => Status_Lifecycle::message(
					'invalid_request',
					'unrecoverable',
					__( 'Request body must be a JSON object.', 'museconnect' )
				),
			);
		}
		return array( 'body' => $data );
	}

	/**
	 * Return the decoded request body, or an application error response when it cannot be parsed.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return array<string, mixed>|WP_REST_Response
	 */
	private function json_body( WP_REST_Request $request ) {
		$parsed = $this->parse_body( $request );
		if ( isset( $parsed['error'] ) ) {
			return $this->application_error( array( $parsed['error'] ) );
		}
		return $parsed['body'];
	}

	/**
	 * HTTP 404 ACP Error when the session id is unknown.
	 */
	private function not_found(): WP_REST_Response {
		return Acp_Serializer::error(
			404,
			'invalid_request',
			'not_found',
			__( 'Checkout session not found.', 'museconnect' )
		);
	}

	/**
	 * Create/update refusal with no session resource (ACP Error).
	 *
	 * @param array<int, array<string, mixed>> $messages UCP messages.
	 */
	private function application_error( array $messages ): WP_REST_Response {
		$first   = is_array( $messages[0] ?? null ) ? $messages[0] : array();
		$code    = (string) ( $first['code'] ?? 'invalid_request' );
		$content = (string) ( $first['content'] ?? __( 'The request could not be processed.', 'museconnect' ) );
		$param   = isset( $first['path'] ) ? (string) $first['path'] : null;
		$acp     = 'out_of_stock' === $code ? 'out_of_stock' : ( 'item_unavailable' === $code ? 'not_found' : 'invalid' );
		return Acp_Serializer::error( 400, 'invalid_request', $acp, $content, $param );
	}

	/**
	 * HTTP 500 ACP Error for a failed database write.
	 */
	private function server_error(): WP_REST_Response {
		return Acp_Serializer::error(
			500,
			'processing_error',
			'session_write_failed',
			__( 'The checkout could not be saved. Try again.', 'museconnect' )
		);
	}
}
