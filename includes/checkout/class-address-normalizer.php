<?php
/**
 * Normalizes UCP buyer, address, and fulfillment shapes.
 *
 * Reads the spec field names (buyer: first_name, last_name, email,
 * phone_number; postal address: street_address, address_locality, ...) and
 * the older aliases (buyer.name, buyer.phone, address_line_1, city,
 * fulfillment.address, buyer.address). Output always uses the spec names.
 *
 * @package MuseConnect
 */

namespace MuseConnect\Checkout;

defined( 'ABSPATH' ) || exit;

/**
 * Pure helpers. Stored session objects are never rewritten with these.
 */
final class Address_Normalizer {

	/**
	 * Spec-named postal address keys, in output order.
	 */
	private const ADDRESS_KEYS = array(
		'first_name',
		'last_name',
		'phone_number',
		'street_address',
		'extended_address',
		'address_locality',
		'address_region',
		'postal_code',
		'address_country',
	);

	/**
	 * Normalized buyer: first_name, last_name, email, phone_number, address.
	 *
	 * `address` is a normalized address or null.
	 *
	 * @param array<string, mixed>|null $buyer Buyer object as sent.
	 * @return array{first_name: string, last_name: string, email: string, phone_number: string, address: array<string, string>|null}
	 */
	public static function buyer( ?array $buyer ): array {
		$buyer = is_array( $buyer ) ? $buyer : array();
		$first = self::text( $buyer['first_name'] ?? '' );
		$last  = self::text( $buyer['last_name'] ?? '' );
		if ( '' === $first && '' === $last ) {
			list( $first, $last ) = self::split_name( $buyer['name'] ?? '' );
		}
		$phone = self::text( $buyer['phone_number'] ?? '' );
		if ( '' === $phone ) {
			$phone = self::text( $buyer['phone'] ?? '' );
		}

		$address = is_array( $buyer['address'] ?? null ) ? self::address( $buyer['address'] ) : null;

		return array(
			'first_name'   => $first,
			'last_name'    => $last,
			'email'        => self::email( $buyer['email'] ?? null ),
			'phone_number' => $phone,
			'address'      => ( null !== $address && self::has_address( $address ) ) ? $address : null,
		);
	}

	/**
	 * Trimmed email, or '' when absent or not a valid address.
	 *
	 * @param mixed $value Email as sent.
	 */
	private static function email( $value ): string {
		if ( ! is_scalar( $value ) ) {
			return '';
		}
		$email = trim( (string) $value );
		return false !== is_email( $email ) ? $email : '';
	}

	/**
	 * Normalized postal address with every key present as a string.
	 *
	 * Idempotent: spec-named input passes through unchanged.
	 *
	 * @param array<string, mixed>|null $address Address as sent.
	 * @return array<string, string>
	 */
	public static function address( ?array $address ): array {
		$address = is_array( $address ) ? $address : array();
		$out     = array();
		foreach ( self::ADDRESS_KEYS as $key ) {
			$out[ $key ] = self::text( $address[ $key ] ?? '' );
		}

		if ( '' === $out['first_name'] && '' === $out['last_name'] ) {
			$name_source = $address['name'] ?? '';
			if ( ! is_scalar( $name_source ) || '' === trim( (string) $name_source ) ) {
				$name_source = $address['recipient'] ?? '';
			}
			list( $out['first_name'], $out['last_name'] ) = self::split_name( $name_source );
		}
		self::alias( $out, 'phone_number', $address, 'phone' );
		self::alias( $out, 'street_address', $address, 'address_line_1' );
		self::alias( $out, 'extended_address', $address, 'address_line_2' );
		self::alias( $out, 'address_locality', $address, 'city' );
		self::alias( $out, 'address_region', $address, 'state' );
		self::alias( $out, 'postal_code', $address, 'postcode' );
		self::alias( $out, 'address_country', $address, 'country' );

		$out['address_country'] = self::country( $out['address_country'] );

		return $out;
	}

	/**
	 * Whether any address field carries data.
	 *
	 * @param array<string, mixed>|null $address Normalized or raw address.
	 */
	public static function has_address( ?array $address ): bool {
		if ( ! is_array( $address ) ) {
			return false;
		}
		foreach ( self::address( $address ) as $value ) {
			if ( '' !== $value ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Shipping destination from fulfillment, normalized, or null.
	 *
	 * Spec shape: methods[].destinations[]. A shipping method's
	 * selected_destination_id wins; otherwise the first shipping destination
	 * (a missing type counts as shipping_address). Pickup methods and business
	 * locations are not buyer addresses. Legacy shape: fulfillment.address.
	 *
	 * @param array<string, mixed>|null $fulfillment Fulfillment object as sent.
	 * @return array<string, string>|null
	 */
	public static function fulfillment_address( ?array $fulfillment ): ?array {
		if ( ! is_array( $fulfillment ) ) {
			return null;
		}

		$methods = is_array( $fulfillment['methods'] ?? null ) ? $fulfillment['methods'] : array();
		foreach ( $methods as $method ) {
			if ( ! is_array( $method ) || 'shipping' !== ( $method['type'] ?? 'shipping' ) ) {
				continue;
			}
			$destinations = is_array( $method['destinations'] ?? null ) ? $method['destinations'] : array();
			$selected     = is_scalar( $method['selected_destination_id'] ?? null ) ? (string) $method['selected_destination_id'] : '';
			$first        = null;
			foreach ( $destinations as $destination ) {
				if ( ! is_array( $destination ) || 'shipping_address' !== ( $destination['type'] ?? 'shipping_address' ) ) {
					continue;
				}
				$address = self::address( $destination );
				if ( ! self::has_address( $address ) ) {
					continue;
				}
				if ( '' !== $selected && (string) ( $destination['id'] ?? '' ) === $selected ) {
					return $address;
				}
				if ( null === $first ) {
					$first = $address;
				}
			}
			if ( null !== $first && '' === $selected ) {
				return $first;
			}
		}//end foreach

		if ( is_array( $fulfillment['address'] ?? null ) ) {
			$address = self::address( $fulfillment['address'] );
			return self::has_address( $address ) ? $address : null;
		}
		return null;
	}

	/**
	 * JSONPath of the first shipping method whose selected_destination_id matches none of its
	 * shipping destinations, or null when every selection resolves (or none is made).
	 *
	 * @param array<string, mixed>|null $fulfillment Fulfillment object as sent.
	 */
	public static function unmatched_selection( ?array $fulfillment ): ?string {
		$methods = is_array( $fulfillment ) && is_array( $fulfillment['methods'] ?? null ) ? $fulfillment['methods'] : array();
		foreach ( $methods as $index => $method ) {
			if ( ! is_array( $method ) || 'shipping' !== ( $method['type'] ?? 'shipping' ) ) {
				continue;
			}
			$selected = is_scalar( $method['selected_destination_id'] ?? null ) ? (string) $method['selected_destination_id'] : '';
			if ( '' === $selected ) {
				continue;
			}
			$found = false;
			foreach ( is_array( $method['destinations'] ?? null ) ? $method['destinations'] : array() as $destination ) {
				if ( is_array( $destination ) && 'shipping_address' === ( $destination['type'] ?? 'shipping_address' ) && (string) ( $destination['id'] ?? '' ) === $selected ) {
					$found = true;
					break;
				}
			}
			if ( ! $found ) {
				return '$.fulfillment.methods[' . ( is_int( $index ) ? $index : 0 ) . '].selected_destination_id';
			}
		}
		return null;
	}

	/**
	 * Address used for tax and shipping: fulfillment, then buyer address.
	 *
	 * @param array<string, mixed>|null $fulfillment Fulfillment object as sent.
	 * @param array<string, mixed>|null $buyer       Buyer object as sent.
	 * @return array<string, string>|null
	 */
	public static function destination( ?array $fulfillment, ?array $buyer ): ?array {
		$ship = self::fulfillment_address( $fulfillment );
		if ( null !== $ship ) {
			return $ship;
		}
		return self::buyer( $buyer )['address'];
	}

	/**
	 * Fill an empty normalized field from a legacy key.
	 *
	 * @param array<string, string> $out    Normalized address.
	 * @param string                $key    Spec key.
	 * @param array<string, mixed>  $source Input.
	 * @param string                $legacy Legacy key.
	 */
	private static function alias( array &$out, string $key, array $source, string $legacy ): void {
		if ( '' === $out[ $key ] ) {
			$out[ $key ] = self::text( $source[ $legacy ] ?? '' );
		}
	}

	/**
	 * Sanitized scalar text; non-scalars become an empty string.
	 *
	 * @param mixed $value Raw value.
	 */
	private static function text( $value ): string {
		return is_scalar( $value ) ? trim( sanitize_text_field( (string) $value ) ) : '';
	}

	/**
	 * Split a full name into first and rest.
	 *
	 * @param mixed $name Full name.
	 * @return array{0: string, 1: string}
	 */
	private static function split_name( $name ): array {
		$parts = preg_split( '/\s+/', self::text( $name ), 2 );
		return array(
			(string) ( $parts[0] ?? '' ),
			(string) ( $parts[1] ?? '' ),
		);
	}

	/**
	 * ISO alpha-2 where it can be resolved; the input otherwise.
	 *
	 * Accepts alpha-2 or a full country name. An alpha-3 code is uppercased
	 * and left as sent because WooCommerce has no alpha-3 table.
	 *
	 * @param string $country Country as sent.
	 */
	private static function country( string $country ): string {
		if ( '' === $country ) {
			return '';
		}
		if ( 2 === strlen( $country ) ) {
			$upper = strtoupper( $country );
			return 'UK' === $upper ? 'GB' : $upper;
		}
		if ( 3 === strlen( $country ) ) {
			$alpha3 = strtoupper( $country );
			$map    = array(
				'USA' => 'US',
				'FRA' => 'FR',
				'GBR' => 'GB',
			);
			if ( isset( $map[ $alpha3 ] ) ) {
				return $map[ $alpha3 ];
			}
		}
		$countries = function_exists( 'WC' ) && WC()->countries ? WC()->countries->get_countries() : array();
		foreach ( $countries as $code => $name ) {
			if ( 0 === strcasecmp( (string) $name, $country ) || 0 === strcasecmp( trim( (string) preg_replace( '/\s*\([^)]*\)\s*$/', '', (string) $name ) ), $country ) ) {
				return (string) $code;
			}
		}
		return $country;
	}
}
