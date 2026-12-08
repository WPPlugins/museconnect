<?php
/**
 * Protocol-neutral Complete Checkout charging: claim, convert, settle, roll back.
 *
 * Returns session / outcome arrays — never WP_REST_Response.
 *
 * @package MuseConnect
 */

namespace MuseConnect\Checkout;

use MuseConnect\Money;
use MuseConnect\Order_Meta;
use MuseConnect\Payments\Charge_Result;
use MuseConnect\Payments\Payment_Bridge;
use MuseConnect\Plugin;
use MuseConnect\Security\Agent_Policy;
use MuseConnect\Settings;
use WC_Order;

defined( 'ABSPATH' ) || exit;

/**
 * Autonomous charge path shared by UCP and future ACP adapters.
 */
final class Charge_Orchestrator {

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
	 * Session to WC_Order.
	 *
	 * @var Checkout_To_Order
	 */
	private Checkout_To_Order $orders;

	/**
	 * Quote helpers (total_amount).
	 *
	 * @var Checkout_Service
	 */
	private Checkout_Service $checkout;

	/**
	 * Wire collaborators.
	 *
	 * @param Session_Repository|null $sessions Session store.
	 * @param Status_Lifecycle|null   $lifecycle Status rules.
	 * @param Checkout_To_Order|null  $orders   Order conversion.
	 * @param Checkout_Service|null   $checkout Quote helpers.
	 */
	public function __construct(
		?Session_Repository $sessions = null,
		?Status_Lifecycle $lifecycle = null,
		?Checkout_To_Order $orders = null,
		?Checkout_Service $checkout = null
	) {
		$this->sessions  = $sessions ?? new Session_Repository();
		$this->lifecycle = $lifecycle ?? new Status_Lifecycle();
		$this->orders    = $orders ?? new Checkout_To_Order();
		$this->checkout  = $checkout ?? new Checkout_Service( $this->sessions, $this->lifecycle );
	}

	/**
	 * Create the order for a ready, zero-total session and persist completed.
	 *
	 * On failure the claim is released to incomplete and no order remains.
	 *
	 * @param Checkout_Session $session     Live session.
	 * @param string           $from_status Status the stored row had when Complete started.
	 * @return array{session: Checkout_Session}|array{claim_refused: string}
	 */
	public function finish_zero_total( Checkout_Session $session, string $from_status ): array {
		return $this->complete_with_order(
			$session,
			$from_status,
			function ( WC_Order $order ) use ( $session ): void {
				$currency = '' !== $session->currency ? $session->currency : get_woocommerce_currency();
				if ( 0 !== Money::to_minor( (string) $order->get_total( 'edit' ), $currency ) ) {
					$this->roll_back_payment( $session, $order, Status_Lifecycle::totals_changed_message() );
					return;
				}
				if ( ! $order->payment_complete() ) {
					throw new \RuntimeException( 'Order payment could not be completed.' );
				}
				$this->mark_completed( $session, $order );
			}
		);
	}

	/**
	 * Charge a ready, priced, autonomous session through the active payment bridge.
	 *
	 * No bridge hands off to a human. A bridge without a usable instrument is recoverable:
	 * the agent supplies one. No order is created in either case.
	 *
	 * @param Checkout_Session $session     Live session in ready_for_complete.
	 * @param string           $from_status Status the stored row had when Complete started.
	 * @return array{session: Checkout_Session}|array{claim_refused: string}|array{save_refused: string}
	 */
	public function finish_with_charge( Checkout_Session $session, string $from_status ): array {
		$bridge = Settings::is_autonomous() ? Plugin::instance()->payment_bridges()->active() : null;
		if ( null === $bridge ) {
			$session->status     = Status_Lifecycle::REQUIRES_ESCALATION;
			$session->messages[] = Status_Lifecycle::payment_not_supported_message();
			return $this->save_session( $session );
		}

		$instrument = $this->select_instrument( $session, $bridge );
		if ( null === $instrument ) {
			$session->status     = Status_Lifecycle::INCOMPLETE;
			$session->messages[] = Status_Lifecycle::payment_required_message();
			return $this->save_session( $session );
		}

		$quoted = $this->checkout->total_amount( $session->totals );

		return $this->complete_with_order(
			$session,
			$from_status,
			function ( WC_Order $order ) use ( $session, $bridge, $instrument, $quoted ): void {
				$currency = '' !== $session->currency ? $session->currency : get_woocommerce_currency();
				if ( Money::to_minor( (string) $order->get_total( 'edit' ), $currency ) !== $quoted ) {
					$this->roll_back_payment( $session, $order, Status_Lifecycle::totals_changed_message() );
					return;
				}

				if ( ! $this->still_allowed( $session, $quoted ) || ! $this->bridge_unchanged( $bridge ) ) {
					$this->roll_back_to_escalation( $session, $order );
					return;
				}

				$order->update_meta_data( Order_Meta::PAYMENT_BRIDGE, $bridge->get_id() );
				$order->save();

				if ( ! $this->still_allowed( $session, $quoted ) || ! $this->bridge_unchanged( $bridge ) ) {
					$this->roll_back_to_escalation( $session, $order );
					return;
				}

				try {
					$result = $bridge->charge( $order, $instrument, $this->next_attempt_key( $session->id ) );
				} catch ( \Throwable ) {
					$result = Charge_Result::unknown( 'bridge_exception' );
				}

				$this->settle_charge( $session, $order, $result );
			}
		);
	}

	/**
	 * Remove a draft order that was never paid. Never throws; if deletion fails the order is canceled.
	 *
	 * When neither works, the failure is noted on the order and `museconnect_order_cleanup_failed`
	 * fires so the merchant can clean up.
	 *
	 * @param WC_Order $order Draft order.
	 */
	public function discard_order( WC_Order $order ): void {
		if ( ! $order->get_id() ) {
			return;
		}

		try {
			$deleted = (bool) $order->delete( true );
		} catch ( \Throwable ) {
			$deleted = false;
		}
		if ( $deleted ) {
			return;
		}

		try {
			$order->update_status( 'cancelled', __( 'Draft order could not be deleted after a failed UCP checkout.', 'museconnect' ) );
			$canceled = $order->has_status( 'cancelled' );
		} catch ( \Throwable ) {
			$canceled = false;
		}
		if ( $canceled ) {
			return;
		}

		try {
			$order->add_order_note( __( 'UCP checkout could not delete or cancel this draft order. Review and remove it manually.', 'museconnect' ) );
			$noted = true;
		} catch ( \Throwable ) {
			$noted = false;
		}
		try {
			/**
			 * Fires when a failed UCP draft order could be neither deleted nor canceled.
			 *
			 * @since 0.1.0
			 * @param int  $order_id Order id.
			 * @param bool $noted    Whether an order note was recorded.
			 */
			do_action( 'museconnect_order_cleanup_failed', $order->get_id(), $noted );
		} catch ( \Throwable ) {
			$noted = false;
		}
	}

	/**
	 * Apply a charge outcome. Never throws once a charge may have happened.
	 *
	 * @param Checkout_Session $session Session claimed as complete_in_progress.
	 * @param WC_Order         $order   Pending order that was charged.
	 * @param Charge_Result    $result  Bridge outcome.
	 */
	private function settle_charge( Checkout_Session $session, WC_Order $order, Charge_Result $result ): void {
		$outcome = $result->outcome();

		if ( Charge_Result::PAID === $outcome ) {
			$current = $order;
			try {
				$reloaded = wc_get_order( $order->get_id() );
				$current  = $reloaded instanceof WC_Order ? $reloaded : $order;
				$current->update_meta_data( Order_Meta::CHARGE_OUTCOME, $outcome );
				if ( $current->is_paid() ) {
					$current->save();
				} else {
					$current->add_order_note( __( 'Paid by an AI agent through the payment bridge.', 'museconnect' ) );
					if ( ! $current->payment_complete( $result->transaction_id() ) ) {
						$this->hold_unconfirmed( $session, $current, $result );
						return;
					}
				}
			} catch ( \Throwable ) {
				$this->hold_unconfirmed( $session, $current, $result );
				return;
			}
			$this->mark_completed( $session, $current );
			return;
		}//end if

		if ( Charge_Result::UNKNOWN === $outcome ) {
			$this->hold_unconfirmed( $session, $order, $result );
			return;
		}

		if ( Charge_Result::REQUIRES_ACTION === $outcome ) {
			$this->hold_for_action( $session, $order, $result );
			return;
		}

		$this->roll_back_payment( $session, $order, Status_Lifecycle::payment_failed_message() );
	}

	/**
	 * Write the claimed session; on a lost write adopt the row as it is and report false.
	 *
	 * @param Checkout_Session $session Session held by this request.
	 */
	private function write_claimed( Checkout_Session $session ): bool {
		if ( $this->sessions->save_if_version( $session ) ) {
			return true;
		}
		$this->adopt_current( $session );
		return false;
	}

	/**
	 * Replace the in-memory session with the stored row.
	 *
	 * @param Checkout_Session $session Session to refresh.
	 */
	private function adopt_current( Checkout_Session $session ): void {
		$current = $this->sessions->find( $session->id );
		if ( null !== $current ) {
			$session->copy_from( $current );
		}
	}

	/**
	 * Whether autonomous charging is still permitted for this session and total, read past the object cache.
	 *
	 * @param Checkout_Session $session Session being charged.
	 * @param int              $quoted  Quoted total in minor units.
	 */
	private function still_allowed( Checkout_Session $session, int $quoted ): bool {
		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( Settings::OPTION, 'options' );
		if ( ! Settings::is_autonomous() ) {
			return false;
		}
		$policy = Agent_Policy::for_session( $session );
		return ! $policy['blocked'] && ! $policy['force_handoff'] && ( null === $policy['max_total'] || $quoted <= $policy['max_total'] );
	}

	/**
	 * Whether the configured gateway still resolves to the same bridge, read past the object cache.
	 *
	 * @param Payment_Bridge $bridge Bridge chosen when Complete started.
	 */
	private function bridge_unchanged( Payment_Bridge $bridge ): bool {
		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( Settings::OPTION, 'options' );
		$active = Plugin::instance()->payment_bridges()->active();
		return null !== $active && $active->get_id() === $bridge->get_id() && $active->get_gateway_id() === $bridge->get_gateway_id();
	}

	/**
	 * The merchant left autonomous mode or changed the payment gateway mid-request: nothing was charged, hand off to the store.
	 *
	 * @param Checkout_Session $session Session claimed as complete_in_progress.
	 * @param WC_Order|null    $order   Draft order, when one exists.
	 */
	private function roll_back_to_escalation( Checkout_Session $session, ?WC_Order $order ): void {
		$policy            = Agent_Policy::for_session( $session );
		$gated             = $this->lifecycle->gate( Status_Lifecycle::READY_FOR_COMPLETE, array(), $policy );
		$session->order_id = null;
		if ( Status_Lifecycle::READY_FOR_COMPLETE === $gated['status'] ) {
			$over              = null !== $policy['max_total'] && $this->checkout->total_amount( $session->totals ) > $policy['max_total'];
			$session->status   = Status_Lifecycle::REQUIRES_ESCALATION;
			$session->messages = array( $over ? Status_Lifecycle::order_limit_message() : Status_Lifecycle::payment_not_supported_message() );
		} else {
			$session->status   = $gated['status'];
			$session->messages = $gated['messages'];
		}
		if ( $this->write_claimed( $session ) && $order instanceof WC_Order ) {
			$this->discard_order( $order );
		}
	}

	/**
	 * Delete the draft order and return to incomplete with a recoverable message.
	 *
	 * The order is only touched after the session write won.
	 *
	 * @param Checkout_Session     $session Session.
	 * @param WC_Order             $order   Draft order.
	 * @param array<string, mixed> $message Recoverable messages[] entry.
	 */
	private function roll_back_payment( Checkout_Session $session, WC_Order $order, array $message ): void {
		$session->status   = Status_Lifecycle::INCOMPLETE;
		$session->order_id = null;
		$session->messages = array( $message );
		if ( $this->write_claimed( $session ) ) {
			$this->discard_order( $order );
		}
	}

	/**
	 * Keep the order and leave the session locked. The charge is never retried automatically.
	 *
	 * @param Checkout_Session $session Session.
	 * @param WC_Order         $order   Order whose payment state is not confirmed.
	 * @param Charge_Result    $result  Bridge outcome.
	 */
	private function hold_unconfirmed( Checkout_Session $session, WC_Order $order, Charge_Result $result ): void {
		$this->guarded(
			static function () use ( $order, $result ): void {
				$order->update_meta_data( Order_Meta::CHARGE_OUTCOME, Charge_Result::UNKNOWN );
				$order->add_order_note(
					sprintf(
						/* translators: %s: machine code from the payment bridge */
						__( 'Payment state could not be confirmed (%s). Check the gateway before taking any action; the charge was not retried.', 'museconnect' ),
						sanitize_key( $result->code() )
					)
				);
				$order->save();
			}
		);
		$session->status   = Status_Lifecycle::COMPLETE_IN_PROGRESS;
		$session->order_id = $order->get_id() ? $order->get_id() : null;
		$session->messages = array( Status_Lifecycle::payment_unconfirmed_message() );
		$this->write_claimed( $session );

		/**
		 * Fires when a charge outcome could not be confirmed.
		 *
		 * @since 0.1.0
		 * @param int    $order_id   Order id.
		 * @param string $session_id Checkout session id.
		 */
		do_action( 'museconnect_payment_unconfirmed', (int) $order->get_id(), $session->id );
	}

	/**
	 * The gateway needs buyer authentication: keep the order, mark the outcome, escalate for good.
	 *
	 * The order is kept because a live PaymentIntent may still be completed. It goes on hold so the
	 * merchant sees it; it is never deleted.
	 *
	 * @param Checkout_Session $session Session.
	 * @param WC_Order         $order   Order with a live payment attempt.
	 * @param Charge_Result    $result  Bridge outcome, carrying the safe gateway reference.
	 */
	private function hold_for_action( Checkout_Session $session, WC_Order $order, Charge_Result $result ): void {
		$reference = preg_replace( '/[^A-Za-z0-9_.:-]/', '', $result->reference() );
		$this->guarded(
			static function () use ( $order, $reference ): void {
				$order->update_meta_data( Order_Meta::CHARGE_OUTCOME, Charge_Result::REQUIRES_ACTION );
				$order->add_order_note( __( 'The payment needs buyer authentication. The order is kept for the merchant; the buyer continues on the store.', 'museconnect' ) );
				if ( '' !== $reference ) {
					$order->update_meta_data( Order_Meta::CHARGE_REFERENCE, $reference );
					$order->add_order_note(
						sprintf(
							/* translators: %s: gateway payment reference such as a PaymentIntent id */
							__( 'Awaiting buyer action on payment reference %s', 'museconnect' ),
							$reference
						)
					);
				}
				$order->save();
			}
		);
		$this->guarded(
			static function () use ( $order ): void {
				$order->update_status( 'on-hold', __( 'Payment awaits buyer authentication.', 'museconnect' ) );
			}
		);
		$session->status   = Status_Lifecycle::REQUIRES_ESCALATION;
		$session->order_id = $order->get_id() ? $order->get_id() : null;
		$session->messages = array( Status_Lifecycle::payment_requires_action_message() );
		$this->write_claimed( $session );
	}

	/**
	 * Run a best-effort step that must not stop the session write after it.
	 *
	 * @param callable(): void $step Step.
	 */
	private function guarded( callable $step ): bool {
		try {
			$step();
			return true;
		} catch ( \Throwable ) {
			return false;
		}
	}

	/**
	 * Persist completed for a paid order. A lost write leaves the order alone.
	 *
	 * @param Checkout_Session $session Session.
	 * @param WC_Order         $order   Paid order.
	 */
	private function mark_completed( Checkout_Session $session, WC_Order $order ): void {
		$session->status   = Status_Lifecycle::COMPLETED;
		$session->order_id = $order->get_id();
		$session->messages = array();
		$this->write_claimed( $session );
	}

	/**
	 * The selected instrument, else the first, provided the bridge can charge it.
	 *
	 * @param Checkout_Session $session Session.
	 * @param Payment_Bridge   $bridge  Active bridge.
	 * @return array<string, mixed>|null
	 */
	private function select_instrument( Checkout_Session $session, Payment_Bridge $bridge ): ?array {
		$instruments = is_array( $session->payment['instruments'] ?? null ) ? array_values( $session->payment['instruments'] ) : array();
		$chosen      = null;
		foreach ( $instruments as $instrument ) {
			if ( is_array( $instrument ) && true === ( $instrument['selected'] ?? null ) ) {
				$chosen = $instrument;
				break;
			}
		}
		if ( null === $chosen && is_array( $instruments[0] ?? null ) ) {
			$chosen = $instruments[0];
		}

		return null !== $chosen && $bridge->supports_instrument( $chosen ) ? $chosen : null;
	}

	/**
	 * Unique key per charge attempt: session id plus a persisted counter.
	 *
	 * @param string $session_id Session id.
	 */
	private function next_attempt_key( string $session_id ): string {
		$name    = 'museconnect_attempts_' . $session_id;
		$attempt = (int) get_transient( $name ) + 1;
		set_transient( $name, $attempt, 3 * DAY_IN_SECONDS );
		return $session_id . '-' . $attempt;
	}

	/**
	 * Claim the session atomically, convert it to a pending order, and let $settle finish it.
	 *
	 * @param Checkout_Session         $session     Live session.
	 * @param string                   $from_status Status the stored row must still have.
	 * @param callable(WC_Order): void $settle      Completes the session or records its own outcome.
	 * @return array{session: Checkout_Session}|array{claim_refused: string}
	 */
	private function complete_with_order( Checkout_Session $session, string $from_status, callable $settle ): array {
		$version = $session->version;
		if ( Status_Lifecycle::REQUIRES_ESCALATION === $from_status ) {
			if ( ! $this->sessions->claim( $session->id, $from_status, $version, Status_Lifecycle::READY_FOR_COMPLETE ) ) {
				return array( 'claim_refused' => $session->id );
			}
			++$version;
			$from_status = Status_Lifecycle::READY_FOR_COMPLETE;
		}
		if ( ! $this->sessions->claim( $session->id, $from_status, $version ) ) {
			return array( 'claim_refused' => $session->id );
		}

		$session->version = $version + 1;
		$session->status  = Status_Lifecycle::COMPLETE_IN_PROGRESS;
		if ( ! $this->write_claimed( $session ) ) {
			return array( 'session' => $session );
		}

		$order = null;
		try {
			if ( ! $this->still_allowed( $session, $this->checkout->total_amount( $session->totals ) ) ) {
				$this->roll_back_to_escalation( $session, null );
				return array( 'session' => $session );
			}

			$order             = $this->orders->convert( $session );
			$session->order_id = $order->get_id();
			if ( ! $this->write_claimed( $session ) ) {
				return array( 'session' => $session );
			}

			$settle( $order );
		} catch ( \Throwable ) {
			$this->fail_after_error( $session, $order );
		} finally {
			if ( function_exists( 'WC' ) && WC()->cart ) {
				WC()->cart->empty_cart( true );
			}
		}//end try

		return array( 'session' => $session );
	}

	/**
	 * Recover from an exception during conversion or settlement.
	 *
	 * @param Checkout_Session $session Claimed session.
	 * @param WC_Order|null    $order   Order, when conversion got that far.
	 */
	private function fail_after_error( Checkout_Session $session, ?WC_Order $order ): void {
		$charged = false;
		if ( $order instanceof WC_Order ) {
			$fresh   = $order->get_id() ? wc_get_order( $order->get_id() ) : null;
			$charged = $this->charge_attempted( $order ) || ( $fresh instanceof WC_Order && $this->charge_attempted( $fresh ) );
		}

		if ( $charged && $order instanceof WC_Order ) {
			try {
				$this->hold_unconfirmed( $session, $order, Charge_Result::unknown( 'settle_exception' ) );
			} catch ( \Throwable ) {
				$this->adopt_current( $session );
			}
			return;
		}

		$session->status   = Status_Lifecycle::INCOMPLETE;
		$session->order_id = null;
		$session->messages = array( Status_Lifecycle::order_failed_message() );
		if ( $this->write_claimed( $session ) && $order instanceof WC_Order ) {
			$this->discard_order( $order );
		}
	}

	/**
	 * Persist a pre-claim state unless a concurrent write changed the row.
	 *
	 * @param Checkout_Session $session Session to store.
	 * @return array{session: Checkout_Session}|array{save_refused: string}
	 */
	private function save_session( Checkout_Session $session ): array {
		if ( ! $this->sessions->save_unless_locked( $session ) ) {
			return array( 'save_refused' => $session->id );
		}
		return array( 'session' => $session );
	}

	/**
	 * Whether an order carries any sign that a charge was attempted or an outcome recorded.
	 *
	 * @param WC_Order $order Order.
	 */
	private function charge_attempted( WC_Order $order ): bool {
		return '' !== (string) $order->get_meta( Order_Meta::PAYMENT_BRIDGE ) || '' !== (string) $order->get_meta( Order_Meta::CHARGE_OUTCOME );
	}
}
