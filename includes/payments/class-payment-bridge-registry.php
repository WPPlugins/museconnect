<?php
/**
 * Registry of payment bridges; resolves the one matching the configured gateway.
 *
 * @package MuseConnect
 */

namespace MuseConnect\Payments;

use MuseConnect\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Holds registered bridges and exposes only the active one.
 */
class Payment_Bridge_Registry {

	/**
	 * Registered bridges keyed by bridge id.
	 *
	 * @var array<string,Payment_Bridge>
	 */
	private array $bridges = array();

	/**
	 * Whether the museconnect_payment_bridges filter already ran.
	 *
	 * @var bool
	 */
	private bool $loaded = false;

	/**
	 * Register a bridge. A later registration with the same id replaces the earlier one.
	 *
	 * @param Payment_Bridge $bridge Bridge to register.
	 */
	public function register( Payment_Bridge $bridge ): void {
		$this->bridges[ $bridge->get_id() ] = $bridge;
	}

	/**
	 * The bridge for the configured gateway, or null when none is configured,
	 * none matches, or the gateway is not available.
	 */
	public function active(): ?Payment_Bridge {
		$gateway_id = Settings::get( 'payment_gateway' );
		if ( ! is_string( $gateway_id ) || '' === $gateway_id ) {
			return null;
		}

		foreach ( $this->all() as $bridge ) {
			if ( $bridge->get_gateway_id() === $gateway_id && self::is_valid_handler_key( $bridge->get_id() ) && $bridge->is_available() ) {
				return $bridge;
			}
		}
		return null;
	}

	/**
	 * Every registered bridge (built-in plus filter-supplied).
	 *
	 * @return Payment_Bridge[]
	 */
	public function bridges(): array {
		return $this->all();
	}

	/**
	 * Manifest payment_handlers entries (handler name => list of declarations).
	 * Empty when no bridge is active or the store is not in autonomous mode (nothing can be charged
	 * in-band then), so the manifest emits {}.
	 *
	 * @param array<string,mixed> $handlers Handlers already supplied by the filter chain.
	 * @return array<string,mixed>
	 */
	public function handlers( $handlers = array() ): array {
		$handlers = is_array( $handlers ) ? $handlers : array();
		$bridge   = Settings::is_autonomous() ? $this->active() : null;
		if ( null === $bridge ) {
			return $handlers;
		}

		$handlers[ $bridge->get_id() ] = array( $bridge->describe_handler() );
		return $handlers;
	}

	/**
	 * Whether a manifest handler key is reverse-domain-name shaped (e.g. com.example.pay).
	 *
	 * @param string $key Handler key.
	 */
	public static function is_valid_handler_key( string $key ): bool {
		return strlen( $key ) <= 255
			&& 1 === preg_match( '/\A[a-z0-9](?:[a-z0-9-]*[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9_-]*[a-z0-9])?)+\z/iD', $key );
	}

	/**
	 * Built-in plus filter-supplied bridges.
	 *
	 * @return Payment_Bridge[]
	 */
	private function all(): array {
		if ( ! $this->loaded ) {
			$this->loaded = true;

			/**
			 * Filters the payment bridges available to the registry.
			 *
			 * @since 0.1.0
			 *
			 * @param Payment_Bridge[] $bridges Bridges to register.
			 */
			$extra = apply_filters( 'museconnect_payment_bridges', array() );
			if ( $extra instanceof Payment_Bridge ) {
				$this->register( $extra );
			} else {
				foreach ( (array) $extra as $bridge ) {
					if ( $bridge instanceof Payment_Bridge ) {
						$this->register( $bridge );
					}
				}
			}
		}//end if
		return array_values( $this->bridges );
	}
}
