<?php
/**
 * Reduces a request `payment` object to allowlisted fields and flags raw card data.
 *
 * @package MuseConnect
 */

namespace MuseConnect\Payments;

defined( 'ABSPATH' ) || exit;

/**
 * Stored form keeps, per instrument, id/handler_id/type (all required), selected, a display-safe
 * subset and an opaque credential {type, token}. billing_address is intentionally dropped: the
 * order's billing address comes from the buyer object, not from the instrument. The public form
 * (for responses) drops the credential.
 */
final class Instrument_Sanitizer {

	/**
	 * Normalised (lowercase, no - _ or space) key names that indicate raw card data.
	 */
	private const CARD_KEYS = array(
		'number',
		'cardnumber',
		'cardnum',
		'creditcardnumber',
		'creditcardnum',
		'creditcard',
		'accountnumber',
		'primaryaccountnumber',
		'ccnumber',
		'ccnum',
		'cardno',
		'pan',
		'cvc',
		'cvc2',
		'cvv',
		'cvv2',
		'cvn',
		'csc',
		'cid',
		'ccv',
		'cvvcode',
		'cvccode',
		'cardcvv',
		'cardcvc',
		'cardcvv2',
		'cardcvc2',
		'cccvv',
		'cccvc',
		'securitycode',
		'securitynumber',
		'cardcode',
		'cardsecuritycode',
		'verificationvalue',
		'exp',
		'ccexp',
		'ccexpmonth',
		'ccexpyear',
		'expiry',
		'expiration',
		'expmonth',
		'expyear',
		'expirymonth',
		'expiryyear',
		'expirationmonth',
		'expirationyear',
		'expdate',
		'expirydate',
		'expirationdate',
		'cardexpiry',
		'cardexpiration',
		'cardexpmonth',
		'cardexpyear',
	);

	/**
	 * Normalised key fragments that mark raw card data anywhere inside a key name.
	 */
	private const CARD_KEY_FRAGMENTS = array(
		'cvv',
		'cvc',
		'cvn',
		'securitycode',
		'securitynumber',
		'verificationvalue',
		'verificationcode',
		'cardnumber',
		'cardnum',
		'creditcard',
		'ccnum',
		'accountnumber',
		'primaryaccount',
		'cardno',
		'cardcode',
		'validthru',
		'validthrough',
		'validuntil',
		'expiry',
		'expiration',
		'expires',
		'expdate',
		'expmonth',
		'expyear',
		'ccexp',
		'cardexp',
	);

	private const DISPLAY_KEYS = array(
		'brand',
		'last_digits',
		'expiry_month',
		'expiry_year',
		'description',
		'card_art',
		'rich_text_description',
	);

	private const MAX_INSTRUMENTS = 10;

	/**
	 * Sanitize a payment object into its stored form.
	 *
	 * The reason is '' (ok, or nothing supplied), 'card' (raw card data; valid=false) or 'unusable'
	 * (a non-empty payment yielded no spec-valid instrument; valid=false, payment=null).
	 *
	 * The `dropped` key (int) is present only when instruments were discarded as invalid or over the cap.
	 *
	 * @param array<string, mixed>|null $payment Raw payment object from the request.
	 *
	 * @return array{payment: array<string, mixed>|null, valid: bool, reason: string, dropped?: int}
	 */
	public static function sanitize( ?array $payment ): array {
		if ( null === $payment || array() === $payment ) {
			return array(
				'payment' => null,
				'valid'   => true,
				'reason'  => '',
			);
		}

		if ( self::payment_looks_like_card( $payment ) ) {
			return array(
				'payment' => null,
				'valid'   => false,
				'reason'  => 'card',
			);
		}

		$instruments = array();
		$dropped     = 0;
		$raw         = $payment['instruments'] ?? null;
		if ( is_array( $raw ) ) {
			$raw = array_values( $raw );
			foreach ( array_slice( $raw, 0, self::MAX_INSTRUMENTS ) as $item ) {
				$entry = is_array( $item ) ? self::clean_instrument( $item ) : null;
				if ( null !== $entry ) {
					$instruments[] = $entry;
				} else {
					++$dropped;
				}
			}
			$dropped += max( 0, count( $raw ) - self::MAX_INSTRUMENTS );
		}

		$result = array(
			'payment' => $instruments ? array( 'instruments' => $instruments ) : null,
			'valid'   => (bool) $instruments,
			'reason'  => $instruments ? '' : 'unusable',
		);
		if ( $dropped > 0 ) {
			$result['dropped'] = $dropped;
		}

		return $result;
	}

	/**
	 * Echo-safe form of a stored payment: no credential, always id, handler_id and type.
	 *
	 * @param array<string, mixed>|null $stored Stored payment.
	 * @return array<string, mixed>|null
	 */
	public static function public_view( ?array $stored ): ?array {
		if ( ! is_array( $stored ) || empty( $stored['instruments'] ) || ! is_array( $stored['instruments'] ) ) {
			return null;
		}

		$instruments = array();
		foreach ( $stored['instruments'] as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			unset( $item['credential'] );
			if ( ! isset( $item['id'], $item['handler_id'], $item['type'] ) ) {
				continue;
			}
			$instruments[] = $item;
		}

		return $instruments ? array( 'instruments' => $instruments ) : null;
	}

	/**
	 * Whether a value resembles raw card data. With the default $instrument_context = false this
	 * is strict with NO exemptions: use it for buyer, fulfillment and any non-instrument input.
	 *
	 * With $instrument_context = true, $value must be ONE payment instrument; key names inside its
	 * `display` subtree (expiry_month, expiry_year) are not treated as card keys, but display
	 * values and `credential.token` are still scanned.
	 *
	 * @param mixed $value              Value to scan.
	 * @param bool  $instrument_context Whether $value is one payment instrument.
	 */
	public static function looks_like_card( $value, bool $instrument_context = false ): bool {
		return self::scan( $value, $instrument_context, false );
	}

	/**
	 * Scan a whole payment object: strict everywhere except `display` key names inside
	 * payment.instruments[].
	 *
	 * @param array<string, mixed> $payment Raw payment object.
	 */
	public static function payment_looks_like_card( array $payment ): bool {
		foreach ( $payment as $key => $child ) {
			if ( 'instruments' === $key && is_array( $child ) ) {
				foreach ( $child as $item ) {
					if ( self::looks_like_card( $item, true ) ) {
						return true;
					}
				}
				continue;
			}
			if ( self::looks_like_card( array( $key => $child ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * One spec-valid instrument, or null when id, handler_id or type is missing/invalid, or a
	 * supplied credential is not a valid {type, token}.
	 *
	 * @param array<string, mixed> $item Raw instrument.
	 * @return array<string, mixed>|null
	 */
	private static function clean_instrument( array $item ): ?array {
		$id         = self::token( $item['id'] ?? null );
		$handler_id = self::token( $item['handler_id'] ?? null );
		$type       = self::token( $item['type'] ?? null );
		if ( null === $id || null === $handler_id || null === $type ) {
			return null;
		}

		$entry = array(
			'id'         => $id,
			'handler_id' => $handler_id,
			'type'       => $type,
		);
		if ( isset( $item['selected'] ) ) {
			$entry['selected'] = true === $item['selected'];
		}

		$display = self::clean_display( $item['display'] ?? null );
		if ( $display ) {
			$entry['display'] = $display;
		}

		if ( isset( $item['credential'] ) ) {
			$credential = self::clean_credential( $item['credential'] );
			if ( null === $credential ) {
				return null;
			}
			$entry['credential'] = $credential;
		}

		return $entry;
	}

	/**
	 * Recursive scan.
	 *
	 * @param mixed $value      Value.
	 * @param bool  $exempt     Whether `display` key names are exempt.
	 * @param bool  $in_display Whether inside an exempt display subtree.
	 */
	private static function scan( $value, bool $exempt, bool $in_display ): bool {
		if ( is_array( $value ) ) {
			foreach ( $value as $key => $child ) {
				$key_string = (string) $key;
				if ( self::has_pan( $key_string ) ) {
					return true;
				}
				$norm = (string) preg_replace( '/[^a-z0-9]+/', '', strtolower( $key_string ) );
				if ( ! $in_display && self::is_card_key( $norm ) ) {
					return true;
				}
				if ( self::scan( $child, $exempt, $in_display || ( $exempt && 'display' === $norm ) ) ) {
					return true;
				}
			}
			return false;
		}

		if ( is_float( $value ) && is_finite( $value ) && abs( $value ) >= 1e12 ) {
			return true;
		}
		if ( is_int( $value ) || is_float( $value ) ) {
			$value = (string) $value;
		}

		return is_string( $value ) && self::has_pan( $value );
	}

	/**
	 * Whether a normalised key name is a card-data field.
	 *
	 * @param string $norm Lowercase key with every non-alphanumeric character removed.
	 */
	private static function is_card_key( string $norm ): bool {
		$norm = str_replace( array( 'expiresat', 'expireson' ), '', $norm );
		if ( '' === $norm ) {
			return false;
		}
		if ( in_array( $norm, self::CARD_KEYS, true ) ) {
			return true;
		}
		foreach ( self::CARD_KEY_FRAGMENTS as $fragment ) {
			if ( str_contains( $norm, $fragment ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether a string is, or contains, a Luhn-valid 13-19 digit number.
	 *
	 * Digits form one run when at most three separators (whitespace, nbsp, . : / - , _ + ~) sit between
	 * them; any other character ends the run. Every 13-19 digit substring of every run is Luhn-checked,
	 * so a PAN followed by an expiry or CVV, or hidden inside a longer run, is still found. Floats at or
	 * above 1e12 are flagged outright by scan() (precision is lost); ints are Luhn-checked.
	 *
	 * @param string $value String.
	 */
	private static function has_pan( string $value ): bool {
		$length = strlen( $value );
		$digits = '';
		$gap    = 0;
		for ( $i = 0; $i < $length; $i++ ) {
			$char = $value[ $i ];
			if ( $char >= '0' && $char <= '9' ) {
				$digits .= $char;
				$gap     = 0;
				continue;
			}
			if ( "\xC2" === $char && "\xA0" === ( $value[ $i + 1 ] ?? '' ) ) {
				++$i;
				$is_separator = true;
			} else {
				$is_separator = false !== strpos( " \t\r\n\f\v.:/-,_+~", $char );
			}
			if ( $is_separator && '' !== $digits && ++$gap <= 3 ) {
				continue;
			}
			if ( self::run_has_pan( $digits ) ) {
				return true;
			}
			$digits = '';
			$gap    = 0;
		}//end for
		return self::run_has_pan( $digits );
	}

	/**
	 * Whether any 13-19 digit substring of a digit run passes the Luhn check.
	 *
	 * Uses parity prefix sums so a long run costs seven checks per position, not a rescan.
	 *
	 * @param string $digits Digits only.
	 */
	private static function run_has_pan( string $digits ): bool {
		$count = strlen( $digits );
		if ( $count < 13 ) {
			return false;
		}

		$plain = array(
			array( 0 ),
			array( 0 ),
		);
		$twice = array(
			array( 0 ),
			array( 0 ),
		);
		for ( $i = 0; $i < $count; $i++ ) {
			$n                  = (int) $digits[ $i ];
			$d                  = $n * 2 > 9 ? $n * 2 - 9 : $n * 2;
			$parity             = $i % 2;
			$other              = 1 - $parity;
			$plain[ $parity ][] = end( $plain[ $parity ] ) + $n;
			$twice[ $parity ][] = end( $twice[ $parity ] ) + $d;
			$plain[ $other ][]  = end( $plain[ $other ] );
			$twice[ $other ][]  = end( $twice[ $other ] );
		}

		for ( $start = 0; $start + 13 <= $count; $start++ ) {
			$max = min( 19, $count - $start );
			for ( $len = 13; $len <= $max; $len++ ) {
				$end   = $start + $len;
				$right = ( $end - 1 ) % 2;
				$left  = 1 - $right;
				$sum   = $plain[ $right ][ $end ] - $plain[ $right ][ $start ] + $twice[ $left ][ $end ] - $twice[ $left ][ $start ];
				if ( 0 === $sum % 10 ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Length 13-19 and Luhn check.
	 *
	 * @param string $digits Digits only.
	 */
	private static function is_pan_digits( string $digits ): bool {
		$len = strlen( $digits );
		if ( $len < 13 || $len > 19 ) {
			return false;
		}
		$sum = 0;
		for ( $i = 0; $i < $len; $i++ ) {
			$n = (int) $digits[ $len - 1 - $i ];
			if ( 1 === $i % 2 ) {
				$n *= 2;
				if ( $n > 9 ) {
					$n -= 9;
				}
			}
			$sum += $n;
		}
		return 0 === $sum % 10;
	}

	/**
	 * Allowlisted, scalar-only display subset; expiry_month/expiry_year are integers.
	 *
	 * @param mixed $display Raw display object.
	 * @return array<string, scalar>
	 */
	private static function clean_display( $display ): array {
		$out = array();
		if ( ! is_array( $display ) ) {
			return $out;
		}
		foreach ( self::DISPLAY_KEYS as $key ) {
			if ( ! isset( $display[ $key ] ) ) {
				continue;
			}
			$val = $display[ $key ];
			if ( 'expiry_month' === $key || 'expiry_year' === $key ) {
				if ( is_int( $val ) || ( is_string( $val ) && 1 === preg_match( '/\A\d{1,4}\z/', $val ) ) ) {
					$int = (int) $val;
					if ( 'expiry_month' === $key ? ( $int >= 1 && $int <= 12 ) : ( $int >= 1000 && $int <= 9999 ) ) {
						$out[ $key ] = $int;
					}
				}
				continue;
			}
			if ( ! is_string( $val ) || strlen( $val ) > 500 || self::has_pan( $val ) ) {
				continue;
			}
			$out[ $key ] = $val;
		}
		return $out;
	}

	/**
	 * Credential limited to {type, token}; both required.
	 *
	 * @param mixed $credential Raw credential.
	 * @return array{type: string, token: string}|null
	 */
	private static function clean_credential( $credential ): ?array {
		if ( ! is_array( $credential ) ) {
			return null;
		}
		$type  = self::token( $credential['type'] ?? null );
		$token = self::token( $credential['token'] ?? null, true );
		if ( null === $type || null === $token ) {
			return null;
		}
		return array(
			'type'  => $type,
			'token' => $token,
		);
	}

	/**
	 * Accept a short opaque token (id, handler, type: up to 255 chars of A-Za-z0-9 _ . : / -).
	 * With $credential, a credential token: up to 2048 chars, additionally allowing base64 + = and ~.
	 * Anything else is dropped.
	 *
	 * @param mixed $value      Candidate.
	 * @param bool  $credential Whether this is credential.token.
	 */
	private static function token( $value, bool $credential = false ): ?string {
		$max = $credential ? 2048 : 255;
		if ( ! is_string( $value ) || '' === $value || strlen( $value ) > $max ) {
			return null;
		}
		$pattern = $credential ? '/\A[A-Za-z0-9_.:\/+=~-]+\z/' : '/\A[A-Za-z0-9_.:\/-]+\z/';
		return 1 === preg_match( $pattern, $value ) && ! self::has_pan( $value ) ? $value : null;
	}
}
