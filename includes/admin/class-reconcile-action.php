<?php
/**
 * Merchant reconcile for checkout sessions stuck after an unconfirmed payment.
 *
 * Records the merchant's decision only. It never charges and never calls a gateway.
 *
 * @package MuseConnect
 */

namespace MuseConnect\Admin;

use MuseConnect\Checkout\Checkout_Session;
use MuseConnect\Checkout\Session_Repository;
use MuseConnect\Checkout\Status_Lifecycle;
use MuseConnect\Installer;
use WC_Order;

defined( 'ABSPATH' ) || exit;

/**
 * Lists stuck sessions and handles the two explicit merchant choices.
 */
final class Reconcile_Action {

	public const ACTION = 'museconnect_reconcile';

	/**
	 * Register hooks.
	 */
	public static function init(): void {
		add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'handle' ) );
		add_action( 'admin_notices', array( __CLASS__, 'render_notice' ) );
	}

	/**
	 * Sessions that need a merchant decision, oldest first.
	 *
	 * @return array<int, array{session_id: string, status: string, order_id: int, order_status: string, updated_at: string, version: int}>
	 */
	public static function stuck_sessions(): array {
		global $wpdb;

		/** This filter is documented in includes/checkout/class-checkout-controller.php */
		$threshold = max( 0, (int) apply_filters( 'museconnect_complete_unlock_seconds', 5 * MINUTE_IN_SECONDS, '' ) );
		$cutoff    = gmdate( 'Y-m-d H:i:s', time() - $threshold );
		$table     = Installer::sessions_table();

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE updated_at < %s AND order_id IS NOT NULL AND status IN ( %s, %s ) ORDER BY updated_at ASC LIMIT 200',
				$table,
				$cutoff,
				Status_Lifecycle::COMPLETE_IN_PROGRESS,
				Status_Lifecycle::REQUIRES_ESCALATION
			),
			ARRAY_A
		);

		$stuck = array();
		foreach ( (array) $rows as $row ) {
			$session  = Checkout_Session::from_row( $row );
			$order_id = (int) $session->order_id;
			$order    = wc_get_order( $order_id );
			$order    = $order instanceof WC_Order ? $order : null;
			if ( ! Status_Lifecycle::is_reconcilable( $session, $order ) ) {
				continue;
			}
			$stuck[] = array(
				'session_id'   => $session->id,
				'status'       => $session->status,
				'order_id'     => $order_id,
				'order_status' => $order ? $order->get_status() : '',
				'updated_at'   => $session->updated_at,
				'version'      => $session->version,
			);
		}
		return $stuck;
	}

	/**
	 * Echo the stuck-session table with the two action buttons per row.
	 */
	public static function render_list(): void {
		$rows = self::stuck_sessions();
		if ( ! $rows ) {
			echo '<p>' . esc_html__( 'No checkout sessions need reconciling.', 'museconnect' ) . '</p>';
			return;
		}

		echo '<p>' . esc_html__( 'Check the payment in your gateway dashboard first. These buttons only record the outcome in MuseConnect; they never charge or refund anything.', 'museconnect' ) . '</p>';
		echo '<table class="widefat striped"><thead><tr>';
		foreach ( array( __( 'Session', 'museconnect' ), __( 'Status', 'museconnect' ), __( 'Order', 'museconnect' ), __( 'Order status', 'museconnect' ), __( 'Last updated (UTC)', 'museconnect' ), __( 'Action', 'museconnect' ) ) as $heading ) {
			echo '<th>' . esc_html( $heading ) . '</th>';
		}
		echo '</tr></thead><tbody>';

		foreach ( $rows as $row ) {
			$order_cell = '&mdash;';
			if ( $row['order_id'] ) {
				$order      = wc_get_order( $row['order_id'] );
				$label      = '#' . $row['order_id'];
				$order_cell = $order instanceof WC_Order
					? '<a href="' . esc_url( $order->get_edit_order_url() ) . '">' . esc_html( $label ) . '</a>'
					: esc_html( $label );
			}

			echo '<tr>';
			echo '<td><code>' . esc_html( $row['session_id'] ) . '</code></td>';
			echo '<td>' . esc_html( $row['status'] ) . '</td>';
			echo '<td>' . wp_kses_post( $order_cell ) . '</td>';
			echo '<td>' . esc_html( '' !== $row['order_status'] ? $row['order_status'] : '-' ) . '</td>';
			echo '<td>' . esc_html( $row['updated_at'] ) . '</td>';
			echo '<td>';
			self::render_button( $row, 'complete', __( 'Mark completed', 'museconnect' ) );
			self::render_button( $row, 'release', __( 'Release to incomplete', 'museconnect' ) );
			echo '</td></tr>';
		}//end foreach

		echo '</tbody></table>';
	}

	/**
	 * One POST form with its nonce, bound to the version and order the admin was shown.
	 *
	 * @param array<string, mixed> $row    Row from stuck_sessions().
	 * @param string               $choice complete|release.
	 * @param string               $label  Button label.
	 */
	private static function render_button( array $row, string $choice, string $label ): void {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="museconnect-inline-form">';
		echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '" />';
		echo '<input type="hidden" name="session_id" value="' . esc_attr( $row['session_id'] ) . '" />';
		echo '<input type="hidden" name="version" value="' . esc_attr( (string) $row['version'] ) . '" />';
		echo '<input type="hidden" name="order_id" value="' . esc_attr( (string) $row['order_id'] ) . '" />';
		echo '<input type="hidden" name="choice" value="' . esc_attr( $choice ) . '" />';
		$nonce_id = 'museconnect-reconcile-' . md5( (string) $row['session_id'] . (string) $row['version'] . (string) $row['order_id'] . $choice );
		printf(
			'<input type="hidden" id="%1$s" name="_wpnonce" value="%2$s" />',
			esc_attr( $nonce_id ),
			esc_attr( wp_create_nonce( self::nonce_action( $row['session_id'], (int) $row['version'], (int) $row['order_id'] ) ) )
		);
		echo '<button type="submit" class="button">' . esc_html( $label ) . '</button>';
		echo '</form>';
	}

	/**
	 * Nonce action tied to one session state.
	 *
	 * @param string $session_id Session id.
	 * @param int    $version    Session version shown.
	 * @param int    $order_id   Linked order shown.
	 */
	private static function nonce_action( string $session_id, int $version, int $order_id ): string {
		return self::ACTION . '_' . $session_id . '_' . $version . '_' . $order_id;
	}

	/**
	 * Handle a reconcile submission, then redirect back to the Status section.
	 */
	public static function handle(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce capability.
			wp_die( esc_html__( 'You do not have permission to do this.', 'museconnect' ), '', array( 'response' => 403 ) );
		}

		$session_id = isset( $_POST['session_id'] ) ? sanitize_text_field( wp_unslash( $_POST['session_id'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified on the next line.
		$version    = isset( $_POST['version'] ) ? absint( wp_unslash( $_POST['version'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified on the next line.
		$order_id   = isset( $_POST['order_id'] ) ? absint( wp_unslash( $_POST['order_id'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		check_admin_referer( self::nonce_action( $session_id, $version, $order_id ) );

		$choice = isset( $_POST['choice'] ) ? sanitize_key( wp_unslash( $_POST['choice'] ) ) : '';
		$result = 'error';
		if ( '' !== $session_id && in_array( $choice, array( 'complete', 'release' ), true ) ) {
			$result = self::reconcile( $session_id, $choice, $version, $order_id );
		}

		wp_safe_redirect(
			add_query_arg(
				'museconnect_reconciled',
				$result,
				admin_url( 'admin.php?page=wc-settings&tab=museconnect&section=status' )
			)
		);
		exit;
	}

	/**
	 * Apply one choice with a version-checked write; change nothing on a lost race or a refused guard.
	 *
	 * @param string $session_id Session id.
	 * @param string $choice     complete|release.
	 * @param int    $version    Session version the admin was shown.
	 * @param int    $order_id   Order id the admin was shown.
	 * @return string ok|conflict|error|paid|unpaid|order_state|order_error
	 */
	private static function reconcile( string $session_id, string $choice, int $version, int $order_id ): string {
		$repository = new Session_Repository();
		$session    = $repository->find( $session_id );
		if ( null === $session ) {
			return 'error';
		}
		if ( $session->version !== $version || (int) $session->order_id !== $order_id ) {
			return 'conflict';
		}

		$order   = $order_id ? wc_get_order( $order_id ) : false;
		$order   = $order instanceof WC_Order ? $order : null;
		$refusal = Status_Lifecycle::reconcile_refusal( $session, $order, $choice );
		if ( '' !== $refusal ) {
			return in_array( $refusal, array( 'paid', 'unpaid', 'order_state' ), true ) ? $refusal : 'conflict';
		}

		if ( 'complete' === $choice ) {
			Status_Lifecycle::apply_reconciled_completed( $session );
		} else {
			Status_Lifecycle::apply_reconciled_release( $session );
		}
		if ( ! $repository->save_if_version( $session ) ) {
			return 'conflict';
		}

		try {
			$user = wp_get_current_user();
			if ( 'complete' === $choice ) {
				$order->add_order_note(
					sprintf(
						/* translators: %s: admin user login. */
						__( 'MuseConnect: %s reconciled the checkout session as completed after checking the gateway. No payment action was taken.', 'museconnect' ),
						$user->user_login
					)
				);
			} else {
				$note = sprintf(
					/* translators: %s: admin user login. */
					__( 'MuseConnect: %s released the checkout session to incomplete after checking the gateway.', 'museconnect' ),
					$user->user_login
				);
				$fresh = wc_get_order( $order_id );
				if ( $fresh instanceof WC_Order && ! $fresh->is_paid() && ! $fresh->has_status( array( 'processing', 'completed', 'cancelled', 'refunded' ) ) ) {
					$fresh->update_status( 'cancelled', $note );
				} elseif ( $fresh instanceof WC_Order ) {
					$fresh->add_order_note( $note );
				}
			}//end if
		} catch ( \Throwable $e ) {
			return 'order_error';
		}//end try
		return 'ok';
	}

	/**
	 * Show the outcome of the last reconcile.
	 */
	public static function render_notice(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) || ! isset( $_GET['museconnect_reconciled'] ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown, WordPress.Security.NonceVerification.Recommended -- WooCommerce capability; display only.
			return;
		}
		$result = sanitize_key( wp_unslash( $_GET['museconnect_reconciled'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( 'ok' === $result ) {
			$class   = 'notice-success';
			$message = __( 'Checkout session reconciled.', 'museconnect' );
		} elseif ( 'conflict' === $result ) {
			$class   = 'notice-error';
			$message = __( 'The session was changed by another request. Nothing was changed; review it and try again.', 'museconnect' );
		} elseif ( 'paid' === $result ) {
			$class   = 'notice-error';
			$message = __( 'The linked order is paid. Nothing was changed; use Mark completed instead.', 'museconnect' );
		} elseif ( 'unpaid' === $result ) {
			$class   = 'notice-error';
			$message = __( 'The linked order is not paid in WooCommerce. Mark the order paid in WooCommerce first; Get Checkout then settles the session. Nothing was changed.', 'museconnect' );
		} elseif ( 'order_state' === $result ) {
			$class   = 'notice-error';
			$message = __( 'The linked order is cancelled, refunded or failed, so it cannot be marked completed. Nothing was changed.', 'museconnect' );
		} elseif ( 'order_error' === $result ) {
			$class   = 'notice-warning';
			$message = __( 'The session was updated but the order could not be updated. Check the order manually.', 'museconnect' );
		} else {
			$class   = 'notice-error';
			$message = __( 'The session could not be reconciled.', 'museconnect' );
		}//end if
		printf( '<div class="notice %s"><p>%s</p></div>', esc_attr( $class ), esc_html( $message ) );
	}
}
