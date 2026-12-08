<?php
/**
 * Optional contract for bridges whose UCP handler declaration the merchant configures.
 *
 * @package MuseConnect
 */

namespace MuseConnect\Payments;

defined( 'ABSPATH' ) || exit;

/**
 * Lets the settings page and status check handle every bridge the same way.
 */
interface Configurable_Handler {

	/**
	 * Stable key for this bridge under the handlers setting.
	 *
	 * Unlike get_id(), it must not depend on the saved declaration.
	 */
	public function handler_key(): string;

	/**
	 * Short human name, e.g. "Stripe".
	 */
	public function handler_label(): string;

	/**
	 * Declaration fields that are still empty.
	 *
	 * @return string[]
	 */
	public function missing_handler_fields(): array;

	/**
	 * Why the gateway cannot be used (e.g. unsupported version), or an empty string.
	 */
	public function handler_warning(): string;
}
