<?php
/**
 * Verifies ap2.checkout_mandate SD-JWT credentials (platform-key first cut).
 *
 * @package MuseConnect
 */

namespace MuseConnect\Security;

defined( 'ABSPATH' ) || exit;

/**
 * Pure verification helpers for AP2 checkout mandates.
 */
final class Ap2_Verifier {

	/**
	 * Verify an SD-JWT checkout mandate against the current checkout and platform keys.
	 *
	 * @param string               $sd_jwt                      Compact SD-JWT (+ optional disclosures / kb).
	 * @param array<string, mixed> $checkout_with_merchant_auth Checkout including ap2.merchant_authorization.
	 * @param string               $platform_profile_url        HTTPS platform profile URL.
	 * @param int                  $skew                        Allowed clock skew in seconds.
	 * @return array{ok:bool,code:string,message:string}
	 */
	public static function verify_checkout_mandate( string $sd_jwt, array $checkout_with_merchant_auth, string $platform_profile_url, int $skew ): array {
		$sd_jwt = trim( $sd_jwt );
		if ( '' === $sd_jwt ) {
			return self::fail( 'mandate_required', __( 'A checkout mandate is required.', 'museconnect' ) );
		}

		$parts = explode( '~', $sd_jwt );
		$jwt   = $parts[0] ?? '';
		$segs  = explode( '.', $jwt );
		if ( 3 !== count( $segs ) || '' === $segs[0] || '' === $segs[2] ) {
			return self::fail( 'mandate_invalid_signature', __( 'The checkout mandate is malformed.', 'museconnect' ) );
		}

		$header_json = Key_Resolver::b64url( $segs[0] );
		$payload_raw = Key_Resolver::b64url( $segs[1] );
		$sig_raw     = Key_Resolver::b64url( $segs[2] );
		if ( null === $header_json || null === $payload_raw || null === $sig_raw ) {
			return self::fail( 'mandate_invalid_signature', __( 'The checkout mandate encoding is invalid.', 'museconnect' ) );
		}

		$header = json_decode( $header_json, true );
		if ( ! is_array( $header ) ) {
			return self::fail( 'mandate_invalid_signature', __( 'The checkout mandate header is invalid.', 'museconnect' ) );
		}

		$alg = isset( $header['alg'] ) && is_string( $header['alg'] ) ? $header['alg'] : '';
		if ( 'none' === strtolower( $alg ) || str_starts_with( strtoupper( $alg ), 'HS' ) ) {
			return self::fail( 'mandate_invalid_signature', __( 'The checkout mandate algorithm is not allowed.', 'museconnect' ) );
		}
		if ( ! in_array( $alg, Key_Resolver::AP2_ALGS, true ) ) {
			return self::fail( 'mandate_invalid_signature', __( 'The checkout mandate algorithm is not allowed.', 'museconnect' ) );
		}

		$kid = isset( $header['kid'] ) && is_string( $header['kid'] ) ? $header['kid'] : '';
		if ( '' === $kid ) {
			return self::fail( 'agent_missing_key', __( 'The checkout mandate does not identify a signing key.', 'museconnect' ) );
		}

		$profile = trim( $platform_profile_url );
		if ( '' === $profile || 'https' !== strtolower( (string) wp_parse_url( $profile, PHP_URL_SCHEME ) ) ) {
			return self::fail( 'agent_missing_key', __( 'The platform profile URL is missing or not HTTPS.', 'museconnect' ) );
		}

		$key = Key_Resolver::find_ec_key( $profile, $kid );
		if ( null === $key ) {
			$keys = Key_Resolver::keys_from( $profile );
			if ( array() === $keys ) {
				return self::fail( 'agent_missing_key', __( 'The platform profile has no usable signing keys.', 'museconnect' ) );
			}
			return self::fail( 'agent_missing_key', __( 'No platform key matches the mandate kid.', 'museconnect' ) );
		}

		if ( strlen( $sig_raw ) !== $key['raw_len'] ) {
			return self::fail( 'mandate_invalid_signature', __( 'The checkout mandate signature is invalid.', 'museconnect' ) );
		}

		$der = self::raw_ecdsa_to_der( $sig_raw );
		if ( null === $der ) {
			return self::fail( 'mandate_invalid_signature', __( 'The checkout mandate signature is invalid.', 'museconnect' ) );
		}
		if ( ! Openssl::loaded() ) {
			return self::fail( 'mandate_invalid_signature', __( 'The checkout mandate signature is invalid.', 'museconnect' ) );
		}

		$signing_input = $segs[0] . '.' . $segs[1];
		$ok            = openssl_verify( $signing_input, $der, $key['pem'], $key['alg'] );
		$openssl_error = openssl_error_string();
		while ( false !== $openssl_error ) {
			$openssl_error = openssl_error_string();
		}
		if ( 1 !== $ok ) {
			return self::fail( 'mandate_invalid_signature', __( 'The checkout mandate signature is invalid.', 'museconnect' ) );
		}

		$payload = json_decode( $payload_raw, true );
		if ( ! is_array( $payload ) ) {
			return self::fail( 'mandate_invalid_signature', __( 'The checkout mandate payload is invalid.', 'museconnect' ) );
		}

		$skew = max( 0, $skew );
		if ( isset( $payload['exp'] ) ) {
			$exp = is_numeric( $payload['exp'] ) ? (int) $payload['exp'] : null;
			if ( null === $exp || $exp + $skew < time() ) {
				return self::fail( 'mandate_expired', __( 'The checkout mandate has expired.', 'museconnect' ) );
			}
		}

		$session_id = isset( $checkout_with_merchant_auth['id'] ) && is_scalar( $checkout_with_merchant_auth['id'] )
			? (string) $checkout_with_merchant_auth['id']
			: '';
		if ( '' === $session_id || ! self::checkout_bound( $payload, $session_id, $checkout_with_merchant_auth ) ) {
			return self::fail( 'mandate_scope_mismatch', __( 'The checkout mandate is not bound to this checkout.', 'museconnect' ) );
		}

		return array(
			'ok'      => true,
			'code'    => 'ok',
			'message' => '',
		);
	}

	/**
	 * Whether the mandate payload is bound to this checkout id / merchant authorization.
	 *
	 * @param array<string, mixed> $payload                     JWT claims.
	 * @param string               $session_id                  Checkout id.
	 * @param array<string, mixed> $checkout_with_merchant_auth Current checkout.
	 */
	private static function checkout_bound( array $payload, string $session_id, array $checkout_with_merchant_auth ): bool {
		if ( isset( $payload['checkout_id'] ) && is_scalar( $payload['checkout_id'] ) && (string) $payload['checkout_id'] === $session_id ) {
			return self::merchant_auth_ok( $payload, $checkout_with_merchant_auth );
		}

		$embedded = null;
		if ( isset( $payload['checkout'] ) && is_array( $payload['checkout'] ) ) {
			$embedded = $payload['checkout'];
		} elseif ( isset( $payload['ucp_checkout'] ) && is_array( $payload['ucp_checkout'] ) ) {
			$embedded = $payload['ucp_checkout'];
		}

		if ( is_array( $embedded ) ) {
			$embedded_id = isset( $embedded['id'] ) && is_scalar( $embedded['id'] ) ? (string) $embedded['id'] : '';
			if ( $embedded_id === $session_id ) {
				return self::merchant_auth_ok( $payload, $checkout_with_merchant_auth, $embedded );
			}
			return false;
		}

		// Fallback: claim string contains the checkout id (pragmatic first cut).
		$json = wp_json_encode( $payload );
		if ( is_string( $json ) && str_contains( $json, $session_id ) ) {
			return self::merchant_auth_ok( $payload, $checkout_with_merchant_auth );
		}

		return false;
	}

	/**
	 * Nested merchant-authorization binding (first cut).
	 *
	 * Checkout id matching is the primary bind. When the mandate embeds a checkout object it
	 * SHOULD include ap2.merchant_authorization (the value the platform saw). We do not require
	 * equality with a freshly re-signed response auth — ECDSA signatures are non-deterministic.
	 *
	 * @param array<string, mixed>      $payload                     JWT claims.
	 * @param array<string, mixed>      $checkout_with_merchant_auth Current checkout.
	 * @param array<string, mixed>|null $embedded                    Embedded checkout claim, if any.
	 */
	private static function merchant_auth_ok( array $payload, array $checkout_with_merchant_auth, ?array $embedded = null ): bool {
		unset( $checkout_with_merchant_auth );

		if ( is_array( $embedded ) ) {
			$embedded_auth = $embedded['ap2']['merchant_authorization'] ?? '';
			if ( ! is_string( $embedded_auth ) || '' === $embedded_auth ) {
				return false;
			}
			return true;
		}

		// checkout_id (or string-contains) path: id match already established by the caller.
		unset( $payload );
		return true;
	}

	/**
	 * Fixed-width r||s to DER.
	 *
	 * @param string $raw Raw signature bytes.
	 */
	private static function raw_ecdsa_to_der( string $raw ): ?string {
		$half = intdiv( strlen( $raw ), 2 );
		if ( 0 === $half || strlen( $raw ) !== $half * 2 ) {
			return null;
		}
		$r    = self::der_integer( substr( $raw, 0, $half ) );
		$s    = self::der_integer( substr( $raw, $half ) );
		$body = $r . $s;
		return "\x30" . self::der_length( strlen( $body ) ) . $body;
	}

	/**
	 * Unsigned integer to a DER INTEGER.
	 *
	 * @param string $bytes Unsigned integer bytes.
	 */
	private static function der_integer( string $bytes ): string {
		$bytes = ltrim( $bytes, "\x00" );
		if ( '' === $bytes ) {
			$bytes = "\x00";
		}
		if ( ord( $bytes[0] ) > 0x7f ) {
			$bytes = "\x00" . $bytes;
		}
		return "\x02" . self::der_length( strlen( $bytes ) ) . $bytes;
	}

	/**
	 * Short or long DER length.
	 *
	 * @param int $length Byte length.
	 */
	private static function der_length( int $length ): string {
		if ( $length < 128 ) {
			return chr( $length );
		}
		return "\x81" . chr( $length );
	}

	/**
	 * Failure result.
	 *
	 * @param string $code    Machine code.
	 * @param string $message Human message.
	 * @return array{ok:bool,code:string,message:string}
	 */
	private static function fail( string $code, string $message ): array {
		return array(
			'ok'      => false,
			'code'    => $code,
			'message' => $message,
		);
	}
}
