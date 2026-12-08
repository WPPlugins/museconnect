<?php
/**
 * One rule for which shipping rate a checkout uses.
 *
 * Shared by the quote and the order so their shipping components match.
 *
 * @package MuseConnect
 */

namespace MuseConnect\Checkout;

use WC_Shipping_Rate;

defined( 'ABSPATH' ) || exit;

/**
 * Prefers free shipping, otherwise the first rate WooCommerce offers.
 */
final class Shipping_Rate_Chooser {

	/**
	 * Pick a rate from one package.
	 *
	 * @param array<string, mixed> $rates Package rates.
	 */
	public static function choose( array $rates ): ?WC_Shipping_Rate {
		$fallback = null;
		$pickup   = null;
		foreach ( $rates as $rate ) {
			if ( ! $rate instanceof WC_Shipping_Rate ) {
				continue;
			}
			if ( 'free_shipping' === $rate->get_method_id() ) {
				return $rate;
			}
			if ( 'local_pickup' === $rate->get_method_id() ) {
				if ( null === $pickup ) {
					$pickup = $rate;
				}
				continue;
			}
			if ( null === $fallback ) {
				$fallback = $rate;
			}
		}
		return $fallback ?? $pickup;
	}

	/**
	 * Record the chosen rate of every calculated package on the WC session.
	 *
	 * Call after calculate_totals(); call it again afterwards to apply the choice.
	 *
	 * @return bool True when the session selection changed.
	 */
	public static function select_in_session(): bool {
		if ( ! function_exists( 'WC' ) || ! WC()->session || ! WC()->shipping() ) {
			return false;
		}
		$current = (array) WC()->session->get( 'chosen_shipping_methods', array() );
		$chosen  = array();
		foreach ( WC()->shipping()->get_packages() as $key => $package ) {
			$rates = isset( $package['rates'] ) && is_array( $package['rates'] ) ? $package['rates'] : array();
			$rate  = self::choose( $rates );
			if ( $rate instanceof WC_Shipping_Rate ) {
				$chosen[ $key ] = $rate->get_id();
			}
		}
		if ( $chosen === $current ) {
			return false;
		}
		WC()->session->set( 'chosen_shipping_methods', $chosen );
		return true;
	}
}
