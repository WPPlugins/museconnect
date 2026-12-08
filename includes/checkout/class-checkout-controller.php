<?php
/**
 * REST routes for UCP checkout sessions.
 *
 * Complete Checkout creates a WooCommerce order only for an autonomous session:
 * zero-total carts complete directly, priced carts are charged through the
 * active payment bridge or escalate to a human.
 *
 * @package MuseConnect
 */

namespace MuseConnect\Checkout;

use MuseConnect\Catalog\Catalog_Query;
use MuseConnect\Discovery\Manifest_Builder;
use MuseConnect\Order_Meta;
use MuseConnect\Payments\Instrument_Sanitizer;
use MuseConnect\Plugin;
use MuseConnect\Security\Agent_Policy;
use MuseConnect\Security\Ap2_Signer;
use MuseConnect\Security\Ap2_Verifier;
use MuseConnect\Security\Idempotency_Store;
use MuseConnect\Security\Signature_Verifier;
use MuseConnect\Settings;
use WC_Order;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * POST/GET/PUT /checkout-sessions, plus complete and cancel.
 *
 * Thin UCP REST adapter over Checkout_Service, Charge_Orchestrator, and Idempotency_Guard.
 */
final class Checkout_Controller {

	public const CAPABILITY = 'dev.ucp.shopping.checkout';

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
	 * Completed-order shape.
	 *
	 * @var Order_Mapper
	 */
	private Order_Mapper $orders_view;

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
	 * @param Order_Mapper|null       $orders_view Completed order payload.
	 */
	public function __construct(
		?Session_Repository $sessions = null,
		?Status_Lifecycle $lifecycle = null,
		?Cart_Calculator $cart = null,
		?Catalog_Query $catalog = null,
		?Checkout_To_Order $orders = null,
		?Idempotency_Store $idempotency = null,
		?Order_Mapper $orders_view = null
	) {
		$this->sessions    = $sessions ?? new Session_Repository();
		$this->lifecycle   = $lifecycle ?? new Status_Lifecycle();
		$this->cart        = $cart ?? new Cart_Calculator();
		$this->catalog     = $catalog ?? new Catalog_Query();
		$this->orders      = $orders ?? new Checkout_To_Order();
		$this->idempotency = $idempotency ?? new Idempotency_Store();
		$this->orders_view = $orders_view ?? new Order_Mapper();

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
	 * Register checkout routes. Public.
	 */
	public function register_routes(): void {
		add_filter( 'rest_request_after_callbacks', array( $this, 'blocked_envelope' ), 10, 3 );
		register_rest_route(
			Plugin::REST_NAMESPACE,
			'/checkout-sessions',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'create_checkout' ),
				'permission_callback' => array( $this, 'permission_mutation' ),
			)
		);

		register_rest_route(
			Plugin::REST_NAMESPACE,
			'/checkout-sessions/(?P<id>' . Session_Repository::ID_PATTERN . ')',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_checkout' ),
					// Public read: the opaque session id is the capability; agents poll this body.
					'permission_callback' => '__return_true',
				),
				array(
					'methods'             => 'PUT',
					'callback'            => array( $this, 'update_checkout' ),
					'permission_callback' => array( $this, 'permission_mutation' ),
				),
			)
		);

		register_rest_route(
			Plugin::REST_NAMESPACE,
			'/checkout-sessions/(?P<id>' . Session_Repository::ID_PATTERN . ')/cancel',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'cancel_checkout' ),
				'permission_callback' => array( $this, 'permission_mutation' ),
			)
		);

		register_rest_route(
			Plugin::REST_NAMESPACE,
			'/checkout-sessions/(?P<id>' . Session_Repository::ID_PATTERN . ')/complete',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'complete_checkout' ),
				'permission_callback' => array( $this, 'permission_mutation' ),
			)
		);
	}

	/**
	 * Mutating checkout routes. Log-only records the verdict and allows the request.
	 * Strict answers 401 and does not run the handler.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return true|WP_Error
	 */
	public function permission_mutation( WP_REST_Request $request ) {
		$result = Signature_Verifier::check( $request );
		if ( Settings::SIGNATURES_STRICT === Settings::get( 'signature_mode' ) && empty( $result['ok'] ) ) {
			$code = 'signature_missing' === ( $result['code'] ?? '' ) ? 'signature_missing' : 'signature_invalid';
			return new WP_Error(
				$code,
				'signature_missing' === $code
					? __( 'The request signature is missing.', 'museconnect' )
					: __( 'The request signature is invalid.', 'museconnect' ),
				array( 'status' => 401 )
			);
		}

		$policy = Agent_Policy::for_session( $this->agent_header( $request ), Signature_Verifier::verdict() );
		$id     = (string) $request->get_param( 'id' );
		if ( '' !== $id ) {
			$stored = $this->sessions->find_for_protocol( $id, 'ucp' );
			if ( null !== $stored ) {
				$policy = Agent_Policy::strictest( $policy, Agent_Policy::for_session( $stored, $this->verified_override() ) );
			}
		}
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
	 * Turn the agent_blocked WP_Error into a UCP error envelope. Status stays 403.
	 *
	 * @param WP_REST_Response|WP_Error|mixed $response Dispatch result so far.
	 * @param array<string, mixed>            $handler  Matched route handler.
	 * @param WP_REST_Request                 $request  Request.
	 * @return mixed
	 */
	public function blocked_envelope( $response, $handler, $request ) {
		unset( $handler );
		if ( ! $response instanceof WP_Error || 'agent_blocked' !== $response->get_error_code() ) {
			return $response;
		}
		if ( ! $request instanceof WP_REST_Request || ! str_starts_with( $request->get_route(), '/' . Plugin::REST_NAMESPACE . '/' ) ) {
			return $response;
		}
		return new WP_REST_Response(
			array(
				'ucp'      => array(
					'version' => Manifest_Builder::UCP_VERSION,
					'status'  => 'error',
				),
				'messages' => array( Status_Lifecycle::agent_blocked_message() ),
			),
			403
		);
	}

	/**
	 * POST /checkout-sessions.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 */
	public function create_checkout( WP_REST_Request $request ): WP_REST_Response {
		return $this->idempotency_guard->idempotent(
			$request,
			function () use ( $request ) {
				return $this->run_create_checkout( $request );
			}
		);
	}

	/**
	 * POST /checkout-sessions, after the idempotency wrapper.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 */
	private function run_create_checkout( WP_REST_Request $request ): WP_REST_Response {
		$limited = Session_Limiter::blocked( $request );
		if ( $limited instanceof WP_REST_Response ) {
			return $limited;
		}

		$body = $this->json_body( $request );
		if ( $body instanceof WP_REST_Response ) {
			return $body;
		}

		$built = $this->checkout->build( $body, true, Agent_Policy::for_session( $this->agent_header( $request ), Signature_Verifier::verdict() ) );
		if ( isset( $built['error'] ) ) {
			return $this->application_error( $built['error'] );
		}

		$session             = $built['session'];
		$session->agent      = $this->agent_header( $request );
		$session->currency   = get_woocommerce_currency();
		$session->ap2_locked = (bool) Settings::get( 'ap2_enabled' );
		if ( ! $this->sessions->insert( $session ) ) {
			return $this->server_error( 'session_write_failed' );
		}
		Session_Limiter::record_accepted();

		return new WP_REST_Response( $this->resource( $session ), 201 );
	}

	/**
	 * GET /checkout-sessions/{id}.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 */
	public function get_checkout( WP_REST_Request $request ): WP_REST_Response {
		$session = $this->sessions->find_for_protocol( (string) $request->get_param( 'id' ), 'ucp' );
		if ( null === $session ) {
			return $this->not_found();
		}
		$session = $this->expire_if_needed( $session );
		$session = $this->resolve_in_progress( $session );
		$session = $this->checkout->apply_mode( $session );
		return new WP_REST_Response( $this->resource( $session ), 200 );
	}

	/**
	 * Settle a complete_in_progress session from its linked order.
	 *
	 * Only the order linked through order_id is consulted. A paid order completes the session. A
	 * failed, cancelled, or refunded order returns it to incomplete only when the order provably
	 * never reached a charge (no bridge or outcome meta); otherwise the outcome is unknown and the
	 * session stays locked for the merchant to reconcile. Every write is a version-checked swap.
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
	 * Whether the session is a requires_escalation hold on a live order (a payment awaiting buyer action).
	 *
	 * @param Checkout_Session $session Loaded session.
	 */
	private function is_held( Checkout_Session $session ): bool {
		return Status_Lifecycle::REQUIRES_ESCALATION === $session->status && (bool) $session->order_id;
	}

	/**
	 * Settle a held session from its order. Never charges anything.
	 *
	 * A paid order completes the session. A cancelled, refunded or trashed order releases it to incomplete
	 * with a recoverable payment_failed message. Any other order state (on-hold, pending, failed)
	 * keeps the hold, because the buyer may still finish or retry payment on the store.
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
	 * Release a complete_in_progress session that never got as far as an order or a charge.
	 *
	 * Needs no order_id, no order carrying the session id, and an updated_at older than the
	 * threshold. A charge needs an order and the order id is stored before any charge, so a locked
	 * session with neither cannot have been charged. Anything else stays locked.
	 *
	 * @param Checkout_Session $session Locked session without a linked order.
	 */
	private function unlock_if_abandoned( Checkout_Session $session ): Checkout_Session {
		/**
		 * Filters how many seconds a complete_in_progress session with no order must sit
		 * untouched before it returns to incomplete.
		 *
		 * @since 0.1.0
		 * @param int    $seconds    Age threshold, default 300.
		 * @param string $session_id Session id.
		 */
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
	 * Whether an order carries any sign that a charge was attempted or an outcome recorded.
	 *
	 * @param WC_Order $order Order.
	 */
	private function charge_attempted( WC_Order $order ): bool {
		return '' !== (string) $order->get_meta( Order_Meta::PAYMENT_BRIDGE ) || '' !== (string) $order->get_meta( Order_Meta::CHARGE_OUTCOME );
	}

	/**
	 * The newest order created for a session, found by its `_museconnect_session_id` meta.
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
	 * PUT /checkout-sessions/{id}. Full replacement of buyer, lines, fulfillment, and payment.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 */
	public function update_checkout( WP_REST_Request $request ): WP_REST_Response {
		return $this->idempotency_guard->idempotent(
			$request,
			function () use ( $request ) {
				return $this->run_update_checkout( $request );
			}
		);
	}

	/**
	 * PUT /checkout-sessions/{id}, after the idempotency wrapper.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 */
	private function run_update_checkout( WP_REST_Request $request ): WP_REST_Response {
		$body = $this->json_body( $request );
		if ( $body instanceof WP_REST_Response ) {
			return $body;
		}

		$session = $this->sessions->find_for_protocol( (string) $request->get_param( 'id' ), 'ucp' );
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
				$this->resource( $session, $this->lifecycle->canceled_messages() ),
				200
			);
		}

		if ( Status_Lifecycle::REQUIRES_ESCALATION === $session->status && $session->order_id ) {
			return new WP_REST_Response( $this->resource( $session ), 200 );
		}

		$built = $this->checkout->build( $body, true, $this->request_policy( $request, $session ) );
		if ( isset( $built['error'] ) ) {
			return $this->application_error( $built['error'] );
		}

		$policy           = $this->request_policy( $request, $session );
		$next             = $built['session'];
		$next->id         = $session->id;
		$next->agent      = $session->agent;
		$next->currency   = get_woocommerce_currency();
		$next->expires_at = $session->expires_at;
		$next->order_id   = $session->order_id;
		$next->version    = $session->version;
		$next->signature  = $session->signature;
		$next->signer     = $session->signer;
		$next->ap2_locked = $session->ap2_locked;
		if ( Status_Lifecycle::REQUIRES_ESCALATION === $next->status && $policy['force_handoff'] && ! Agent_Policy::for_session( $session )['force_handoff'] ) {
			$next->messages = $this->lifecycle->with_sticky_handoff( $next->messages );
		}
		if ( ! $this->sessions->save_unless_locked( $next ) ) {
			return $this->write_refused( $session->id, true );
		}

		return new WP_REST_Response( $this->resource( $next ), 200 );
	}

	/**
	 * POST /checkout-sessions/{id}/cancel.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 */
	public function cancel_checkout( WP_REST_Request $request ): WP_REST_Response {
		return $this->idempotency_guard->idempotent(
			$request,
			function () use ( $request ) {
				return $this->run_cancel_checkout( $request );
			}
		);
	}

	/**
	 * POST /checkout-sessions/{id}/cancel, after the idempotency wrapper.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 */
	private function run_cancel_checkout( WP_REST_Request $request ): WP_REST_Response {
		$session = $this->sessions->find_for_protocol( (string) $request->get_param( 'id' ), 'ucp' );
		if ( null === $session ) {
			return $this->not_found();
		}

		$session = $this->resolve_in_progress( $this->expire_if_needed( $session ) );
		$frozen  = $this->refuse_if_frozen( $session, true );
		if ( $frozen instanceof WP_REST_Response ) {
			return $frozen;
		}

		if ( Status_Lifecycle::CANCELED === $session->status ) {
			return new WP_REST_Response( $this->resource( $session, $this->lifecycle->canceled_messages() ), 200 );
		}
		if ( $this->is_held( $session ) ) {
			return new WP_REST_Response(
				$this->resource( $session, array_merge( array( Status_Lifecycle::cancel_not_allowed_message() ), $session->messages ) ),
				200
			);
		}

		$session->status   = Status_Lifecycle::CANCELED;
		$session->messages = $this->lifecycle->canceled_messages();
		if ( ! $this->sessions->save_unless_locked( $session ) ) {
			return $this->write_refused( $session->id, true );
		}
		$this->discard_draft_order( $session );

		return new WP_REST_Response( $this->resource( $session ), 200 );
	}

	/**
	 * Delete an unpaid pending order left by a session that is being canceled.
	 *
	 * Only runs after the conditional cancel write won, so the row is canceled and can no
	 * longer be claimed. Only an order this plugin created (`_museconnect_plugin_order`) is
	 * deleted. A storefront order, a locked row, a paid or progressed order, or an
	 * order whose charge outcome was recorded is never deleted.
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
	 * POST /checkout-sessions/{id}/complete. The Idempotency-Key header is required.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 */
	public function complete_checkout( WP_REST_Request $request ): WP_REST_Response {
		if ( '' === $this->idempotency_guard->idempotency_key( $request ) ) {
			return new WP_REST_Response(
				array(
					'code'    => 'idempotency_key_required',
					'content' => __( 'Complete Checkout requires an Idempotency-Key header.', 'museconnect' ),
				),
				400
			);
		}

		return $this->idempotency_guard->idempotent(
			$request,
			function () use ( $request ) {
				return $this->run_complete_checkout( $request );
			}
		);
	}

	/**
	 * Complete Checkout against the stored session.
	 *
	 * Lines, buyer, and fulfillment come from the stored session. Only `payment` is read from
	 * the request body: it is sanitized, wins over the stored payment for this charge, and is
	 * persisted in its server-side form. A body that carries a `payment` key never falls back to
	 * the stored payment: an unusable one answers payment_required. Errors in the body are
	 * answered with the checkout resource. A stored escalation that is not purely about the
	 * confirmation mode is never re-driven here.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 */
	private function run_complete_checkout( WP_REST_Request $request ): WP_REST_Response {
		$session = $this->sessions->find_for_protocol( (string) $request->get_param( 'id' ), 'ucp' );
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
				$this->resource( $session, $this->lifecycle->canceled_messages() ),
				200
			);
		}
		// A storefront order already holds this checkout. Rebuilding here would drop order_id,
		// and a later Cancel could delete that order while the buyer is still paying.
		if ( $this->is_held( $session ) ) {
			return new WP_REST_Response( $this->resource( $session ), 200 );
		}
		if ( $this->lifecycle->is_sticky_escalation( $session->status, $session->messages ) ) {
			return new WP_REST_Response( $this->resource( $session ), 200 );
		}

		$parsed = $this->parse_body( $request, true );
		if ( isset( $parsed['error'] ) ) {
			return new WP_REST_Response( $this->resource( $session, array( $parsed['error'] ) ), 200 );
		}
		$body = $parsed['body'];

		$scan = $body;
		unset( $scan['payment'], $scan['attribution'], $scan['signals'] );
		if ( $this->checkout->card_like( $scan ) ) {
			return new WP_REST_Response( $this->resource( $session, array( $this->checkout->raw_card_message( null ) ) ), 200 );
		}

		$supplied = $this->payment_from_body( $body );
		if ( isset( $supplied['error'] ) ) {
			return new WP_REST_Response( $this->resource( $session, array( $supplied['error'] ) ), 200 );
		}
		$payment_override = $supplied['payment'];
		$payment_unusable = $supplied['present'] && null === $payment_override;
		$dropped          = (int) ( $supplied['dropped'] ?? 0 );

		$stored_status = $session->status;

		$policy = $this->request_policy( $request, $session );
		$built  = $this->checkout->build(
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
		$next->ap2_locked = $session->ap2_locked;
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

		$ap2_block = $this->enforce_ap2_on_complete( $next, $body );
		if ( null !== $ap2_block ) {
			return $ap2_block;
		}

		if ( 0 === $this->checkout->total_amount( $next->totals ) ) {
			return $this->respond_charge( $this->charges->finish_zero_total( $next, $stored_status ) );
		}

		return $this->respond_charge( $this->charges->finish_with_charge( $next, $stored_status ) );
	}

	/**
	 * Map a charge orchestrator outcome to a REST response.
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
		return new WP_REST_Response( $this->resource( $result['session'] ), 200 );
	}

	/**
	 * Sanitized `payment` from a Complete body.
	 *
	 * `present` is true whenever the body has a `payment` key. A present key whose value is empty,
	 * not an object, or not usable yields a null payment, never the stored one. Raw card data is
	 * an error.
	 *
	 * @param array<string, mixed> $body Decoded body.
	 * @return array{present: bool, payment: array<string, mixed>|null}|array{error: array<string, mixed>}
	 */
	private function payment_from_body( array $body ): array {
		if ( ! array_key_exists( 'payment', $body ) ) {
			return array(
				'present' => false,
				'payment' => null,
			);
		}
		$object = $this->checkout->object_or_null( $body['payment'] );
		if ( null === $object ) {
			return array(
				'present' => true,
				'payment' => null,
			);
		}
		$clean = Instrument_Sanitizer::sanitize( $object );
		if ( ! $clean['valid'] ) {
			if ( 'card' === ( $clean['reason'] ?? '' ) ) {
				return array( 'error' => $this->checkout->raw_card_message( '$.payment' ) );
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
	 * Persist a pre-claim state unless a concurrent write changed the row, then respond.
	 *
	 * @param Checkout_Session $session Session to store.
	 */
	private function save_and_respond( Checkout_Session $session ): WP_REST_Response {
		if ( ! $this->sessions->save_unless_locked( $session ) ) {
			return $this->write_refused( $session->id, false );
		}
		return new WP_REST_Response( $this->resource( $session ), 200 );
	}

	/**
	 * Respond to a refused conditional write.
	 *
	 * A database error is a server error. A locked row is explained as frozen. A row that changed
	 * since this request read it is returned as it is now, with a recoverable message, and nothing
	 * from this request was applied.
	 *
	 * @param string $id      Session id.
	 * @param bool   $explain Whether to add the Update/Cancel explanation.
	 */
	private function write_refused( string $id, bool $explain ): WP_REST_Response {
		if ( $this->sessions->had_error() ) {
			return $this->server_error( 'session_write_failed' );
		}
		return $this->refuse_current( $id, $explain );
	}

	/**
	 * Respond with the row as it is now, after a conditional write was refused.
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
			$this->resource( $current, array_merge( array( Status_Lifecycle::checkout_changed_message() ), $current->messages ) ),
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
	 * Privacy, terms, refund, and shipping links for this response.
	 *
	 * @return array<int, array{type: string, url: string}>
	 */
	private function links(): array {
		return Settings::response_links();
	}

	/**
	 * Mark an expired session canceled and persist that.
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
	 * Store a status change unless the row got locked meanwhile; then return the row as it is.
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
	 * Success envelope plus the session resource.
	 *
	 * @param Checkout_Session                      $session  Session.
	 * @param array<int, array<string, mixed>>|null $messages Override messages for this response only.
	 * @return array<string, mixed>
	 */
	private function resource( Checkout_Session $session, ?array $messages = null ): array {
		$payload = array(
			'id'         => $session->id,
			'status'     => $session->status,
			'currency'   => $session->currency,
			'line_items' => $session->line_items,
			'totals'     => $session->totals,
			'links'      => $this->links(),
		);

		$expires = '' !== $session->expires_at ? strtotime( $session->expires_at . ' UTC' ) : false;
		if ( false !== $expires ) {
			$payload['expires_at'] = gmdate( 'Y-m-d\\TH:i:s\\Z', $expires );
		}
		if ( is_array( $session->buyer ) ) {
			$payload['buyer'] = $session->buyer;
		}
		if ( is_array( $session->fulfillment ) ) {
			$payload['fulfillment'] = $session->fulfillment;
		}
		$payment = Instrument_Sanitizer::public_view( $session->payment );
		if ( is_array( $payment ) && $payment ) {
			$payload['payment'] = $payment;
		}

		$shown = $messages ?? $session->messages;
		if ( $shown ) {
			foreach ( $shown as &$entry ) {
				if ( is_array( $entry ) && ! isset( $payload['payment'] ) && str_starts_with( (string) ( $entry['path'] ?? '' ), '$.payment' ) ) {
					unset( $entry['path'] );
				}
			}
			unset( $entry );
			$payload['messages'] = $shown;
		}

		$url = $this->continue_url( $session->id, $session->status );
		if ( null !== $url ) {
			$payload['continue_url'] = $url;
		}

		if ( Status_Lifecycle::COMPLETED === $session->status && $session->order_id ) {
			$order = wc_get_order( $session->order_id );
			if ( $order instanceof WC_Order ) {
				$payload['order'] = $this->orders_view->to_confirmation( $order );
			}
		}

		$envelope = $this->success( $payload );
		return $this->attach_ap2( $envelope, $session );
	}

	/**
	 * When the session is AP2-locked, sign the response and attach ap2.merchant_authorization.
	 *
	 * @param array<string, mixed> $envelope Checkout success envelope.
	 * @param Checkout_Session     $session  Session.
	 * @return array<string, mixed>
	 */
	private function attach_ap2( array $envelope, Checkout_Session $session ): array {
		if ( ! $session->ap2_locked ) {
			unset( $envelope['ap2'] );
			return $envelope;
		}

		unset( $envelope['ap2'] );
		$kid  = (string) Settings::get( 'ap2_key_id' );
		$auth = Ap2_Signer::sign_checkout( $envelope, $kid );
		if ( null === $auth ) {
			$missing  = Status_Lifecycle::message(
				'merchant_authorization_missing',
				'recoverable',
				__( 'Merchant authorization could not be produced for this AP2 checkout. Complete payment in the browser.', 'museconnect' ),
				'$.ap2.merchant_authorization'
			);
			$terminal = in_array(
				$session->status,
				array( Status_Lifecycle::COMPLETED, Status_Lifecycle::CANCELED ),
				true
			);
			if ( $terminal ) {
				// Display-only: keep the persisted terminal status (and order/continue_url rules).
				$messages             = is_array( $envelope['messages'] ?? null ) ? $envelope['messages'] : array();
				$messages[]           = $missing;
				$envelope['messages'] = $messages;
				return $envelope;
			}

			$envelope['status']   = Status_Lifecycle::REQUIRES_ESCALATION;
			$existing             = is_array( $envelope['messages'] ?? null ) ? $envelope['messages'] : array();
			$existing[]           = $missing;
			$envelope['messages'] = $existing;
			$url                  = $this->continue_url( $session->id, Status_Lifecycle::REQUIRES_ESCALATION );
			if ( null !== $url ) {
				$envelope['continue_url'] = $url;
			}
			return $envelope;
		}//end if

		$envelope['ap2'] = array(
			'merchant_authorization' => $auth,
		);
		return $envelope;
	}

	/**
	 * Refuse Complete when AP2 is required or locked and the mandate is missing or invalid.
	 *
	 * Agent_Policy already ran in build(); this never charges on failure.
	 *
	 * @param Checkout_Session     $session Built session ready for complete.
	 * @param array<string, mixed> $body    Complete request body.
	 */
	private function enforce_ap2_on_complete( Checkout_Session $session, array $body ): ?WP_REST_Response {
		$required = (bool) Settings::get( 'ap2_required' );
		if ( ! $session->ap2_locked && ! $required ) {
			return null;
		}

		if ( ! $session->ap2_locked && $required ) {
			$session->status     = Status_Lifecycle::INCOMPLETE;
			$session->messages[] = Status_Lifecycle::message(
				'mandate_required',
				'recoverable',
				__( 'AP2 mandates are required by this store, but this checkout session is not AP2-locked.', 'museconnect' ),
				'$.ap2.checkout_mandate'
			);
			return $this->save_and_respond( $session );
		}

		$ap2     = is_array( $body['ap2'] ?? null ) ? $body['ap2'] : array();
		$mandate = isset( $ap2['checkout_mandate'] ) && is_string( $ap2['checkout_mandate'] ) ? $ap2['checkout_mandate'] : '';
		if ( '' === trim( $mandate ) ) {
			$session->status     = Status_Lifecycle::INCOMPLETE;
			$session->messages[] = Status_Lifecycle::message(
				'mandate_required',
				'recoverable',
				__( 'AP2 was negotiated for this checkout; ap2.checkout_mandate is required to complete.', 'museconnect' ),
				'$.ap2.checkout_mandate'
			);
			return $this->save_and_respond( $session );
		}

		$signed = $this->resource( $session );
		if ( empty( $signed['ap2']['merchant_authorization'] ) ) {
			$session->status   = Status_Lifecycle::REQUIRES_ESCALATION;
			$session->messages = array(
				Status_Lifecycle::message(
					'merchant_authorization_missing',
					'recoverable',
					__( 'Merchant authorization could not be produced for this AP2 checkout. Complete payment in the browser.', 'museconnect' ),
					'$.ap2.merchant_authorization'
				),
			);
			return $this->save_and_respond( $session );
		}

		$skew    = (int) Settings::get( 'ap2_clock_skew_seconds' );
		$profile = $this->platform_profile_url( $session );
		$result  = Ap2_Verifier::verify_checkout_mandate( $mandate, $signed, $profile, $skew );
		if ( ! empty( $result['ok'] ) ) {
			return null;
		}

		$code = is_string( $result['code'] ?? null ) && '' !== $result['code'] ? $result['code'] : 'mandate_invalid_signature';
		$text = is_string( $result['message'] ?? null ) && '' !== $result['message']
			? $result['message']
			: __( 'The checkout mandate could not be verified.', 'museconnect' );

		$session->status     = Status_Lifecycle::INCOMPLETE;
		$session->messages[] = Status_Lifecycle::message( $code, 'recoverable', $text, '$.ap2.checkout_mandate' );
		return $this->save_and_respond( $session );
	}

	/**
	 * Platform profile URL from the stored UCP-Agent header.
	 *
	 * @param Checkout_Session $session Session.
	 */
	private function platform_profile_url( Checkout_Session $session ): string {
		$agent = trim( $session->agent );
		if ( 1 === preg_match( '/(?:^|[;,\s])profile\s*=\s*"([^"]*)"/i', $agent, $m ) ) {
			return Agent_Policy::normalize_url( $m[1] );
		}
		if ( 1 === preg_match( '#^https?://[^\s"]+$#i', $agent ) ) {
			return Agent_Policy::normalize_url( $agent );
		}
		return '';
	}

	/**
	 * Handoff URL served by Handoff_Controller. Omitted for terminal statuses.
	 *
	 * @param string $id     Session id.
	 * @param string $status Current status.
	 */
	private function continue_url( string $id, string $status ): ?string {
		if ( Status_Lifecycle::CANCELED === $status || Status_Lifecycle::COMPLETED === $status ) {
			return null;
		}
		return home_url( '/ucp-checkout/' . $id );
	}

	/**
	 * 'pass' when this request verified a signature, else null so the stored verdict and signer apply.
	 * A failed or missing signature never downgrades a stored pass.
	 */
	private function verified_override(): ?string {
		return 'pass' === Signature_Verifier::verdict() ? 'pass' : null;
	}

	/**
	 * Strictest agent decision from this request's claimed identity and the stored session's.
	 *
	 * @param WP_REST_Request  $request Incoming request.
	 * @param Checkout_Session $session Stored session.
	 * @return array{blocked:bool,force_handoff:bool,max_total:int|null}
	 */
	private function request_policy( WP_REST_Request $request, Checkout_Session $session ): array {
		return Agent_Policy::strictest(
			Agent_Policy::for_session( $this->agent_header( $request ), Signature_Verifier::verdict() ),
			Agent_Policy::for_session( $session, $this->verified_override() )
		);
	}

	/**
	 * UCP-Agent header, truncated to the agent column.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 */
	private function agent_header( WP_REST_Request $request ): string {
		$value  = sanitize_text_field( (string) $request->get_header( 'ucp_agent' ) );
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
	 * Decode a JSON object body.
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
		if ( ! is_array( $data ) ) {
			return array(
				'error' => Status_Lifecycle::message(
					'invalid_request',
					'unrecoverable',
					__( 'Request body must be a JSON object.', 'museconnect' )
				),
			);
		}
		// PHP maps both `{}` and `[]` to array(). Accept only the empty object form.
		if ( $this->checkout->is_list( $data ) ) {
			if ( array() === $data && 1 === preg_match( '/^\s*\{\s*\}\s*$/', $raw ) ) {
				return array( 'body' => array() );
			}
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
	 * Decode a JSON object body for a route that has no resource to return on failure.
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
	 * Success envelope advertising the checkout capability.
	 *
	 * @param array<string, mixed> $payload Response fields besides ucp.
	 * @return array<string, mixed>
	 */
	private function success( array $payload ): array {
		/** This filter is documented in includes/discovery/class-manifest-builder.php */
		$handlers = apply_filters( 'museconnect_payment_handlers', array() );

		return array_merge(
			array(
				'ucp' => array(
					'version'          => Manifest_Builder::UCP_VERSION,
					'status'           => 'success',
					'capabilities'     => array(
						self::CAPABILITY => array(
							array( 'version' => Manifest_Builder::UCP_VERSION ),
						),
					),
					'payment_handlers' => Manifest_Builder::normalize_handler_map( $handlers ),
				),
			),
			$payload
		);
	}

	/**
	 * Unknown session. HTTP 200, no resource.
	 */
	private function not_found(): WP_REST_Response {
		return $this->application_error(
			array(
				Status_Lifecycle::message(
					'not_found',
					'unrecoverable',
					__( 'Checkout session not found.', 'museconnect' )
				),
			)
		);
	}

	/**
	 * HTTP 200 application error with no checkout resource.
	 *
	 * @param array<int, array<string, mixed>> $messages messages[].
	 */
	private function application_error( array $messages ): WP_REST_Response {
		return new WP_REST_Response(
			array(
				'ucp'      => array(
					'version' => Manifest_Builder::UCP_VERSION,
					'status'  => 'error',
				),
				'messages' => $this->without_paths( $messages ),
			),
			200
		);
	}

	/**
	 * A resource-less response has no node for a path to point at.
	 *
	 * @param array<int, array<string, mixed>> $messages messages[].
	 * @return array<int, array<string, mixed>>
	 */
	private function without_paths( array $messages ): array {
		foreach ( $messages as &$message ) {
			if ( is_array( $message ) ) {
				unset( $message['path'] );
			}
		}
		unset( $message );
		return array_values( $messages );
	}

	/**
	 * HTTP 500 for a failed database write. Not replayed by Idempotency-Key.
	 *
	 * @param string $code Machine code.
	 */
	private function server_error( string $code ): WP_REST_Response {
		return new WP_REST_Response(
			array(
				'code'    => $code,
				'content' => __( 'The checkout could not be saved. Try again.', 'museconnect' ),
			),
			500
		);
	}

	/**
	 * Completed and in-progress sessions reject Update, Cancel, and a second convert.
	 *
	 * A locked in-progress row always carries the recoverable complete_in_progress message ahead
	 * of its stored ones. A completed row is explained only for Update and Cancel.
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

		return new WP_REST_Response( $this->resource( $session, $messages ), 200 );
	}

	/**
	 * Complete-time stock shortages stay recoverable so the buyer can change quantity.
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
	 * True for statuses that must not be expired, re-gated, or mutated.
	 *
	 * @param string $status Session status.
	 */
	private function is_locked( string $status ): bool {
		return Status_Lifecycle::COMPLETED === $status || Status_Lifecycle::COMPLETE_IN_PROGRESS === $status;
	}

	/**
	 * The checkout as it stands, for a Complete whose response was never recorded.
	 *
	 * Only a locked session or one that holds an order has settled; null otherwise.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 */
	private function settled_replay( WP_REST_Request $request ): ?WP_REST_Response {
		if ( ! str_ends_with( $request->get_route(), '/complete' ) ) {
			return null;
		}
		$session = $this->sessions->find_for_protocol( (string) $request->get_param( 'id' ), 'ucp' );
		if ( null === $session ) {
			return null;
		}
		$session = $this->resolve_in_progress( $session );
		$frozen  = $this->refuse_if_frozen( $session, false );
		if ( $frozen instanceof WP_REST_Response ) {
			return $frozen;
		}
		return $session->order_id ? new WP_REST_Response( $this->resource( $session ), 200 ) : null;
	}
}
