<?php
/**
 * Prices a checkout from a scoped WooCommerce cart.
 *
 * @package MuseConnect
 */

namespace MuseConnect\Checkout;

use MuseConnect\Money;
use WC_Cart;
use WC_Customer;
use WC_Product;
use WC_Session_Handler;

defined( 'ABSPATH' ) || exit;

/**
 * Headless WC_Cart totals. Does not create a WC_Order.
 */
final class Cart_Calculator {

	/**
	 * UCP totals and per-line totals from WooCommerce cart math.
	 *
	 * `failed` lists request indexes WooCommerce refused to add (stock, sold
	 * individually, or not purchasable). Those lines must not be treated as priced.
	 *
	 * @param array<int, array{product: WC_Product, quantity: int, index: int}> $lines   Purchasable lines only.
	 * @param array<string, mixed>|null                                         $address Destination, when the buyer sent one.
	 * @return array{totals: array<int, array{type: string, amount: int}>, lines: array<int, array<int, array{type: string, amount: int}>>, failed: array<int, int>, shipping_unavailable: bool}
	 */
	public function quote( array $lines, ?array $address ): array {
		$currency = get_woocommerce_currency();
		$cart     = $this->cart();
		$failed   = array();

		$cart->empty_cart( true );
		if ( WC()->session ) {
			WC()->session->set( 'chosen_shipping_methods', array() );
		}
		$this->apply_address( $address );

		foreach ( $lines as $line ) {
			$product = $line['product'];
			$qty     = max( 1, (int) $line['quantity'] );
			$index   = (int) $line['index'];
			if ( $product->is_sold_individually() && (int) $line['quantity'] > 1 ) {
				$failed[] = $index;
				continue;
			}
			$added = $product->is_type( 'variation' )
				? $cart->add_to_cart(
					$product->get_parent_id(),
					$qty,
					$product->get_id(),
					$product->get_variation_attributes(),
					array( 'ucp_line' => $index )
				)
				: $cart->add_to_cart(
					$product->get_id(),
					$qty,
					0,
					array(),
					array( 'ucp_line' => $index )
				);
			if ( ! $added ) {
				$failed[] = $index;
			}
		}//end foreach

		$pick_rate = static function ( $chosen_method, $rates ) {
			$chosen = Shipping_Rate_Chooser::choose( is_array( $rates ) ? $rates : array() );
			return $chosen instanceof \WC_Shipping_Rate ? $chosen->get_id() : $chosen_method;
		};
		add_filter( 'woocommerce_shipping_chosen_method', $pick_rate, 100, 2 );
		$cart->calculate_totals();
		if ( Shipping_Rate_Chooser::select_in_session() ) {
			$cart->calculate_totals();
		}
		remove_filter( 'woocommerce_shipping_chosen_method', $pick_rate, 100 );
		$raw                  = $cart->get_totals();
		$by_line              = $this->line_totals( $cart, $currency );
		$shipping_unavailable = $this->shipping_unavailable( $cart );
		$cart->empty_cart( true );
		if ( WC()->session ) {
			WC()->session->set( 'chosen_shipping_methods', array() );
		}

		$result = array(
			'totals'               => $this->map_totals( is_array( $raw ) ? $raw : array(), $currency ),
			'lines'                => $by_line,
			'failed'               => $failed,
			'shipping_unavailable' => $shipping_unavailable,
		);

		/**
		 * Filters the cart quote before the checkout controller evaluates status.
		 *
		 * @since 0.1.0
		 *
		 * @param array{totals: array, lines: array, failed: array, shipping_unavailable: bool} $result  Quote from Cart_Calculator.
		 * @param array                                               $lines   Purchasable lines passed to quote().
		 * @param array<string, mixed>|null                           $address Destination address, if any.
		 */
		return apply_filters( 'museconnect_cart_quote', $result, $lines, $address );
	}

	/**
	 * True when the cart needs shipping but WooCommerce offers no choosable rate
	 * for the current destination (including the "rest of world" zone when it has methods).
	 * Virtual carts and stores with shipping disabled never flag unavailable.
	 *
	 * @param WC_Cart $cart Cart after calculate_totals().
	 */
	private function shipping_unavailable( WC_Cart $cart ): bool {
		if ( ! function_exists( 'wc_shipping_enabled' ) || ! wc_shipping_enabled() ) {
			return false;
		}
		if ( ! $cart->needs_shipping() ) {
			return false;
		}
		if ( ! function_exists( 'WC' ) || ! WC()->shipping() ) {
			return true;
		}

		$packages = WC()->shipping()->get_packages();
		if ( array() === $packages ) {
			return true;
		}

		foreach ( $packages as $package ) {
			$rates = isset( $package['rates'] ) && is_array( $package['rates'] ) ? $package['rates'] : array();
			if ( null === Shipping_Rate_Chooser::choose( $rates ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Cart, customer, and session for a request that has no shopper cookie.
	 */
	private function cart(): WC_Cart {
		if ( null === WC()->session ) {
			WC()->session = new WC_Session_Handler();
			WC()->session->init();
		}
		WC()->customer = new WC_Customer( 0, true );
		if ( null === WC()->cart ) {
			wc_load_cart();
		}
		return WC()->cart;
	}

	/**
	 * Point WooCommerce tax and shipping at the checkout address.
	 *
	 * @param array<string, mixed>|null $address UCP address, spec or legacy field names.
	 */
	private function apply_address( ?array $address ): void {
		if ( WC()->customer instanceof WC_Customer ) {
			self::point_customer_at( WC()->customer, $address );
		}
	}

	/**
	 * Set billing and shipping location on a customer. Shared by the quote and the order so both
	 * price the same location. A missing or country-less address falls back to the store's default
	 * customer location (WooCommerce's own default), never to whatever the shared customer held.
	 *
	 * @param WC_Customer               $customer Customer used for tax and shipping.
	 * @param array<string, mixed>|null $address  UCP address, spec or legacy field names.
	 */
	public static function point_customer_at( WC_Customer $customer, ?array $address ): void {
		$address  = Address_Normalizer::address( $address );
		$country  = $address['address_country'];
		$state    = $address['address_region'];
		$postcode = $address['postal_code'];
		$city     = $address['address_locality'];
		$line1    = $address['street_address'];

		if ( '' === $country ) {
			$default = function_exists( 'wc_get_customer_default_location' ) ? wc_get_customer_default_location() : array();
			$country = (string) ( $default['country'] ?? '' );
			$state   = '' !== $state ? $state : (string) ( $default['state'] ?? '' );
		}

		foreach ( array( 'billing', 'shipping' ) as $type ) {
			$customer->{"set_{$type}_country"}( $country );
			$customer->{"set_{$type}_state"}( $state );
			$customer->{"set_{$type}_postcode"}( $postcode );
			$customer->{"set_{$type}_city"}( $city );
			$customer->{"set_{$type}_address_1"}( $line1 );
		}
	}

	/**
	 * Map WC_Cart totals onto the UCP totals contract.
	 *
	 * @param array<string, mixed> $raw      Cart get_totals().
	 * @param string               $currency Store currency.
	 * @return array<int, array{type: string, amount: int}>
	 */
	private function map_totals( array $raw, string $currency ): array {
		$entries = array(
			array(
				'type'   => 'subtotal',
				'amount' => Money::to_minor( $raw['subtotal'] ?? 0, $currency ),
			),
		);

		$this->push_signed( $entries, 'discount', $raw['discount_total'] ?? 0, $currency, true );
		$this->push_signed( $entries, 'fulfillment', $raw['shipping_total'] ?? 0, $currency, false );
		$this->push_signed( $entries, 'tax', $raw['total_tax'] ?? 0, $currency, false );
		$this->push_fee( $entries, $raw['fee_total'] ?? 0, $currency );

		$entries[] = array(
			'type'   => 'total',
			'amount' => Money::to_minor( $raw['total'] ?? 0, $currency ),
		);

		return $entries;
	}

	/**
	 * Per-line totals keyed by the request index stored in ucp_line.
	 *
	 * @param WC_Cart $cart     Priced cart.
	 * @param string  $currency Store currency.
	 * @return array<int, array<int, array{type: string, amount: int}>>
	 */
	private function line_totals( WC_Cart $cart, string $currency ): array {
		$by_line = array();
		foreach ( $cart->get_cart() as $cart_item ) {
			if ( ! isset( $cart_item['ucp_line'] ) ) {
				continue;
			}
			$subtotal = Money::to_minor( $cart_item['line_subtotal'] ?? 0, $currency );
			$net      = Money::to_minor( $cart_item['line_total'] ?? 0, $currency );
			$tax      = Money::to_minor( $cart_item['line_tax'] ?? 0, $currency );
			$entries  = array(
				array(
					'type'   => 'subtotal',
					'amount' => $subtotal,
				),
			);
			if ( $subtotal > $net ) {
				$entries[] = array(
					'type'   => 'items_discount',
					'amount' => $net - $subtotal,
				);
			}
			if ( $tax > 0 ) {
				$entries[] = array(
					'type'   => 'tax',
					'amount' => $tax,
				);
			}
			$entries[]                               = array(
				'type'   => 'total',
				'amount' => $net + $tax,
			);
			$by_line[ (int) $cart_item['ucp_line'] ] = $entries;
		}//end foreach
		return $by_line;
	}

	/**
	 * A positive fee stays a fee. A negative WooCommerce fee is a discount.
	 *
	 * @param array<int, array{type: string, amount: int}> $entries  Totals collected so far.
	 * @param mixed                                        $amount   Major-unit fee total.
	 * @param string                                       $currency Store currency.
	 */
	private function push_fee( array &$entries, $amount, string $currency ): void {
		$minor = Money::to_minor( $amount, $currency );
		if ( $minor > 0 ) {
			$entries[] = array(
				'type'   => 'fee',
				'amount' => $minor,
			);
			return;
		}
		if ( $minor < 0 ) {
			$entries[] = array(
				'type'   => 'discount',
				'amount' => $minor,
			);
		}
	}

	/**
	 * Append a totals entry when the amount is non-zero.
	 *
	 * @param array<int, array{type: string, amount: int}> $entries  Totals collected so far.
	 * @param string                                       $type     UCP total type.
	 * @param mixed                                        $amount   Major-unit cart amount.
	 * @param string                                       $currency Store currency.
	 * @param bool                                         $negative True for subtractive types.
	 */
	private function push_signed( array &$entries, string $type, $amount, string $currency, bool $negative ): void {
		$minor = Money::to_minor( $amount, $currency );
		if ( 0 === $minor ) {
			return;
		}
		$entries[] = array(
			'type'   => $type,
			'amount' => $negative ? -1 * abs( $minor ) : abs( $minor ),
		);
	}
}
