<?php
/**
 * Order meta keys this plugin writes.
 *
 * @package MuseConnect
 */

namespace MuseConnect;

defined( 'ABSPATH' ) || exit;

/**
 * Names only. Values are read and written through WC_Order.
 */
final class Order_Meta {

	public const SESSION_ID       = '_museconnect_session_id';
	public const AGENT            = '_museconnect_agent';
	public const SIGNATURE        = '_museconnect_signature';
	public const PLUGIN_ORDER     = '_museconnect_plugin_order';
	public const PAYMENT_BRIDGE   = '_museconnect_payment_bridge';
	public const CHARGE_OUTCOME   = '_museconnect_charge_outcome';
	public const CHARGE_REFERENCE = '_museconnect_charge_reference';
}
