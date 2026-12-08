<?php
/**
 * Maps a WooCommerce order onto the UCP checkout order confirmation.
 *
 * @package MuseConnect
 */

namespace MuseConnect\Checkout;

use WC_Order;

defined( 'ABSPATH' ) || exit;

/**
 * Checkout order object: id, label, permalink_url.
 *
 * UCP v2026-08-25 checkout.order is types/order_confirmation.json.
 * That schema has no tracking or shipment field.
 */
final class Order_Mapper {

	/**
	 * Confirmation for a loaded order.
	 *
	 * @param WC_Order $order Paid or created order.
	 * @return array{id:string,label:string,permalink_url:string}
	 */
	public function to_confirmation( WC_Order $order ): array {
		return array(
			'id'            => (string) $order->get_id(),
			'label'         => (string) $order->get_order_number(),
			'permalink_url' => $order->get_checkout_order_received_url(),
		);
	}
}
