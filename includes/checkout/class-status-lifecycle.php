<?php
/**
 * Checkout status transitions and messages[].
 *
 * The only place confirmation-mode and status rules live.
 *
 * @package MuseConnect
 */

namespace MuseConnect\Checkout;

use MuseConnect\Order_Meta;
use MuseConnect\Settings;
use WC_Order;

defined( 'ABSPATH' ) || exit;

/**
 * Decides incomplete, ready_for_complete, or requires_escalation.
 */
final class Status_Lifecycle {

	public const INCOMPLETE           = 'incomplete';
	public const READY_FOR_COMPLETE   = 'ready_for_complete';
	public const REQUIRES_ESCALATION  = 'requires_escalation';
	public const CANCELED             = 'canceled';
	public const COMPLETE_IN_PROGRESS = 'complete_in_progress';
	public const COMPLETED            = 'completed';

	/**
	 * Status plus the messages that explain it.
	 *
	 * Recoverable line problems and missing buyer/fulfillment stay incomplete.
	 * Once the data is complete, human_confirms forces requires_escalation and
	 * autonomous yields ready_for_complete. completed is set by Complete Checkout, by Get Checkout
	 * settling a paid order, and by the merchant reconcile action (apply_reconciled_completed()).
	 *
	 * @param array<string, mixed> $input line_messages, has_buyer, needs_fulfillment, has_fulfillment, optional agent_policy and order_total.
	 * @return array{status: string, messages: array<int, array<string, mixed>>}
	 */
	public function evaluate( array $input ): array {
		$messages = is_array( $input['line_messages'] ?? null ) ? $input['line_messages'] : array();

		if ( empty( $input['has_buyer'] ) ) {
			$messages[] = self::message(
				'buyer_incomplete',
				'recoverable',
				__( 'Buyer email is required.', 'museconnect' ),
				'$.buyer.email'
			);
		}

		$unmatched = $input['unmatched_destination_path'] ?? null;
		if ( is_string( $unmatched ) && '' !== $unmatched ) {
			$messages[] = self::message(
				'destination_not_found',
				'recoverable',
				__( 'selected_destination_id does not match any shipping destination of this method.', 'museconnect' ),
				$unmatched
			);
		} elseif ( ! empty( $input['needs_fulfillment'] ) && empty( $input['has_fulfillment'] ) ) {
			$messages[] = self::message(
				'fulfillment_incomplete',
				'recoverable',
				__( 'A fulfillment address is required for physical items.', 'museconnect' ),
				'$.fulfillment.methods[0].selected_destination_id'
			);
		} elseif ( ! empty( $input['shipping_unavailable'] ) ) {
			$messages[] = self::message(
				'fulfillment_incomplete',
				'recoverable',
				__( 'No shipping methods are available for this destination.', 'museconnect' ),
				'$.fulfillment'
			);
		}//end if

		if ( ! $this->data_complete( $input, $messages ) ) {
			return array(
				'status'   => self::INCOMPLETE,
				'messages' => $messages,
			);
		}

		if ( ! empty( $input['quote_total_missing'] ) ) {
			$messages[] = self::quote_total_unavailable_message();
			return array(
				'status'   => self::REQUIRES_ESCALATION,
				'messages' => $messages,
			);
		}

		$policy = is_array( $input['agent_policy'] ?? null ) ? $input['agent_policy'] : array();
		$cap    = $policy['max_total'] ?? null;
		if ( is_int( $cap ) && (int) ( $input['order_total'] ?? 0 ) > $cap ) {
			$messages[] = self::order_limit_message();
			return array(
				'status'   => self::REQUIRES_ESCALATION,
				'messages' => $messages,
			);
		}

		if ( ! Settings::is_autonomous() || ! empty( $policy['force_handoff'] ) ) {
			return array(
				'status'   => self::REQUIRES_ESCALATION,
				'messages' => $this->with_review( $messages ),
			);
		}

		return array(
			'status'   => self::READY_FOR_COMPLETE,
			'messages' => $messages,
		);
	}

	/**
	 * Re-apply the current confirmation mode to a stored status.
	 *
	 * Get Checkout must not keep serving ready_for_complete after the merchant
	 * switches to human_confirms, and the reverse switch should not leave a
	 * mode-only handoff stuck.
	 *
	 * @param string                           $status   Stored status.
	 * @param array<int, array<string, mixed>> $messages Stored messages.
	 * @param array<string, mixed>|null        $agent_policy Agent_Policy decision for the caller, or null.
	 * @return array{status: string, messages: array<int, array<string, mixed>>}
	 */
	public function gate( string $status, array $messages, ?array $agent_policy = null ): array {
		$forced = ! empty( $agent_policy['force_handoff'] );

		if ( self::COMPLETED === $status || self::COMPLETE_IN_PROGRESS === $status || self::CANCELED === $status ) {
			return array(
				'status'   => $status,
				'messages' => $messages,
			);
		}

		if ( self::READY_FOR_COMPLETE === $status && ( $forced || ! Settings::is_autonomous() ) ) {
			return array(
				'status'   => self::REQUIRES_ESCALATION,
				'messages' => $this->with_review( $messages ),
			);
		}

		if ( self::REQUIRES_ESCALATION === $status && ! $forced && Settings::is_autonomous() && $this->escalation_is_only_mode( $messages ) ) {
			return array(
				'status'   => self::READY_FOR_COMPLETE,
				'messages' => array_values(
					array_filter(
						$messages,
						static function ( $message ) {
							return 'requires_buyer_review' !== ( $message['code'] ?? '' );
						}
					)
				),
			);
		}

		return array(
			'status'   => $status,
			'messages' => $messages,
		);
	}

	/**
	 * Explanation when a mutation hits a canceled or expired session.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function canceled_messages(): array {
		return array(
			self::message(
				'canceled',
				'unrecoverable',
				__( 'This checkout session is canceled.', 'museconnect' )
			),
		);
	}

	/**
	 * Ensure the human-confirms handoff message is present once.
	 *
	 * @param array<int, array<string, mixed>> $messages Messages so far.
	 * @return array<int, array<string, mixed>>
	 */
	private function with_review( array $messages ): array {
		foreach ( $messages as $message ) {
			if ( 'requires_buyer_review' === ( $message['code'] ?? '' ) ) {
				return $messages;
			}
		}
		$messages[] = self::message(
			'requires_buyer_review',
			'requires_buyer_review',
			__( 'A buyer must review and confirm this checkout on the store before it can be completed.', 'museconnect' )
		);
		return $messages;
	}

	/**
	 * True when escalation exists only because of confirmation mode.
	 *
	 * @param array<int, array<string, mixed>> $messages Stored messages.
	 */
	private function escalation_is_only_mode( array $messages ): bool {
		$saw_review = false;
		foreach ( $messages as $message ) {
			if ( 'error' !== ( $message['type'] ?? '' ) ) {
				continue;
			}
			if ( 'requires_buyer_review' === ( $message['code'] ?? '' ) ) {
				$saw_review = true;
				continue;
			}
			return false;
		}
		return $saw_review;
	}

	/**
	 * Buyer and fulfillment are present and no recoverable line error remains.
	 *
	 * @param array<string, mixed>             $input    Evaluation input.
	 * @param array<int, array<string, mixed>> $messages Messages so far.
	 */
	private function data_complete( array $input, array $messages ): bool {
		if ( empty( $input['has_buyer'] ) ) {
			return false;
		}
		if ( ! empty( $input['needs_fulfillment'] ) && empty( $input['has_fulfillment'] ) ) {
			return false;
		}
		foreach ( $messages as $message ) {
			if ( 'recoverable' === ( $message['severity'] ?? '' ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * No in-band payment path: handoff to the store.
	 *
	 * @return array<string, mixed>
	 */
	public static function payment_not_supported_message(): array {
		return self::message(
			'payment_not_supported',
			'requires_buyer_input',
			__( 'In-band payment is not available for this checkout. Continue on the store to pay.', 'museconnect' )
		);
	}

	/**
	 * The priced quote has no usable total row; fail closed to human review.
	 *
	 * @return array<string, mixed>
	 */
	public static function quote_total_unavailable_message(): array {
		return self::message(
			'quote_total_unavailable',
			'requires_buyer_review',
			__( 'This checkout total could not be confirmed. Review the order on the store before paying.', 'museconnect' ),
			'$.totals'
		);
	}

	/**
	 * Autonomous session without a chargeable instrument: the agent can supply one.
	 *
	 * @return array<string, mixed>
	 */
	public static function payment_required_message(): array {
		return self::message(
			'payment_required',
			'recoverable',
			__( 'A supported payment instrument is required. Provide one in payment.instruments and try again.', 'museconnect' ),
			'$.payment'
		);
	}

	/**
	 * The payment was refused or failed; no order remains and the agent may retry.
	 *
	 * @return array<string, mixed>
	 */
	public static function payment_failed_message(): array {
		return self::message(
			'payment_failed',
			'recoverable',
			__( 'The payment could not be completed. Provide a different payment instrument and try again.', 'museconnect' ),
			'$.payment'
		);
	}

	/**
	 * The payment needs buyer authentication (for example 3DS): handoff to the store.
	 *
	 * @return array<string, mixed>
	 */
	public static function payment_requires_action_message(): array {
		return self::message(
			'payment_requires_action',
			'requires_buyer_input',
			__( 'The payment needs additional buyer authentication. Continue on the store to finish paying.', 'museconnect' )
		);
	}

	/**
	 * The charge outcome is unknown; the checkout stays locked and is never retried automatically.
	 *
	 * A warning, not an error: the agent should keep polling Get Checkout, not abandon the session.
	 *
	 * @return array<string, mixed>
	 */
	public static function payment_unconfirmed_message(): array {
		return array(
			'type'    => 'warning',
			'code'    => 'payment_unconfirmed',
			'content' => __( 'The payment status could not be confirmed. Do not retry; poll Get Checkout or contact the store to confirm this order.', 'museconnect' ),
		);
	}

	/**
	 * The recomputed totals differ from the totals the buyer was last shown; nothing was charged.
	 *
	 * @return array<string, mixed>
	 */
	public static function totals_changed_message(): array {
		return self::message(
			'totals_changed',
			'recoverable',
			__( 'The checkout totals changed since they were last shown. Review the updated totals and complete again.', 'museconnect' ),
			'$.totals'
		);
	}

	/**
	 * The order could not be created; nothing was charged and the agent may retry.
	 *
	 * @return array<string, mixed>
	 */
	public static function order_failed_message(): array {
		return self::message(
			'order_failed',
			'recoverable',
			__( 'The order could not be created. Try again.', 'museconnect' )
		);
	}

	/**
	 * A completion is already running; poll Get Checkout.
	 *
	 * @return array<string, mixed>
	 */
	public static function complete_in_progress_message(): array {
		return self::message(
			'complete_in_progress',
			'recoverable',
			__( 'This checkout is already being completed. Poll Get Checkout for the result.', 'museconnect' )
		);
	}

	/**
	 * Another request changed the checkout first; this request was not applied.
	 *
	 * @return array<string, mixed>
	 */
	public static function checkout_changed_message(): array {
		return self::message(
			'checkout_changed',
			'recoverable',
			__( 'The checkout was changed by another request. Review the current state and try again.', 'museconnect' )
		);
	}

	/**
	 * Cancel is refused while a payment awaits buyer action on a kept order.
	 *
	 * @return array<string, mixed>
	 */
	public static function cancel_not_allowed_message(): array {
		return self::message(
			'cancel_not_allowed',
			'requires_buyer_input',
			__( 'This checkout has a payment awaiting buyer action and cannot be canceled here. Continue on the store.', 'museconnect' )
		);
	}

	/**
	 * The total is above this agent's cap; a buyer must finish on the store.
	 *
	 * @return array<string, mixed>
	 */
	public static function order_limit_message(): array {
		return self::message(
			'order_limit_exceeded',
			'requires_buyer_review',
			__( 'This order is above the limit for automated checkout. A buyer must review and confirm it on the store.', 'museconnect' )
		);
	}

	/**
	 * Another agent's rule forced this handoff; it must not lift when the stored agent's own policy does not force one.
	 *
	 * @return array<string, mixed>
	 */
	public static function agent_handoff_message(): array {
		return self::message(
			'agent_handoff_required',
			'requires_buyer_review',
			__( 'This checkout was handed off to the store by an agent policy. A buyer must review and confirm it on the store.', 'museconnect' )
		);
	}

	/**
	 * The agent was refused by the merchant's rules.
	 *
	 * @return array<string, mixed>
	 */
	public static function agent_blocked_message(): array {
		return self::message(
			'agent_blocked',
			'unrecoverable',
			__( 'This agent is not allowed to use this store.', 'museconnect' )
		);
	}

	/**
	 * Messages with a sticky (non mode-only) handoff marker added once.
	 *
	 * @param array<int, array<string, mixed>> $messages Messages so far.
	 * @return array<int, array<string, mixed>>
	 */
	public function with_sticky_handoff( array $messages ): array {
		foreach ( $messages as $message ) {
			if ( 'agent_handoff_required' === ( $message['code'] ?? '' ) ) {
				return $messages;
			}
		}
		$messages[] = self::agent_handoff_message();
		return $messages;
	}

	/**
	 * A completed checkout cannot change.
	 *
	 * @return array<string, mixed>
	 */
	public static function checkout_immutable_message(): array {
		return self::message(
			'checkout_immutable',
			'unrecoverable',
			__( 'This checkout is completed and cannot be changed.', 'museconnect' )
		);
	}

	/**
	 * True for an escalation that exists for a reason other than confirmation mode.
	 *
	 * Such a session (3DS needed, no in-band payment) is never re-driven by Complete Checkout.
	 *
	 * @param string                           $status   Stored status.
	 * @param array<int, array<string, mixed>> $messages Stored messages.
	 */
	public function is_sticky_escalation( string $status, array $messages ): bool {
		return self::REQUIRES_ESCALATION === $status && ! $this->escalation_is_only_mode( $messages );
	}

	/**
	 * Whether a locked session is old enough for a merchant reconcile (same cutoff as the abandoned-unlock).
	 *
	 * @param string $updated_at Session updated_at, UTC.
	 */
	public static function reconcile_age_ok( string $updated_at ): bool {
		/** This filter is documented in includes/checkout/class-checkout-controller.php */
		$threshold = max( 0, (int) apply_filters( 'museconnect_complete_unlock_seconds', 5 * MINUTE_IN_SECONDS, '' ) );
		$updated   = '' !== $updated_at ? strtotime( $updated_at . ' UTC' ) : false;
		return false !== $updated && ( time() - $updated ) >= $threshold;
	}

	/**
	 * Whether a session is a reconcile candidate: locked, old enough, linked to an order, and not a live 3DS hold.
	 *
	 * @param Checkout_Session $session Freshly loaded session.
	 * @param WC_Order|null    $order   Its linked order, if it loads.
	 */
	public static function is_reconcilable( Checkout_Session $session, ?WC_Order $order ): bool {
		if ( self::COMPLETE_IN_PROGRESS !== $session->status && self::REQUIRES_ESCALATION !== $session->status ) {
			return false;
		}
		if ( ! $session->order_id || ! self::reconcile_age_ok( $session->updated_at ) ) {
			return false;
		}
		if ( self::REQUIRES_ESCALATION === $session->status && $order instanceof WC_Order
			&& '' !== (string) $order->get_meta( Order_Meta::CHARGE_REFERENCE )
			&& 'unknown' !== (string) $order->get_meta( Order_Meta::CHARGE_OUTCOME ) ) {
			return false;
		}
		return true;
	}

	/**
	 * Guard for a merchant reconcile choice. Never touches a gateway.
	 *
	 * @param Checkout_Session $session Freshly loaded session.
	 * @param WC_Order|null    $order   Its linked order, if it loads.
	 * @param string           $choice  complete|release.
	 * @return string Empty when allowed, else not_stuck|no_order|paid|unpaid|order_state.
	 */
	public static function reconcile_refusal( Checkout_Session $session, ?WC_Order $order, string $choice ): string {
		if ( ! self::is_reconcilable( $session, $order ) ) {
			return 'not_stuck';
		}
		if ( ! $order instanceof WC_Order ) {
			return 'no_order';
		}
		$paid = $order->is_paid() || $order->has_status( array( 'processing', 'completed' ) );
		if ( 'release' === $choice ) {
			return ( $paid || 'paid' === (string) $order->get_meta( Order_Meta::CHARGE_OUTCOME ) ) ? 'paid' : '';
		}
		if ( $order->has_status( array( 'cancelled', 'refunded', 'failed' ) ) ) {
			return 'order_state';
		}
		return $paid ? '' : 'unpaid';
	}

	/**
	 * Merchant reconcile: the order is paid in WooCommerce. Never touches a gateway.
	 *
	 * @param Checkout_Session $session Stuck session; mutated in memory only.
	 */
	public static function apply_reconciled_completed( Checkout_Session $session ): void {
		$session->status   = self::COMPLETED;
		$session->messages = array();
	}

	/**
	 * Merchant reconcile: the gateway shows no payment. The agent may retry with a new instrument.
	 *
	 * @param Checkout_Session $session Stuck session; mutated in memory only.
	 */
	public static function apply_reconciled_release( Checkout_Session $session ): void {
		$session->status   = self::INCOMPLETE;
		$session->order_id = null;
		$session->messages = array( self::payment_failed_message() );
	}

	/**
	 * One messages[] entry.
	 *
	 * @param string      $code     Machine code.
	 * @param string      $severity UCP severity.
	 * @param string      $content  Human-readable text.
	 * @param string|null $path     JSONPath into the response.
	 * @return array<string, mixed>
	 */
	public static function message( string $code, string $severity, string $content, ?string $path = null ): array {
		$message = array(
			'type'     => 'error',
			'code'     => $code,
			'severity' => $severity,
			'content'  => $content,
		);
		if ( null !== $path && '' !== $path ) {
			$message['path'] = $path;
		}
		return $message;
	}
}
