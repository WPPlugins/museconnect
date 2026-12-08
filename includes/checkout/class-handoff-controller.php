<?php
/**
 * Serves the continue_url handoff at /ucp-checkout/{id}.
 *
 * The session id is the only bearer secret. This page never prints buyer
 * details and tells caches not to store it. The page itself does not write
 * the session row. Order placement and payment hooks do, so a browser
 * payment can close the checkout.
 *
 * @package MuseConnect
 */

namespace MuseConnect\Checkout;

use MuseConnect\Order_Meta;
use WC_Cart;
use WC_Customer;
use WC_Order;
use WC_Product;

defined( 'ABSPATH' ) || exit;

/**
 * Rebuilds the live WooCommerce cart for a checkout session and opens the store checkout.
 */
final class Handoff_Controller {

	private const PATH = '/ucp-checkout';

	/**
	 * Session key holding checkout field values for this handoff only.
	 *
	 * Stored server-side on the WooCommerce session. Cleared once an order is placed.
	 */
	private const PREFILL_KEY = 'museconnect_handoff_fields';

	/**
	 * Session key holding the UCP checkout id for the order this browser places.
	 */
	private const SESSION_KEY = 'museconnect_handoff_session_id';

	/**
	 * Checkout session ids this handoff accepts.
	 */
	private const SESSION_ID_PATTERN = '/\A' . Session_Repository::ID_PATTERN . '\z/';

	/**
	 * Checkout fields filled from the session while PREFILL_KEY is set.
	 */
	private const PREFILL_FIELDS = array(
		'billing_first_name',
		'billing_last_name',
		'billing_email',
		'billing_phone',
		'billing_address_1',
		'billing_address_2',
		'billing_city',
		'billing_state',
		'billing_postcode',
		'billing_country',
		'shipping_first_name',
		'shipping_last_name',
		'shipping_phone',
		'shipping_address_1',
		'shipping_address_2',
		'shipping_city',
		'shipping_state',
		'shipping_postcode',
		'shipping_country',
	);

	/**
	 * Serve GET/HEAD/POST /ucp-checkout/{id} and exit. Any other path returns without output.
	 */
	public static function handle_request(): void {
		$id = self::session_id_from_request();
		if ( null === $id ) {
			return;
		}

		if ( ! in_array( self::request_method(), array( 'GET', 'HEAD', 'POST' ), true ) ) {
			self::privacy_headers();
			self::send_status( 405 );
			self::send_header( 'Allow: GET, HEAD, POST' );
			self::finish();
			return;
		}

		if ( ! preg_match( '/\Achk_[A-Za-z0-9]{20}\z/', $id ) ) {
			self::render_page(
				404,
				__( 'Checkout not found', 'museconnect' ),
				__( 'This checkout link is not valid.', 'museconnect' )
			);
			return;
		}

		$session = ( new Session_Repository() )->find( $id );
		if ( null === $session ) {
			self::render_page(
				404,
				__( 'Checkout not found', 'museconnect' ),
				__( 'This checkout link is not valid.', 'museconnect' )
			);
			return;
		}

		self::dispatch( $session );
	}

	/**
	 * Prefill checkout inputs from the handoff.
	 *
	 * WooCommerce reads a logged-in account before the session customer. The
	 * filter runs first, and only while this handoff stored field values, so a
	 * normal checkout is left alone.
	 *
	 * @param mixed  $value Current field value.
	 * @param string $input Checkout field key.
	 * @return mixed
	 */
	public static function checkout_value( $value, $input ) {
		if ( null !== $value && '' !== $value ) {
			return $value;
		}
		if ( ! is_string( $input ) || ! in_array( $input, self::PREFILL_FIELDS, true ) ) {
			return $value;
		}
		if ( ! function_exists( 'WC' ) || ! WC()->session ) {
			return $value;
		}
		$fields = WC()->session->get( self::PREFILL_KEY );
		if ( ! is_array( $fields ) || ! isset( $fields[ $input ] ) || ! is_scalar( $fields[ $input ] ) ) {
			return $value;
		}
		$stored = trim( (string) $fields[ $input ] );
		return '' !== $stored ? $stored : $value;
	}

	/**
	 * Drop handoff field values once an order is placed.
	 */
	public static function clear_prefill(): void {
		if ( function_exists( 'WC' ) && WC()->session ) {
			WC()->session->set( self::PREFILL_KEY, null );
			WC()->session->set( self::SESSION_KEY, null );
		}
	}

	/**
	 * Stamp the WooCommerce order created from this handoff and remember it on the session.
	 *
	 * Runs before clear_prefill(). An unpaid order stays requires_escalation. An order that is
	 * already paid is completed in the same write. Does not create a second order.
	 *
	 * @param int|WC_Order  $order_id    Order id, or the order when the Store API passes it first.
	 * @param mixed         $posted_data Classic checkout form data. Unused.
	 * @param WC_Order|null $order       Order on the classic checkout hook.
	 */
	public static function link_checkout_order( $order_id, $posted_data = null, $order = null ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed
		if ( $order_id instanceof WC_Order ) {
			$order = $order_id;
		} elseif ( ! $order instanceof WC_Order && function_exists( 'wc_get_order' ) ) {
			$loaded = wc_get_order( $order_id );
			$order  = $loaded instanceof WC_Order ? $loaded : null;
		}
		if ( $order instanceof WC_Order ) {
			self::attach_order( $order );
		}
	}

	/**
	 * Close the checkout session once WooCommerce reports the linked order paid.
	 *
	 * An on-hold order (for example 3-D Secure) is left alone. Does not charge.
	 *
	 * @param int|WC_Order $order_id Order id, or the order.
	 */
	public static function settle_paid_order( $order_id ): void {
		$order = $order_id instanceof WC_Order ? $order_id : null;
		if ( ! $order instanceof WC_Order && function_exists( 'wc_get_order' ) ) {
			$loaded = wc_get_order( $order_id );
			$order  = $loaded instanceof WC_Order ? $loaded : null;
		}
		if ( ! $order instanceof WC_Order || ! self::order_is_paid( $order ) ) {
			return;
		}

		$id = (string) $order->get_meta( Order_Meta::SESSION_ID );
		if ( ! preg_match( self::SESSION_ID_PATTERN, $id ) ) {
			return;
		}

		$repo    = new Session_Repository();
		$session = $repo->find( $id );
		if ( null === $session ) {
			return;
		}
		if ( Status_Lifecycle::COMPLETED === $session->status && (int) $session->order_id === (int) $order->get_id() ) {
			return;
		}
		if ( Status_Lifecycle::COMPLETE_IN_PROGRESS === $session->status && (int) $session->order_id === (int) $order->get_id() ) {
			return;
		}
		if ( Status_Lifecycle::COMPLETE_IN_PROGRESS === $session->status
			|| ( Status_Lifecycle::COMPLETED === $session->status && $session->order_id && (int) $session->order_id !== (int) $order->get_id() ) ) {
			self::note_conflicting_payment( $order, $session );
			return;
		}
		if ( Status_Lifecycle::CANCELED === $session->status ) {
			return;
		}
		if ( $session->order_id && (int) $session->order_id !== (int) $order->get_id() ) {
			self::note_conflicting_payment( $order, $session );
			return;
		}

		$session->status   = Status_Lifecycle::COMPLETED;
		$session->order_id = $order->get_id();
		$session->messages = array();
		$repo->save_unless_locked( $session );
	}

	/**
	 * Tell the merchant that a storefront payment landed on a checkout the agent was already completing.
	 *
	 * @param WC_Order         $order   Paid storefront order.
	 * @param Checkout_Session $session Checkout already completed, or mid-completion, for a different order.
	 */
	private static function note_conflicting_payment( WC_Order $order, Checkout_Session $session ): void {
		$order->add_order_note(
			sprintf(
				/* translators: 1: checkout session id, 2: session status. */
				__( 'This paid order is linked to UCP checkout %1$s, which is already %2$s. Refund one of the payments.', 'museconnect' ),
				$session->id,
				$session->status
			)
		);

		/**
		 * Fires when a paid storefront order is linked to a checkout that already has another order.
		 *
		 * @since 0.1.0
		 *
		 * @param int    $order_id   Paid order id.
		 * @param string $session_id Checkout session id.
		 */
		do_action( 'museconnect_duplicate_payment', $order->get_id(), $session->id );
	}

	/**
	 * Route a loaded session. Does not write the session row.
	 *
	 * @param Checkout_Session $session Loaded session.
	 */
	private static function dispatch( Checkout_Session $session ): void {
		$order = self::linked_order( $session );

		if ( Status_Lifecycle::COMPLETED === $session->status || ( $order instanceof WC_Order && self::order_is_paid( $order ) ) ) {
			self::redirect_completed( $order );
			return;
		}

		// An unconfirmed charge stays put. Opening checkout here could take payment a second time.
		if ( Status_Lifecycle::COMPLETE_IN_PROGRESS === $session->status ) {
			self::render_page(
				200,
				__( 'Checkout in progress', 'museconnect' ),
				__( 'This checkout is still being confirmed. If a payment went through, the store will email a receipt.', 'museconnect' )
			);
			return;
		}

		if ( Status_Lifecycle::CANCELED === $session->status ) {
			self::render_unavailable();
			return;
		}

		// 3-D Secure keeps the order on hold past expires_at. The checkout controller does not expire that hold.
		if ( $order instanceof WC_Order && $order->has_status( 'on-hold' ) ) {
			self::redirect_to( $order->get_checkout_payment_url() );
			return;
		}

		if ( $session->is_expired() ) {
			self::render_unavailable();
			return;
		}

		if ( $order instanceof WC_Order && $order->needs_payment() ) {
			self::redirect_to( $order->get_checkout_payment_url() );
			return;
		}

		self::begin_cart_handoff( $session );
	}

	/**
	 * Rebuild the cart when it is empty, or ask the shopper first when it already has items.
	 *
	 * @param Checkout_Session $session Session to rebuild.
	 */
	private static function begin_cart_handoff( Checkout_Session $session ): void {
		if ( ! self::ensure_cart() ) {
			self::render_page(
				503,
				__( 'Checkout unavailable', 'museconnect' ),
				__( 'The store checkout could not be prepared. Please try again from the shop.', 'museconnect' )
			);
			return;
		}

		$method     = self::request_method();
		$cart_empty = WC()->cart->is_empty();

		if ( 'HEAD' === $method ) {
			self::privacy_headers();
			self::send_status( 204 );
			self::finish();
			return;
		}

		if ( $cart_empty ) {
			if ( 'GET' === $method || 'POST' === $method ) {
				self::rehydrate( $session );
			}
			return;
		}

		if ( 'GET' === $method ) {
			self::render_confirm_page( $session->id );
			return;
		}

		if ( 'POST' === $method ) {
			if ( ! self::confirmed_handoff_post( $session->id ) ) {
				self::render_page(
					403,
					__( 'Checkout unavailable', 'museconnect' ),
					__( 'This checkout could not be continued from this request.', 'museconnect' )
				);
				return;
			}
			self::rehydrate( $session );
		}
	}

	/**
	 * Replace the live cart with the session lines and open the store checkout.
	 *
	 * @param Checkout_Session $session Session to rebuild.
	 */
	private static function rehydrate( Checkout_Session $session ): void {
		if ( ! WC()->cart instanceof WC_Cart ) {
			self::render_page(
				503,
				__( 'Checkout unavailable', 'museconnect' ),
				__( 'The store checkout could not be prepared. Please try again from the shop.', 'museconnect' )
			);
			return;
		}

		WC()->cart->empty_cart();

		$skipped = 0;
		foreach ( $session->line_items as $line ) {
			if ( ! self::add_line( $line ) ) {
				++$skipped;
			}
		}

		if ( $skipped > 0 ) {
			wc_add_notice( self::skipped_notice( $skipped ), 'notice' );
		}

		if ( WC()->cart->is_empty() ) {
			self::persist_frontend_session( null );
			self::redirect_to( self::shop_url() );
			return;
		}

		$fields = self::prefill_customer( $session );
		self::choose_shipping();
		self::persist_frontend_session( $fields, $session->id );
		self::redirect_to( self::checkout_url() );
	}

	/**
	 * Confirm page when the visitor already has items in their cart.
	 *
	 * @param string $session_id Checkout session id.
	 */
	private static function render_confirm_page( string $session_id ): void {
		self::privacy_headers();
		// no-referrer makes Chrome send Origin: null, which fails the same-site check.
		self::send_header( 'Referrer-Policy: same-origin' );
		self::send_status( 200 );
		$charset = sanitize_text_field( (string) get_option( 'blog_charset' ) );
		if ( '' === $charset ) {
			$charset = 'UTF-8';
		}
		self::send_header( 'Content-Type: text/html; charset=' . $charset );
		if ( 'HEAD' !== self::request_method() ) {
			$action = home_url( self::PATH . '/' . $session_id );
			$nonce  = wp_nonce_field( 'museconnect_handoff_' . $session_id, '_wpnonce', true, false );
			printf(
				'<!DOCTYPE html><html lang="%7$s"><head><meta charset="%1$s"><meta name="viewport" content="width=device-width, initial-scale=1"><title>%2$s</title></head><body><main><h1>%2$s</h1><p>%3$s</p><form method="post" action="%4$s">%5$s<button type="submit">%6$s</button></form><p><a href="%8$s">%9$s</a></p></main></body></html>',
				esc_attr( $charset ),
				esc_html__( 'Continue to checkout', 'museconnect' ),
				esc_html__( 'Continuing replaces the items currently in your cart with this checkout.', 'museconnect' ),
				esc_url( $action ),
				$nonce, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- wp_nonce_field HTML.
				esc_html__( 'Continue to checkout', 'museconnect' ),
				esc_attr( get_bloginfo( 'language' ) ),
				esc_url( self::shop_url() ),
				esc_html__( 'Return to the shop', 'museconnect' )
			);
		}
		self::finish();
	}

	/**
	 * Whether this POST is a same-site confirm for the given checkout id.
	 *
	 * Does not read Referer. The confirm page sends Referrer-Policy: same-origin so the POST Origin is this site.
	 *
	 * @param string $session_id Checkout session id.
	 */
	private static function confirmed_handoff_post( string $session_id ): bool {
		$nonce = isset( $_POST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified below.
		if ( '' === $nonce || ! wp_verify_nonce( $nonce, 'museconnect_handoff_' . $session_id ) ) {
			return false;
		}

		$fetch_site = isset( $_SERVER['HTTP_SEC_FETCH_SITE'] ) ? strtolower( sanitize_text_field( wp_unslash( $_SERVER['HTTP_SEC_FETCH_SITE'] ) ) ) : '';
		if ( 'cross-site' === $fetch_site ) {
			return false;
		}

		$origin = isset( $_SERVER['HTTP_ORIGIN'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_ORIGIN'] ) ) : '';
		$home   = self::site_origin();
		if ( '' !== $origin && ! hash_equals( $home, $origin ) ) {
			return false;
		}

		if ( 'same-origin' === $fetch_site ) {
			return true;
		}
		return '' !== $origin && hash_equals( $home, $origin );
	}

	/**
	 * Scheme, host, and port of home_url(), with no path.
	 */
	private static function site_origin(): string {
		$parts  = wp_parse_url( home_url( '/' ) );
		$scheme = is_array( $parts ) && isset( $parts['scheme'] ) ? (string) $parts['scheme'] : 'https';
		$host   = is_array( $parts ) && isset( $parts['host'] ) ? (string) $parts['host'] : '';
		if ( '' === $host ) {
			return '';
		}
		$origin = $scheme . '://' . $host;
		if ( is_array( $parts ) && isset( $parts['port'] ) ) {
			$origin .= ':' . (int) $parts['port'];
		}
		return $origin;
	}

	/**
	 * Cart, customer, and session for a browser that may not have a shopper cookie yet.
	 */
	private static function ensure_cart(): bool {
		if ( ! function_exists( 'wc_load_cart' ) || ! function_exists( 'WC' ) ) {
			return false;
		}
		wc_load_cart();
		return WC()->cart instanceof WC_Cart && WC()->customer instanceof WC_Customer && WC()->session;
	}

	/**
	 * Add one session line. Unavailable products are skipped.
	 *
	 * @param mixed $line Stored line item.
	 */
	private static function add_line( $line ): bool {
		if ( ! is_array( $line ) || ! WC()->cart instanceof WC_Cart ) {
			return false;
		}
		$nested  = is_array( $line['item'] ?? null ) ? $line['item'] : array();
		$id      = isset( $nested['id'] ) && is_scalar( $nested['id'] ) ? trim( (string) $nested['id'] ) : '';
		$product = '' !== $id && ctype_digit( $id ) ? wc_get_product( (int) $id ) : false;
		if ( ! $product instanceof WC_Product || ! $product->is_purchasable() || ! $product->is_in_stock() ) {
			return false;
		}

		$qty = max( 1, (int) ( $line['quantity'] ?? 1 ) );
		if ( $product->managing_stock() && ! $product->has_enough_stock( $qty ) ) {
			return false;
		}

		if ( $product->is_type( 'variation' ) ) {
			$parent = $product->get_parent_id();
			if ( $parent <= 0 ) {
				return false;
			}
			$added = WC()->cart->add_to_cart( $parent, $qty, $product->get_id(), $product->get_variation_attributes() );
		} else {
			$added = WC()->cart->add_to_cart( $product->get_id(), $qty );
		}

		return false !== $added && '' !== (string) $added;
	}

	/**
	 * Copy buyer and destination onto the session customer.
	 *
	 * @param Checkout_Session $session Session.
	 * @return array<string, string> Checkout field values to replay on the next request.
	 */
	private static function prefill_customer( Checkout_Session $session ): array {
		$customer = WC()->customer;
		if ( ! $customer instanceof WC_Customer ) {
			return array();
		}

		$buyer_raw   = is_array( $session->buyer ) ? $session->buyer : null;
		$fulfillment = is_array( $session->fulfillment ) ? $session->fulfillment : null;
		$buyer       = Address_Normalizer::buyer( $buyer_raw );
		$destination = Address_Normalizer::destination( $fulfillment, $buyer_raw );

		Cart_Calculator::point_customer_at( $customer, $destination );

		$line2      = is_array( $destination ) ? $destination['extended_address'] : '';
		$ship_first = is_array( $destination ) && '' !== $destination['first_name'] ? $destination['first_name'] : $buyer['first_name'];
		$ship_last  = is_array( $destination ) && '' !== $destination['last_name'] ? $destination['last_name'] : $buyer['last_name'];
		$ship_phone = is_array( $destination ) && '' !== $destination['phone_number'] ? $destination['phone_number'] : $buyer['phone_number'];

		try {
			$customer->set_billing_first_name( $buyer['first_name'] );
			$customer->set_billing_last_name( $buyer['last_name'] );
			$customer->set_billing_email( $buyer['email'] );
			$customer->set_billing_phone( $buyer['phone_number'] );
			$customer->set_billing_address_2( $line2 );
			$customer->set_shipping_first_name( $ship_first );
			$customer->set_shipping_last_name( $ship_last );
			$customer->set_shipping_phone( $ship_phone );
			$customer->set_shipping_address_2( $line2 );
			$customer->set_calculated_shipping( true );
			if ( is_callable( array( $customer, 'save_data' ) ) ) {
				$customer->save_data();
			} else {
				$customer->save();
			}
		} catch ( \Throwable ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- a bad field must not block the redirect.
		}

		$fields = array();
		foreach ( self::PREFILL_FIELDS as $field ) {
			$getter = 'get_' . $field;
			if ( is_callable( array( $customer, $getter ) ) ) {
				$fields[ $field ] = (string) $customer->{$getter}();
			}
		}
		return $fields;
	}

	/**
	 * Apply the same shipping choice the quote and the order use.
	 */
	private static function choose_shipping(): void {
		if ( ! WC()->cart instanceof WC_Cart ) {
			return;
		}
		if ( WC()->session ) {
			WC()->session->set( 'chosen_shipping_methods', array() );
		}
		try {
			WC()->cart->calculate_totals();
			if ( Shipping_Rate_Chooser::select_in_session() ) {
				WC()->cart->calculate_totals();
			}
		} catch ( \Throwable ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- checkout recalculates on the next page.
		}
	}

	/**
	 * Keep the cart on the browser session, and store checkout field values server-side.
	 *
	 * @param array<string, string>|null $fields     Field values, or null when nothing should be prefilled.
	 * @param string                     $session_id Checkout id to attach to the next order, or empty to clear it.
	 */
	private static function persist_frontend_session( ?array $fields, string $session_id = '' ): void {
		if ( ! WC()->session ) {
			return;
		}
		WC()->session->set( self::PREFILL_KEY, $fields );
		WC()->session->set( self::SESSION_KEY, self::valid_session_id( $session_id ) );
		if ( is_callable( array( WC()->session, 'set_customer_session_cookie' ) ) ) {
			WC()->session->set_customer_session_cookie( true );
		}
	}

	/**
	 * Checkout id stored for this browser, or null when it is missing or malformed.
	 *
	 * @param string $id Candidate session id.
	 */
	private static function valid_session_id( string $id ): ?string {
		return preg_match( self::SESSION_ID_PATTERN, $id ) ? $id : null;
	}

	/**
	 * Session id remembered by the handoff, if the browser still has one.
	 */
	private static function remembered_session_id(): string {
		if ( ! function_exists( 'WC' ) || ! WC()->session ) {
			return '';
		}
		$stored = WC()->session->get( self::SESSION_KEY );
		if ( ! is_string( $stored ) ) {
			return '';
		}
		return self::valid_session_id( $stored ) ?? '';
	}

	/**
	 * Refuse a classic storefront checkout while the remembered UCP session is closed.
	 *
	 * @param mixed $data   Posted checkout data. Unused.
	 * @param mixed $errors Validation errors.
	 */
	public static function refuse_closed_session_checkout( $data = null, $errors = null ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found
		$status = self::remembered_closed_status();
		if ( $errors instanceof \WP_Error && null !== $status ) {
			$errors->add( 'museconnect_checkout_closed', self::closed_checkout_message( $status ) );
		}
	}

	/**
	 * Store API equivalent of refuse_closed_session_checkout().
	 *
	 * Runs at the end of order update, before Store API payment. A session the
	 * agent has already claimed — or canceled — stops an unpaid charge.
	 *
	 * @param mixed $order Order being checked out, when the hook provides it.
	 * @throws \Exception When the remembered session is closed for another order.
	 */
	public static function refuse_closed_session_store_api( $order = null ): void {
		if ( $order instanceof WC_Order && self::order_is_paid( $order ) ) {
			return;
		}
		$id = self::remembered_session_id();
		if ( '' === $id ) {
			return;
		}
		$session = ( new Session_Repository() )->find( $id );
		if ( null === $session || $session->is_expired() ) {
			return;
		}
		if ( ! self::status_blocks_storefront( $session->status ) ) {
			return;
		}
		// Canceled always blocks unpaid payment. Completed / in-progress still
		// allow the agent's own linked order through.
		if ( Status_Lifecycle::CANCELED !== $session->status
			&& $order instanceof WC_Order
			&& (int) $session->order_id === (int) $order->get_id() ) {
			return;
		}
		self::abort_storefront_charge( $session->status );
	}

	/**
	 * Status of the remembered session when it blocks storefront payment.
	 *
	 * @return string|null Status string, or null when payment may proceed.
	 */
	private static function remembered_closed_status(): ?string {
		$id = self::remembered_session_id();
		if ( '' === $id ) {
			return null;
		}
		$session = ( new Session_Repository() )->find( $id );
		if ( null === $session || ! self::status_blocks_storefront( $session->status ) ) {
			return null;
		}
		return $session->status;
	}

	/**
	 * Whether this UCP status must stop an unpaid storefront charge.
	 *
	 * @param string $status Session status.
	 */
	private static function status_blocks_storefront( string $status ): bool {
		return in_array(
			$status,
			array(
				Status_Lifecycle::COMPLETED,
				Status_Lifecycle::COMPLETE_IN_PROGRESS,
				Status_Lifecycle::CANCELED,
			),
			true
		);
	}

	/**
	 * Buyer-facing refusal text.
	 *
	 * @param string|null $status Closed session status, when known.
	 */
	private static function closed_checkout_message( ?string $status = null ): string {
		if ( Status_Lifecycle::CANCELED === $status ) {
			return __( 'This checkout was canceled. Start a new checkout before paying.', 'museconnect' );
		}
		return __( 'This checkout was already paid or is being confirmed. Check your email for a receipt before paying again.', 'museconnect' );
	}

	/**
	 * Tag the placed order and point the checkout session at it.
	 *
	 * An unpaid order is refused when the session is already claimed by another
	 * order, or when the session write loses a race.
	 *
	 * @param WC_Order $order Order WooCommerce just created.
	 * @throws \Exception When this unpaid order must not be charged.
	 */
	private static function attach_order( WC_Order $order ): void {
		$id = self::remembered_session_id();
		if ( '' === $id ) {
			return;
		}

		$repo    = new Session_Repository();
		$session = $repo->find( $id );
		if ( null === $session || $session->is_expired() ) {
			return;
		}
		if ( in_array( $session->status, array( Status_Lifecycle::COMPLETED, Status_Lifecycle::COMPLETE_IN_PROGRESS ), true ) ) {
			if ( (int) $session->order_id !== (int) $order->get_id() ) {
				self::stamp_order( $order, $session );
				if ( ! self::order_is_paid( $order ) ) {
					self::abort_storefront_charge( $session->status );
				}
			}
			return;
		}
		if ( Status_Lifecycle::CANCELED === $session->status ) {
			// Stamp for correlation. Block unpaid charges; paid orders are left alone (no void).
			self::stamp_order( $order, $session );
			if ( ! self::order_is_paid( $order ) ) {
				self::abort_storefront_charge( Status_Lifecycle::CANCELED );
			}
			return;
		}
		if ( $session->order_id && (int) $session->order_id !== (int) $order->get_id() ) {
			return;
		}

		self::stamp_order( $order, $session );

		$same = $session->order_id && (int) $session->order_id === (int) $order->get_id();
		if ( self::order_is_paid( $order ) ) {
			$session->status   = Status_Lifecycle::COMPLETED;
			$session->order_id = $order->get_id();
			$session->messages = array();
			$repo->save_unless_locked( $session );
			return;
		}
		if ( $same && Status_Lifecycle::REQUIRES_ESCALATION === $session->status ) {
			return;
		}

		$session->status   = Status_Lifecycle::REQUIRES_ESCALATION;
		$session->order_id = $order->get_id();
		if ( ! $repo->save_unless_locked( $session ) ) {
			self::abort_storefront_charge( $session->status );
		}
	}

	/**
	 * Stop an unpaid storefront charge. Classic checkout catches this before payment.
	 *
	 * @param string|null $status Closed session status, when known.
	 * @throws \Exception Always.
	 */
	private static function abort_storefront_charge( ?string $status = null ): void {
		$message = self::closed_checkout_message( $status );
		$route   = '\Automattic\WooCommerce\StoreApi\Exceptions\RouteException';
		if ( class_exists( $route ) ) {
			$exception = new $route( 'museconnect_checkout_closed', $message, 409 );
		} else {
			$exception = new \Exception( $message ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- plain buyer-facing text.
		}
		throw $exception; // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- plain buyer-facing text.
	}

	/**
	 * Mark a storefront order as one that came through this checkout.
	 *
	 * @param WC_Order         $order   Order to tag.
	 * @param Checkout_Session $session Checkout the browser was handed.
	 */
	private static function stamp_order( WC_Order $order, Checkout_Session $session ): void {
		if ( 'ucp' === $order->get_created_via() && (string) $order->get_meta( Order_Meta::SESSION_ID ) === $session->id ) {
			return;
		}

		$order->set_created_via( 'ucp' );
		$order->update_meta_data( Order_Meta::SESSION_ID, $session->id );
		$order->update_meta_data( Order_Meta::AGENT, $session->agent );
		if ( 'pass' === $session->signature || 'fail' === $session->signature ) {
			$order->update_meta_data( Order_Meta::SIGNATURE, $session->signature );
		}
		$order->save();
		$order->add_order_note(
			sprintf(
				/* translators: 1: checkout session id, 2: UCP-Agent header value */
				__( 'UCP checkout %1$s for agent %2$s.', 'museconnect' ),
				$session->id,
				'' !== $session->agent ? $session->agent : 'unknown'
			)
		);
	}

	/**
	 * Notice shown when one or more lines could not be added.
	 *
	 * @param int $skipped How many lines were skipped.
	 */
	private static function skipped_notice( int $skipped ): string {
		return sprintf(
			/* translators: %d: number of items removed from the cart. */
			_n(
				'%d item in this checkout is no longer available and was removed.',
				'%d items in this checkout are no longer available and were removed.',
				$skipped,
				'museconnect'
			),
			$skipped
		);
	}

	/**
	 * Order linked from the session, when it still exists.
	 *
	 * @param Checkout_Session $session Session.
	 */
	private static function linked_order( Checkout_Session $session ): ?WC_Order {
		if ( ! $session->order_id || ! function_exists( 'wc_get_order' ) ) {
			return null;
		}
		$order = wc_get_order( $session->order_id );
		return $order instanceof WC_Order ? $order : null;
	}

	/**
	 * Whether WooCommerce already considers the order paid.
	 *
	 * @param WC_Order $order Order.
	 */
	private static function order_is_paid( WC_Order $order ): bool {
		return $order->is_paid() || $order->has_status( array( 'processing', 'completed' ) );
	}

	/**
	 * Page for a session that can no longer be checked out.
	 */
	private static function render_unavailable(): void {
		self::render_page(
			200,
			__( 'Checkout session expired', 'museconnect' ),
			__( 'This checkout session has expired or is no longer available.', 'museconnect' )
		);
	}

	/**
	 * Send a completed checkout to the order-received page.
	 *
	 * @param WC_Order|null $order Linked order, when it still exists.
	 */
	private static function redirect_completed( ?WC_Order $order ): void {
		if ( $order instanceof WC_Order ) {
			self::redirect_to( $order->get_checkout_order_received_url() );
		}
		self::render_page(
			200,
			__( 'Checkout complete', 'museconnect' ),
			__( 'This checkout is already complete.', 'museconnect' )
		);
	}

	/**
	 * Session id for this request.
	 *
	 * Null when the path is not /ucp-checkout. An empty string when it is, but the id is missing.
	 */
	private static function session_id_from_request(): ?string {
		$uri  = isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
		$path = wp_parse_url( $uri, PHP_URL_PATH );
		if ( ! is_string( $path ) || '' === $path ) {
			return null;
		}

		$home_path = wp_parse_url( home_url(), PHP_URL_PATH );
		$home_path = is_string( $home_path ) ? untrailingslashit( $home_path ) : '';
		$base      = $home_path . self::PATH;
		$path      = untrailingslashit( $path );

		if ( $path !== $base && ! str_starts_with( $path, $base . '/' ) ) {
			return null;
		}

		$rest = trim( substr( $path, strlen( $base ) ), '/' );
		return $rest;
	}

	/**
	 * Uppercase request method, defaulting to GET.
	 */
	private static function request_method(): string {
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';
		return '' !== $method ? $method : 'GET';
	}

	/**
	 * 302 to a local URL. A rejected target falls back to the shop, not wp-admin.
	 *
	 * @param string $url Absolute URL on this host.
	 */
	private static function redirect_to( string $url ): void {
		self::privacy_headers();
		$fallback = self::shop_url();
		add_filter(
			'wp_safe_redirect_fallback',
			static function () use ( $fallback ) {
				return $fallback;
			}
		);
		if ( ! headers_sent() ) {
			wp_safe_redirect( $url, 302 );
		}
		self::finish();
	}

	/**
	 * HTML page with no buyer details.
	 *
	 * @param int    $status  HTTP status.
	 * @param string $title   Page title.
	 * @param string $message Body text.
	 */
	private static function render_page( int $status, string $title, string $message ): void {
		self::privacy_headers();
		self::send_status( $status );
		$charset = sanitize_text_field( (string) get_option( 'blog_charset' ) );
		if ( '' === $charset ) {
			$charset = 'UTF-8';
		}
		self::send_header( 'Content-Type: text/html; charset=' . $charset );
		if ( 'HEAD' !== self::request_method() ) {
			printf(
				'<!DOCTYPE html><html lang="%6$s"><head><meta charset="%1$s"><meta name="viewport" content="width=device-width, initial-scale=1"><title>%2$s</title></head><body><main><h1>%2$s</h1><p>%3$s</p><p><a href="%4$s">%5$s</a></p></main></body></html>',
				esc_attr( $charset ),
				esc_html( $title ),
				esc_html( $message ),
				esc_url( self::shop_url() ),
				esc_html__( 'Return to the shop', 'museconnect' ),
				esc_attr( get_bloginfo( 'language' ) )
			);
		}
		self::finish();
	}

	/**
	 * End the request. Tests may keep the process alive by filtering this to false.
	 */
	private static function finish(): void {
		/**
		 * Whether the handoff controller should exit after sending its response.
		 *
		 * @since 0.1.1
		 *
		 * @param bool $exit Whether to exit. Default true.
		 */
		if ( (bool) apply_filters( 'museconnect_handoff_exit', true ) ) {
			exit;
		}
	}

	/**
	 * Cache and referrer headers for every handoff response.
	 */
	private static function privacy_headers(): void {
		if ( headers_sent() ) {
			return;
		}
		nocache_headers();
		header( 'Cache-Control: no-store' );
		header( 'Referrer-Policy: no-referrer' );
		header( 'X-Robots-Tag: noindex, nofollow' );
		header( 'X-Content-Type-Options: nosniff' );
	}

	/**
	 * Send an HTTP status when headers can still be modified.
	 *
	 * @param int $status Status code.
	 */
	private static function send_status( int $status ): void {
		if ( ! headers_sent() ) {
			status_header( $status );
		}
	}

	/**
	 * Send one response header when headers can still be modified.
	 *
	 * @param string $header Header line.
	 */
	private static function send_header( string $header ): void {
		if ( ! headers_sent() ) {
			header( $header );
		}
	}

	/**
	 * Store checkout, or the shop when checkout has no page.
	 */
	private static function checkout_url(): string {
		$url = function_exists( 'wc_get_checkout_url' ) ? (string) wc_get_checkout_url() : '';
		return '' !== $url ? $url : self::shop_url();
	}

	/**
	 * Shop page, or the site home when the shop page is missing.
	 */
	private static function shop_url(): string {
		$shop = function_exists( 'wc_get_page_permalink' ) ? (string) wc_get_page_permalink( 'shop' ) : '';
		return '' !== $shop ? $shop : home_url( '/' );
	}

	/**
	 * Move a held agent checkout back to incomplete so the agent can retry.
	 *
	 * @param Checkout_Session $session     Held session.
	 * @param WC_Order         $order       Linked order.
	 * @param bool             $cancel_order When true, cancel the order if it is still open.
	 * @return Checkout_Session|null Updated session, or null when nothing changed.
	 */
	public static function release_agent_checkout_hold( Checkout_Session $session, WC_Order $order, bool $cancel_order ): ?Checkout_Session {
		if ( Status_Lifecycle::REQUIRES_ESCALATION !== $session->status || ! $session->order_id ) {
			return null;
		}
		if ( (int) $session->order_id !== (int) $order->get_id() ) {
			return null;
		}
		if ( $cancel_order && ! $order->has_status( array( 'cancelled', 'failed', 'refunded', 'trash' ) ) && ! self::order_is_paid( $order ) ) {
			$order->update_status(
				'cancelled',
				__( 'The payment hold was released before payment completed.', 'museconnect' )
			);
		}
		$session->status   = Status_Lifecycle::INCOMPLETE;
		$session->order_id = null;
		$session->messages = array( Status_Lifecycle::payment_failed_message() );
		$repo              = new Session_Repository();
		if ( ! $repo->save_if_version( $session ) ) {
			return $repo->find( $session->id );
		}
		return $session;
	}
}
