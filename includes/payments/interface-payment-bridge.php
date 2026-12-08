<?php
/**
 * Contract between checkout and a store's existing WooCommerce payment gateway.
 *
 * @package MuseConnect
 */

namespace MuseConnect\Payments;

use WC_Order;

defined( 'ABSPATH' ) || exit;

/**
 * A bridge charges an already-created pending order through an existing,
 * already-configured gateway. Implementations must never handle raw card data.
 */
interface Payment_Bridge {

	/**
	 * Bridge identifier, e.g. "stripe".
	 */
	public function get_id(): string;

	/**
	 * WooCommerce gateway id this bridge drives, e.g. "stripe".
	 */
	public function get_gateway_id(): string;

	/**
	 * Whether the gateway is installed, enabled and configured.
	 */
	public function is_available(): bool;

	/**
	 * Manifest payment-handler entry advertised under payment_handlers.
	 *
	 * @return array<string,mixed>
	 */
	public function describe_handler(): array;

	/**
	 * Whether the opaque instrument can be charged by this bridge.
	 *
	 * @param array<string,mixed> $instrument Instrument from payment.instruments[].
	 */
	public function supports_instrument( array $instrument ): bool;

	/**
	 * Charge the pending order.
	 *
	 * @param WC_Order            $order       Pending order to pay.
	 * @param array<string,mixed> $instrument  Opaque instrument.
	 * @param string              $attempt_key Stable key for this charge attempt.
	 */
	public function charge( WC_Order $order, array $instrument, string $attempt_key ): Charge_Result;
}
