<?php
/**
 * JSON Canonicalization Scheme (RFC 8785) for AP2 checkout signing.
 *
 * @package MuseConnect
 */

namespace MuseConnect\Security;

defined( 'ABSPATH' ) || exit;

/**
 * Produces the deterministic UTF-8 JSON form required by AP2 merchant authorization.
 */
final class Jcs {

	/**
	 * Canonicalize a JSON value (array/object/scalar) per RFC 8785.
	 *
	 * @param mixed $value Decoded JSON value.
	 */
	public static function canonicalize( $value ): string {
		return self::encode( $value );
	}

	/**
	 * Encode one value with no insignificant whitespace.
	 *
	 * @param mixed $value JSON value.
	 */
	private static function encode( $value ): string {
		if ( null === $value ) {
			return 'null';
		}
		if ( is_bool( $value ) ) {
			return $value ? 'true' : 'false';
		}
		if ( is_string( $value ) ) {
			return self::encode_string( $value );
		}
		if ( is_int( $value ) ) {
			return (string) $value;
		}
		if ( is_float( $value ) ) {
			return self::encode_number( $value );
		}
		if ( $value instanceof \stdClass ) {
			return self::encode_object( (array) $value );
		}
		if ( ! is_array( $value ) ) {
			return 'null';
		}
		if ( self::is_list( $value ) ) {
			$parts = array();
			foreach ( $value as $item ) {
				$parts[] = self::encode( $item );
			}
			return '[' . implode( ',', $parts ) . ']';
		}

		return self::encode_object( $value );
	}

	/**
	 * Encode an associative array as a JSON object with sorted keys.
	 *
	 * @param array<string|int, mixed> $value Object members.
	 */
	private static function encode_object( array $value ): string {
		$keys = array_keys( $value );
		usort(
			$keys,
			static function ( $a, $b ): int {
				return self::compare_utf16_keys( (string) $a, (string) $b );
			}
		);
		$parts = array();
		foreach ( $keys as $key ) {
			$parts[] = self::encode_string( (string) $key ) . ':' . self::encode( $value[ $key ] );
		}
		return '{' . implode( ',', $parts ) . '}';
	}

	/**
	 * RFC 8785 object-key order: lexicographic by UTF-16 code units.
	 *
	 * @param string $a First key.
	 * @param string $b Second key.
	 */
	private static function compare_utf16_keys( string $a, string $b ): int {
		$ua = mb_convert_encoding( $a, 'UTF-16BE', 'UTF-8' );
		$ub = mb_convert_encoding( $b, 'UTF-16BE', 'UTF-8' );
		if ( ! is_string( $ua ) ) {
			$ua = '';
		}
		if ( ! is_string( $ub ) ) {
			$ub = '';
		}
		$la = strlen( $ua );
		$lb = strlen( $ub );
		$n  = min( $la, $lb );
		for ( $i = 0; $i < $n; $i += 2 ) {
			$ca = ( ord( $ua[ $i ] ) << 8 ) | ord( $ua[ $i + 1 ] );
			$cb = ( ord( $ub[ $i ] ) << 8 ) | ord( $ub[ $i + 1 ] );
			if ( $ca !== $cb ) {
				return $ca <=> $cb;
			}
		}
		return $la <=> $lb;
	}

	/**
	 * Whether the array is a JSON array (list), not an object.
	 *
	 * @param array<mixed> $value Array value.
	 */
	private static function is_list( array $value ): bool {
		if ( function_exists( 'array_is_list' ) ) {
			return array_is_list( $value );
		}
		$i = 0;
		foreach ( $value as $key => $_ ) {
			if ( $key !== $i ) {
				return false;
			}
			++$i;
		}
		return true;
	}

	/**
	 * RFC 8785 string encoding.
	 *
	 * @param string $value Raw string.
	 */
	private static function encode_string( string $value ): string {
		$out = '"';
		$len = strlen( $value );
		for ( $i = 0; $i < $len; $i++ ) {
			$c = $value[ $i ];
			$o = ord( $c );
			if ( 0x08 === $o ) {
				$out .= '\\b';
			} elseif ( 0x09 === $o ) {
				$out .= '\\t';
			} elseif ( 0x0a === $o ) {
				$out .= '\\n';
			} elseif ( 0x0c === $o ) {
				$out .= '\\f';
			} elseif ( 0x0d === $o ) {
				$out .= '\\r';
			} elseif ( 0x22 === $o || 0x5c === $o ) {
				$out .= '\\' . $c;
			} elseif ( $o < 0x20 ) {
				$out .= sprintf( '\\u%04x', $o );
			} else {
				$out .= $c;
			}
		}//end for
		return $out . '"';
	}

	/**
	 * Encode a float in the ECMAScript Number.toString form used by JCS (RFC 8785).
	 *
	 * @param float $value Number.
	 * @throws \InvalidArgumentException When the value is NaN or infinite.
	 */
	private static function encode_number( float $value ): string {
		if ( is_nan( $value ) || is_infinite( $value ) ) {
			throw new \InvalidArgumentException( 'JCS number must be finite.' );
		}
		if ( 0.0 === $value ) {
			return '0';
		}

		$sign = $value < 0.0 ? '-' : '';
		$abs  = abs( $value );

		// Shortest round-trip digits (PHP 7.1+ serialize_precision = -1).
		// phpcs:ignore WordPress.PHP.IniSet.Risky -- required for ES Number.toString / RFC 8785 round-trip.
		$previous = ini_set( 'serialize_precision', '-1' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- raw encode under controlled precision; not HTTP output.
		$json = json_encode( $abs );
		if ( is_string( $previous ) || false !== $previous ) {
			// phpcs:ignore WordPress.PHP.IniSet.Risky -- restore caller precision after the encode above.
			ini_set( 'serialize_precision', (string) $previous );
		}
		if ( ! is_string( $json ) || ! is_numeric( $json ) ) {
			throw new \InvalidArgumentException( 'JCS number encoding failed.' );
		}

		$parsed = self::parse_decimal_json( strtolower( $json ) );
		return $sign . self::format_es_number( $parsed['digits'], $parsed['n'] );
	}

	/**
	 * Split a JSON number into significant digits and the ES exponent n
	 * (value = int(digits) × 10^(n − k), k = strlen(digits)).
	 *
	 * @param string $json Absolute JSON number text.
	 * @return array{digits: string, n: int}
	 */
	private static function parse_decimal_json( string $json ): array {
		$exp = 0;
		if ( str_contains( $json, 'e' ) ) {
			$parts = explode( 'e', $json, 2 );
			$json  = $parts[0];
			$exp   = (int) $parts[1];
		}

		if ( str_contains( $json, '.' ) ) {
			[ $whole, $frac ] = explode( '.', $json, 2 );
			$frac_len         = strlen( $frac );
			$digits           = $whole . $frac;
			$exp             -= $frac_len;
		} else {
			$digits = $json;
		}

		$digits = ltrim( $digits, '0' );
		if ( '' === $digits ) {
			return array(
				'digits' => '0',
				'n'      => 1,
			);
		}

		// digits is an integer significand s; value = s × 10^exp = s × 10^(n − k).
		$n = $exp + strlen( $digits );

		// Drop trailing zeros from the significand (json may emit "1.0e-5"). Keep n:
		// value = s × 10^(n − k) stays the same when s and k both shrink by 10.
		$digit_len = strlen( $digits );
		while ( $digit_len > 1 && '0' === $digits[ $digit_len - 1 ] ) {
			$digits = substr( $digits, 0, -1 );
			--$digit_len;
		}

		return array(
			'digits' => $digits,
			'n'      => $n,
		);
	}

	/**
	 * ECMAScript Number.toString layout for a positive significand.
	 *
	 * @param string $digits Significant decimal digits (no leading zeros).
	 * @param int    $n      Exponent such that value = int(digits) × 10^(n − k).
	 */
	private static function format_es_number( string $digits, int $n ): string {
		$k = strlen( $digits );

		// k ≤ n ≤ 21 → decimal integer (possibly with trailing zeros).
		if ( $k <= $n && $n <= 21 ) {
			return $digits . str_repeat( '0', $n - $k );
		}
		// 0 < n ≤ 21 → digits with a decimal point after n places.
		if ( $n > 0 && $n <= 21 ) {
			return substr( $digits, 0, $n ) . '.' . substr( $digits, $n );
		}
		// −6 < n ≤ 0 → 0.000…digits.
		if ( $n > -6 && $n <= 0 ) {
			return '0.' . str_repeat( '0', -$n ) . $digits;
		}

		// Scientific: d[.ddd]e[+|-]exp where exp = n − 1.
		$mantissa = ( 1 === $k ) ? $digits : ( $digits[0] . '.' . substr( $digits, 1 ) );
		$exp      = $n - 1;
		$exp_str  = ( $exp >= 0 ? '+' : '' ) . (string) $exp;
		return $mantissa . 'e' . $exp_str;
	}
}
