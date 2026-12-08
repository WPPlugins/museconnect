<?php
/**
 * Merchant alerts for a charge that may exist without a saved order, and for unconfirmed payments.
 *
 * @package MuseConnect
 */

namespace MuseConnect\Admin;

use MuseConnect\Order_Meta;
use MuseConnect\Settings;
use WC_Order;

defined( 'ABSPATH' ) || exit;

/**
 * Stores a short alert list, shows it in wp-admin, and emails support once per type per hour.
 */
final class Merchant_Alerts {

	public const OPTION = 'museconnect_alerts';

	private const CAP = 20;

	/**
	 * Register hooks.
	 */
	public static function init(): void {
		self::register_listeners();
		add_action( 'admin_notices', array( self::class, 'render_notice' ) );
	}

	/**
	 * Record alerts from storefront checkout, REST, and webhooks, not only wp-admin.
	 */
	public static function register_listeners(): void {
		static $registered = false;
		if ( $registered ) {
			return;
		}
		$registered = true;
		add_action( 'museconnect_payment_unconfirmed', array( self::class, 'on_payment_unconfirmed' ), 10, 2 );
		add_action( 'museconnect_order_cleanup_failed', array( self::class, 'on_cleanup_failed' ), 10, 2 );
		add_action( 'museconnect_duplicate_payment', array( self::class, 'on_duplicate_payment' ), 10, 2 );
	}

	/**
	 * Record an unconfirmed payment.
	 *
	 * @param int    $order_id   Order id.
	 * @param string $session_id Session id.
	 */
	public static function on_payment_unconfirmed( $order_id, $session_id ): void {
		self::record( 'payment_unconfirmed', (int) $order_id, is_scalar( $session_id ) ? (string) $session_id : '' );
	}

	/**
	 * Record a draft order that could not be deleted or canceled.
	 *
	 * @param int  $order_id Order id.
	 * @param bool $noted    Unused. The cleanup hook reports whether a note was saved.
	 */
	public static function on_cleanup_failed( $order_id, $noted ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed
		$order   = function_exists( 'wc_get_order' ) ? wc_get_order( (int) $order_id ) : false;
		$session = $order instanceof WC_Order ? (string) $order->get_meta( Order_Meta::SESSION_ID ) : '';
		self::record( 'cleanup_failed', (int) $order_id, $session );
	}

	/**
	 * Record a storefront payment that landed beside an in-progress or already completed checkout.
	 *
	 * @param int    $order_id   Paid order id.
	 * @param string $session_id Session id.
	 */
	public static function on_duplicate_payment( $order_id, $session_id ): void {
		self::record( 'duplicate_payment', (int) $order_id, is_scalar( $session_id ) ? (string) $session_id : '' );
	}

	/**
	 * Append one alert and keep the newest 20.
	 *
	 * @param string $type       cleanup_failed, payment_unconfirmed, or duplicate_payment.
	 * @param int    $order_id   Order id.
	 * @param string $session_id Session id.
	 */
	public static function record( string $type, int $order_id, string $session_id ): void {
		if ( ! in_array( $type, array( 'cleanup_failed', 'payment_unconfirmed', 'duplicate_payment' ), true ) ) {
			return;
		}

		$items   = self::items();
		$items[] = array(
			'type'       => $type,
			'order_id'   => max( 0, $order_id ),
			'session_id' => substr( sanitize_text_field( $session_id ), 0, 64 ),
			'time'       => time(),
		);
		if ( count( $items ) > self::CAP ) {
			$items = array_slice( $items, -1 * self::CAP );
		}
		update_option( self::OPTION, $items, false );
		self::maybe_mail( $type );
	}

	/**
	 * Stored alerts, oldest first.
	 *
	 * @return array<int, array{type:string,order_id:int,session_id:string,time:int}>
	 */
	public static function items(): array {
		$stored = get_option( self::OPTION, array() );
		if ( ! is_array( $stored ) ) {
			return array();
		}
		$items = array();
		foreach ( $stored as $item ) {
			if ( ! is_array( $item ) || ! isset( $item['type'] ) ) {
				continue;
			}
			$items[] = array(
				'type'       => (string) $item['type'],
				'order_id'   => (int) ( $item['order_id'] ?? 0 ),
				'session_id' => (string) ( $item['session_id'] ?? '' ),
				'time'       => (int) ( $item['time'] ?? 0 ),
			);
		}
		return $items;
	}

	/**
	 * Status-page row: stuck sessions plus orders flagged by a failed cleanup.
	 *
	 * @return array{label:string,level:string,detail:string}
	 */
	public static function status_row(): array {
		$stuck      = count( Reconcile_Action::stuck_sessions() );
		$cleanup    = array();
		$duplicates = array();
		foreach ( self::items() as $item ) {
			if ( 'cleanup_failed' === $item['type'] && $item['order_id'] > 0 ) {
				$cleanup[] = $item['order_id'];
			}
			if ( 'duplicate_payment' === $item['type'] && $item['order_id'] > 0 ) {
				$duplicates[] = $item['order_id'];
			}
		}
		$cleanup    = array_values( array_unique( $cleanup ) );
		$duplicates = array_values( array_unique( $duplicates ) );
		$warn       = $stuck > 0 || $cleanup || $duplicates;
		$ids        = $cleanup ? implode( ', ', $cleanup ) : __( 'none', 'museconnect' );
		$dup_ids    = $duplicates ? implode( ', ', $duplicates ) : __( 'none', 'museconnect' );

		return array(
			'label'  => __( 'Merchant alerts', 'museconnect' ),
			'level'  => $warn ? 'warn' : 'pass',
			/* translators: 1: stuck session count, 2: cleanup-failure order ids or "none", 3: duplicate-payment order ids or "none". */
			'detail' => sprintf( __( '%1$d stuck sessions. Cleanup-failure orders: %2$s. Duplicate payments: %3$s.', 'museconnect' ), $stuck, $ids, $dup_ids ),
		);
	}

	/**
	 * Error notice on WooCommerce and MuseConnect screens until this user dismisses the current set.
	 */
	public static function render_notice(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce capability.
			return;
		}
		if ( ! Admin::is_notice_screen() ) {
			return;
		}
		$items = self::items();
		if ( ! $items ) {
			return;
		}
		$user_id = get_current_user_id();
		if ( $user_id && (string) get_user_meta( $user_id, 'museconnect_dismiss_merchant_alerts', true ) === self::fingerprint() ) {
			return;
		}

		$unconfirmed = 0;
		$cleanup     = 0;
		$duplicates  = 0;
		foreach ( $items as $item ) {
			if ( 'payment_unconfirmed' === $item['type'] ) {
				++$unconfirmed;
			} elseif ( 'cleanup_failed' === $item['type'] ) {
				++$cleanup;
			} elseif ( 'duplicate_payment' === $item['type'] ) {
				++$duplicates;
			}
		}

		echo '<div class="notice notice-error is-dismissible" data-museconnect-notice="merchant_alerts"><p>';
		echo esc_html(
			sprintf(
				/* translators: 1: unconfirmed payment count, 2: cleanup-failure count, 3: duplicate storefront payment count. */
				__( 'MuseConnect: %1$d payments could not be confirmed, %2$d orders could not be cleaned up, and %3$d storefront payments arrived after checkout was already taken.', 'museconnect' ),
				$unconfirmed,
				$cleanup,
				$duplicates
			)
		);
		echo '</p></div>';
	}

	/**
	 * Hide the current alert set for this user. A new alert shows the banner again.
	 * The status screen still lists unconfirmed payments after the banner is dismissed.
	 */
	public static function remember_dismissal(): void {
		$user_id = get_current_user_id();
		if ( $user_id ) {
			update_user_meta( $user_id, 'museconnect_dismiss_merchant_alerts', self::fingerprint() );
		}
	}

	/**
	 * Stable id of the alerts currently stored.
	 */
	public static function fingerprint(): string {
		$parts = array();
		foreach ( self::items() as $item ) {
			$parts[] = $item['type'] . ':' . $item['order_id'] . ':' . $item['session_id'] . ':' . $item['time'];
		}
		return md5( implode( '|', $parts ) );
	}

	/**
	 * One email per alert type per hour.
	 *
	 * @param string $type Alert type.
	 */
	private static function maybe_mail( string $type ): void {
		$email = sanitize_email( (string) Settings::get( 'support_email' ) );
		if ( '' === $email || ! is_email( $email ) ) {
			return;
		}
		$key = 'museconnect_alert_mail_' . $type;
		if ( get_transient( $key ) ) {
			return;
		}
		set_transient( $key, 1, HOUR_IN_SECONDS );

		wp_mail(
			$email,
			sprintf(
				/* translators: %s: alert type. */
				__( 'MuseConnect alert: %s', 'museconnect' ),
				$type
			),
			__( 'A checkout may have taken payment without a confirmed saved order. Review MuseConnect alerts in WooCommerce admin before charging again.', 'museconnect' )
		);
	}
}
