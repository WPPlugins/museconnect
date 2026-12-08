<?php
/**
 * Converts a checkout session into a WooCommerce order.
 *
 * Confirmation mode and the zero-total gate live in the controller. This class
 * does not take payment and does not update the session row.
 *
 * @package MuseConnect
 */

namespace MuseConnect\Checkout;

use MuseConnect\Order_Meta;
use WC_Cart;
use WC_Customer;
use WC_Order;
use WC_Order_Item_Product;
use WC_Order_Item_Shipping;
use WC_Product;
use WC_Session_Handler;
use WC_Shipping_Rate;

defined( 'ABSPATH' ) || exit;

/**
 * Session to WC_Order. WooCommerce calculates tax and shipping.
 */
final class Checkout_To_Order {

	/**
	 * Build and save an order from the stored session.
	 *
	 * @param Checkout_Session $session Session to convert.
	 * @throws \RuntimeException When a new-order listener fails after the row exists.
	 * @throws \Throwable When a line cannot be converted. No order is left behind.
	 */
	public function convert( Checkout_Session $session ): WC_Order {
		$lines      = $this->resolve_lines( $session );
		$created_id = 0;
		$hook_done  = false;
		$recorder   = static function ( $order_id ) use ( &$created_id ) {
			$created_id = (int) $order_id;
		};
		$sentinel   = static function () use ( &$hook_done ) {
			$hook_done = true;
		};

		add_action( 'woocommerce_new_order', $recorder, 0 );
		add_action( 'woocommerce_new_order', $sentinel, PHP_INT_MAX );

		try {
			$order = $this->create_order( $session, $lines );
			// A listener can throw after the order row exists. WooCommerce
			// catches that and still returns the order. The sentinel runs
			// only when every listener returned.
			if ( $created_id > 0 && ! $hook_done ) {
				throw new \RuntimeException( 'Order could not be created.' );
			}
			return $order;
		} catch ( \Throwable $error ) {
			if ( $created_id > 0 ) {
				$this->delete_order( $created_id );
			}
			throw $error;
		} finally {
			remove_action( 'woocommerce_new_order', $recorder, 0 );
			remove_action( 'woocommerce_new_order', $sentinel, PHP_INT_MAX );
			$this->empty_cart();
		}
	}

	/**
	 * Load each session line. Missing products abort before an order exists.
	 *
	 * @param Checkout_Session $session Session.
	 * @return array<int, array{product: WC_Product, quantity: int, index: int}>
	 * @throws \RuntimeException When a catalog item cannot be loaded.
	 */
	private function resolve_lines( Checkout_Session $session ): array {
		$lines = array();
		foreach ( $session->line_items as $index => $line ) {
			$record  = is_array( $line ) ? $line : array();
			$nested  = is_array( $record['item'] ?? null ) ? $record['item'] : array();
			$id      = trim( (string) ( $nested['id'] ?? '' ) );
			$product = '' !== $id && ctype_digit( $id ) ? wc_get_product( (int) $id ) : false;
			if ( ! $product instanceof WC_Product ) {
				throw new \RuntimeException( 'Item is not available.' );
			}
			$lines[] = array(
				'product'  => $product,
				'quantity' => max( 1, (int) ( $record['quantity'] ?? 1 ) ),
				'index'    => (int) $index,
			);
		}

		if ( ! $lines ) {
			throw new \RuntimeException( 'Checkout has no line items.' );
		}

		return $lines;
	}

	/**
	 * Create the order, then let WooCommerce total it.
	 *
	 * @param Checkout_Session                                                  $session Session.
	 * @param array<int, array{product: WC_Product, quantity: int, index: int}> $lines   Resolved lines.
	 */
	private function create_order( Checkout_Session $session, array $lines ): WC_Order {
		$order = new WC_Order();
		$order->set_customer_id( 0 );
		$order->set_created_via( 'ucp' );
		$order->set_currency( '' !== $session->currency ? $session->currency : get_woocommerce_currency() );
		$order->set_prices_include_tax( 'yes' === get_option( 'woocommerce_prices_include_tax' ) );
		$this->apply_addresses( $order, $session );

		$priced = $this->price_cart( $order, $lines );

		foreach ( $lines as $line ) {
			$order->add_item( $this->product_item( $line['product'], $line['quantity'], $priced['lines'][ $line['index'] ] ?? null ) );
		}

		$this->attach_shipping( $order, $lines, $priced['packages'] );
		$order->calculate_totals();
		$order->set_customer_id( 0 );
		$order->update_meta_data( Order_Meta::SESSION_ID, $session->id );
		$order->update_meta_data( Order_Meta::AGENT, $session->agent );
		$order->update_meta_data( Order_Meta::PLUGIN_ORDER, '1' );
		$signature = \MuseConnect\Security\Signature_Verifier::verdict();
		if ( 'pass' !== $signature && 'fail' !== $signature ) {
			$signature = $session->signature;
		}
		if ( 'pass' === $signature || 'fail' === $signature ) {
			$order->update_meta_data( Order_Meta::SIGNATURE, $signature );
		}
		$order->save();
		$order->add_order_note( $this->note( $session ) );
		$order->set_customer_id( 0 );
		$order->save();

		return $order;
	}

	/**
	 * One order line. Identical products stay separate lines.
	 *
	 * Amounts come from the priced cart (the same math the quote used). The
	 * catalog price is only a fallback when the cart refused the line.
	 *
	 * @param WC_Product                                $product  Catalog product or variation.
	 * @param int                                       $quantity Quantity.
	 * @param array{subtotal: float, total: float}|null $amounts  Cart line amounts, excluding tax.
	 */
	private function product_item( WC_Product $product, int $quantity, ?array $amounts ): WC_Order_Item_Product {
		$item = new WC_Order_Item_Product();
		$item->set_product( $product );
		$item->set_quantity( $quantity );
		$item->set_name( $product->get_name() );

		if ( $product->is_type( 'variation' ) ) {
			$item->set_product_id( $product->get_parent_id() );
			$item->set_variation_id( $product->get_id() );
			$item->set_variation( $product->get_variation_attributes() );
		} else {
			$item->set_product_id( $product->get_id() );
			$item->set_variation_id( 0 );
		}

		if ( null === $amounts ) {
			$fallback = (float) wc_get_price_excluding_tax( $product, array( 'qty' => $quantity ) );
			$amounts  = array(
				'subtotal' => $fallback,
				'total'    => $fallback,
			);
		}
		$item->set_subtotal( (string) $amounts['subtotal'] );
		$item->set_total( (string) $amounts['total'] );

		return $item;
	}

	/**
	 * Billing from the buyer. Shipping only when fulfillment sent an address.
	 *
	 * @param WC_Order         $order   Order.
	 * @param Checkout_Session $session Session.
	 */
	private function apply_addresses( WC_Order $order, Checkout_Session $session ): void {
		$buyer   = Address_Normalizer::buyer( is_array( $session->buyer ) ? $session->buyer : null );
		$address = is_array( $buyer['address'] ) ? $buyer['address'] : Address_Normalizer::address( null );
		$ship    = Address_Normalizer::fulfillment_address( is_array( $session->fulfillment ) ? $session->fulfillment : null );

		// Agents usually send fulfillment.address only; Stripe still needs a billing line1.
		if ( '' === $address['street_address'] && is_array( $ship ) && '' !== $ship['street_address'] ) {
			$address = $ship;
		}

		$order->set_billing_first_name( $buyer['first_name'] );
		$order->set_billing_last_name( $buyer['last_name'] );
		$order->set_billing_email( sanitize_email( $buyer['email'] ) );
		$order->set_billing_phone( $buyer['phone_number'] );
		$order->set_billing_address_1( $address['street_address'] );
		$order->set_billing_address_2( $address['extended_address'] );
		$order->set_billing_city( $address['address_locality'] );
		$order->set_billing_state( $address['address_region'] );
		$order->set_billing_postcode( $address['postal_code'] );
		$order->set_billing_country( $address['address_country'] );

		if ( ! is_array( $ship ) ) {
			return;
		}

		$order->set_shipping_first_name( '' !== $ship['first_name'] ? $ship['first_name'] : $buyer['first_name'] );
		$order->set_shipping_last_name( '' !== $ship['last_name'] ? $ship['last_name'] : $buyer['last_name'] );
		$order->set_shipping_phone( '' !== $ship['phone_number'] ? $ship['phone_number'] : $buyer['phone_number'] );
		$order->set_shipping_address_1( $ship['street_address'] );
		$order->set_shipping_address_2( $ship['extended_address'] );
		$order->set_shipping_city( $ship['address_locality'] );
		$order->set_shipping_state( $ship['address_region'] );
		$order->set_shipping_postcode( $ship['postal_code'] );
		$order->set_shipping_country( $ship['address_country'] );
	}

	/**
	 * Price the lines in a scoped cart, the way the quote does.
	 *
	 * @param WC_Order                                                          $order Order with addresses already set.
	 * @param array<int, array{product: WC_Product, quantity: int, index: int}> $lines Lines.
	 * @return array{lines: array<int, array{subtotal: float, total: float}>, packages: array<int|string, mixed>}
	 */
	private function price_cart( WC_Order $order, array $lines ): array {
		$cart = $this->cart();
		$cart->empty_cart( true );
		WC()->session->set( 'chosen_shipping_methods', array() );
		$this->apply_customer_address( $order );

		foreach ( $lines as $line ) {
			$product = $line['product'];
			$qty     = $line['quantity'];
			$index   = $line['index'];
			if ( $product->is_type( 'variation' ) ) {
				$cart->add_to_cart(
					$product->get_parent_id(),
					$qty,
					$product->get_id(),
					$product->get_variation_attributes(),
					array( 'ucp_line' => $index )
				);
			} else {
				$cart->add_to_cart(
					$product->get_id(),
					$qty,
					0,
					array(),
					array( 'ucp_line' => $index )
				);
			}
		}//end foreach

		$cart->calculate_totals();
		if ( Shipping_Rate_Chooser::select_in_session() ) {
			$cart->calculate_totals();
		}

		$amounts = array();
		foreach ( $cart->get_cart() as $cart_item ) {
			if ( isset( $cart_item['ucp_line'] ) ) {
				$amounts[ (int) $cart_item['ucp_line'] ] = array(
					'subtotal' => (float) ( $cart_item['line_subtotal'] ?? 0 ),
					'total'    => (float) ( $cart_item['line_total'] ?? 0 ),
				);
			}
		}

		return array(
			'lines'    => $amounts,
			'packages' => WC()->shipping() ? WC()->shipping()->get_packages() : array(),
		);
	}

	/**
	 * Copy the shipping rate the quote used onto a physical order.
	 *
	 * @param WC_Order                                                          $order    Order.
	 * @param array<int, array{product: WC_Product, quantity: int, index: int}> $lines    Lines.
	 * @param array<int|string, mixed>                                          $packages Packages from the priced cart.
	 */
	private function attach_shipping( WC_Order $order, array $lines, array $packages ): void {
		$physical = false;
		foreach ( $lines as $line ) {
			if ( ! $line['product']->is_virtual() ) {
				$physical = true;
				break;
			}
		}
		if ( ! $physical ) {
			return;
		}

		foreach ( $packages as $package ) {
			$rates = isset( $package['rates'] ) && is_array( $package['rates'] ) ? $package['rates'] : array();
			$rate  = Shipping_Rate_Chooser::choose( $rates );
			if ( ! $rate instanceof WC_Shipping_Rate ) {
				continue;
			}
			$item = new WC_Order_Item_Shipping();
			$item->set_method_title( $rate->get_label() );
			$item->set_method_id( $rate->get_method_id() );
			$item->set_instance_id( $rate->get_instance_id() );
			$item->set_total( (string) $rate->get_cost() );
			$taxes = $rate->get_taxes();
			if ( is_array( $taxes ) ) {
				$item->set_taxes( array( 'total' => $taxes ) );
			}
			$order->add_item( $item );
		}
	}

	/**
	 * Point the shared customer at the order destination so zone matching works.
	 *
	 * @param WC_Order $order Order with addresses already set.
	 */
	private function apply_customer_address( WC_Order $order ): void {
		$customer = WC()->customer;
		if ( ! $customer instanceof WC_Customer ) {
			return;
		}

		$use_ship = '' !== $order->get_shipping_country() || '' !== $order->get_shipping_postcode() || '' !== $order->get_shipping_address_1();
		$source   = $use_ship ? 'shipping' : 'billing';

		Cart_Calculator::point_customer_at(
			$customer,
			array(
				'address_country'  => (string) $order->{"get_{$source}_country"}(),
				'address_region'   => (string) $order->{"get_{$source}_state"}(),
				'postal_code'      => (string) $order->{"get_{$source}_postcode"}(),
				'address_locality' => (string) $order->{"get_{$source}_city"}(),
				'street_address'   => (string) $order->{"get_{$source}_address_1"}(),
			)
		);
	}

	/**
	 * Cart, customer, and session for a request that has no shopper cookie.
	 */
	private function cart(): WC_Cart {
		if ( null === WC()->session ) {
			WC()->session = new WC_Session_Handler();
			WC()->session->init();
		}
		if ( null === WC()->customer ) {
			WC()->customer = new WC_Customer( 0, true );
		}
		if ( null === WC()->cart ) {
			wc_load_cart();
		}
		return WC()->cart;
	}

	/**
	 * Leave the shared cart empty for the shopper who called Complete.
	 */
	private function empty_cart(): void {
		if ( function_exists( 'WC' ) && WC()->cart ) {
			WC()->cart->empty_cart( true );
		}
	}

	/**
	 * Remove an order created before conversion failed.
	 *
	 * @param int $order_id Order id.
	 */
	private function delete_order( int $order_id ): void {
		$order = wc_get_order( $order_id );
		if ( $order instanceof WC_Order ) {
			$order->delete( true );
		}
	}

	/**
	 * Audit note. Contains the session id and the agent header.
	 *
	 * @param Checkout_Session $session Session.
	 */
	private function note( Checkout_Session $session ): string {
		return sprintf(
			/* translators: 1: checkout session id, 2: UCP-Agent header value */
			__( 'UCP checkout %1$s for agent %2$s.', 'museconnect' ),
			$session->id,
			'' !== $session->agent ? $session->agent : 'unknown'
		);
	}
}
