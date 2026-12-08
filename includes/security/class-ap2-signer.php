<?php
/**
 * Produces ap2.merchant_authorization detached JWS over a checkout response.
 *
 * Private key comes only from the MUSECONNECT_AP2_PRIVATE_JWK wp-config constant.
 *
 * @package MuseConnect
 */

namespace MuseConnect\Security;

defined( 'ABSPATH' ) || exit;

/**
 * Signs checkout JSON (excluding ap2) with ES256/ES384/ES512.
 */
class Ap2_Signer {

	public const PRIVATE_JWK_CONSTANT = 'MUSECONNECT_AP2_PRIVATE_JWK';

	/**
	 * Detached JWS `header..sig` for the checkout, or null when signing is impossible.
	 *
	 * @param array<string, mixed> $checkout_without_ap2 Checkout response without an ap2 member.
	 * @param string               $kid                  Key id for the JWS header.
	 */
	public static function sign_checkout( array $checkout_without_ap2, string $kid ): ?string {
		unset( $checkout_without_ap2['ap2'] );
		$kid = trim( $kid );
		if ( '' === $kid ) {
			return null;
		}
		if ( ! Openssl::loaded() ) {
			return null;
		}

		$jwk = static::private_jwk();
		if ( null === $jwk ) {
			return null;
		}

		$alg = self::alg_for_jwk( $jwk );
		if ( null === $alg ) {
			return null;
		}

		$pem = self::private_pem( $jwk );
		if ( null === $pem ) {
			return null;
		}

		$header_json = wp_json_encode(
			array(
				'alg' => $alg['name'],
				'kid' => $kid,
			),
			JSON_UNESCAPED_SLASHES
		);
		if ( ! is_string( $header_json ) ) {
			return null;
		}

		$encoded_header = Key_Resolver::b64url_encode( $header_json );
		$canonical      = Jcs::canonicalize( $checkout_without_ap2 );
		$signing_input  = $encoded_header . '.' . Key_Resolver::b64url_encode( $canonical );

		$der = '';
		if ( ! openssl_sign( $signing_input, $der, $pem, $alg['openssl'] ) ) {
			return null;
		}

		$raw = self::der_to_raw( $der, $alg['coord'] );
		if ( null === $raw ) {
			return null;
		}

		return $encoded_header . '..' . Key_Resolver::b64url_encode( $raw );
	}

	/**
	 * Whether the private JWK constant is defined and non-empty.
	 */
	public static function private_key_configured(): bool {
		return null !== static::private_jwk();
	}

	/**
	 * Parsed private JWK from the wp-config constant, or null.
	 *
	 * Protected so unit tests can override without defining a process-wide constant.
	 *
	 * @return array<string, mixed>|null
	 */
	protected static function private_jwk(): ?array {
		if ( ! defined( self::PRIVATE_JWK_CONSTANT ) ) {
			return null;
		}
		$raw = constant( self::PRIVATE_JWK_CONSTANT );
		if ( ! is_string( $raw ) || '' === trim( $raw ) ) {
			return null;
		}
		$jwk = json_decode( $raw, true );
		if ( ! is_array( $jwk ) || 'EC' !== ( $jwk['kty'] ?? '' ) || empty( $jwk['d'] ) ) {
			return null;
		}
		return $jwk;
	}

	/**
	 * Algorithm metadata for a private EC JWK. Rejects none / HS* / unsupported curves.
	 *
	 * @param array<string, mixed> $jwk Private JWK.
	 * @return array{name:string,openssl:int,coord:int}|null
	 */
	private static function alg_for_jwk( array $jwk ): ?array {
		$declared = isset( $jwk['alg'] ) && is_string( $jwk['alg'] ) ? $jwk['alg'] : '';
		if ( '' !== $declared ) {
			if ( 'none' === strtolower( $declared ) || str_starts_with( strtoupper( $declared ), 'HS' ) ) {
				return null;
			}
			if ( ! in_array( $declared, Key_Resolver::AP2_ALGS, true ) ) {
				return null;
			}
		}

		$crv = (string) ( $jwk['crv'] ?? '' );
		if ( 'P-256' === $crv && ( '' === $declared || 'ES256' === $declared ) ) {
			return array(
				'name'    => 'ES256',
				'openssl' => OPENSSL_ALGO_SHA256,
				'coord'   => 32,
			);
		}
		if ( 'P-384' === $crv && ( '' === $declared || 'ES384' === $declared ) && defined( 'OPENSSL_ALGO_SHA384' ) ) {
			return array(
				'name'    => 'ES384',
				'openssl' => OPENSSL_ALGO_SHA384,
				'coord'   => 48,
			);
		}
		if ( 'P-521' === $crv && ( '' === $declared || 'ES512' === $declared ) && defined( 'OPENSSL_ALGO_SHA512' ) ) {
			return array(
				'name'    => 'ES512',
				'openssl' => OPENSSL_ALGO_SHA512,
				'coord'   => 66,
			);
		}
		return null;
	}

	/**
	 * SEC1 EC private key PEM from a JWK.
	 *
	 * @param array<string, mixed> $jwk Private JWK.
	 */
	private static function private_pem( array $jwk ): ?string {
		$alg = self::alg_for_jwk( $jwk );
		if ( null === $alg ) {
			return null;
		}
		$d = isset( $jwk['d'] ) && is_string( $jwk['d'] ) ? Key_Resolver::b64url( $jwk['d'] ) : null;
		if ( null === $d ) {
			return null;
		}
		$d = str_pad( $d, $alg['coord'], "\0", STR_PAD_LEFT );
		if ( strlen( $d ) !== $alg['coord'] ) {
			return null;
		}

		$oid = self::curve_oid( (string) ( $jwk['crv'] ?? '' ) );
		if ( null === $oid ) {
			return null;
		}

		$public = '';
		$x      = isset( $jwk['x'] ) && is_string( $jwk['x'] ) ? Key_Resolver::b64url( $jwk['x'] ) : null;
		$y      = isset( $jwk['y'] ) && is_string( $jwk['y'] ) ? Key_Resolver::b64url( $jwk['y'] ) : null;
		if ( null !== $x && null !== $y ) {
			$x       = str_pad( $x, $alg['coord'], "\0", STR_PAD_LEFT );
			$y       = str_pad( $y, $alg['coord'], "\0", STR_PAD_LEFT );
			$point   = "\x04" . $x . $y;
			$bitstr  = "\x00" . $point;
			$bit_der = "\x03" . self::der_len( strlen( $bitstr ) ) . $bitstr;
			$public  = "\xa1" . self::der_len( strlen( $bit_der ) ) . $bit_der;
		}

		$params = "\xa0" . self::der_len( strlen( $oid ) ) . $oid;
		$body   = "\x02\x01\x01\x04" . self::der_len( strlen( $d ) ) . $d . $params . $public;
		$der    = "\x30" . self::der_len( strlen( $body ) ) . $body;
		$pem    = "-----BEGIN EC PRIVATE KEY-----\n" . chunk_split( base64_encode( $der ), 64, "\n" ) . "-----END EC PRIVATE KEY-----\n"; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode

		$live = openssl_pkey_get_private( $pem );
		return false === $live ? null : $pem;
	}

	/**
	 * Named curve OID as a DER Object Identifier value (including tag).
	 *
	 * @param string $crv JWK crv.
	 */
	private static function curve_oid( string $crv ): ?string {
		// Already includes the 0x06 tag + length + body.
		$map = array(
			'P-256' => hex2bin( '06082a8648ce3d030107' ),
			'P-384' => hex2bin( '06052b81040022' ),
			'P-521' => hex2bin( '06052b81040023' ),
		);
		$oid = $map[ $crv ] ?? false;
		return is_string( $oid ) ? $oid : null;
	}

	/**
	 * Short or long DER length octet(s).
	 *
	 * @param int $length Byte length.
	 */
	private static function der_len( int $length ): string {
		if ( $length < 128 ) {
			return chr( $length );
		}
		if ( $length < 256 ) {
			return "\x81" . chr( $length );
		}
		return "\x82" . chr( ( $length >> 8 ) & 0xff ) . chr( $length & 0xff );
	}

	/**
	 * Convert OpenSSL DER ECDSA signature to JOSE raw r||s.
	 *
	 * @param string $der   DER signature.
	 * @param int    $coord Coordinate byte length.
	 */
	public static function der_to_raw( string $der, int $coord ): ?string {
		$offset = 0;
		if ( ! isset( $der[ $offset ] ) || "\x30" !== $der[ $offset ] ) {
			return null;
		}
		++$offset;
		$len = self::read_der_length( $der, $offset );
		if ( null === $len ) {
			return null;
		}
		$r = self::read_der_integer( $der, $offset );
		$s = self::read_der_integer( $der, $offset );
		if ( null === $r || null === $s ) {
			return null;
		}
		return str_pad( ltrim( $r, "\0" ), $coord, "\0", STR_PAD_LEFT ) . str_pad( ltrim( $s, "\0" ), $coord, "\0", STR_PAD_LEFT );
	}

	/**
	 * Read a DER length and advance $offset past it.
	 *
	 * @param string $der    DER bytes.
	 * @param int    $offset Current offset (by ref).
	 */
	private static function read_der_length( string $der, int &$offset ): ?int {
		if ( ! isset( $der[ $offset ] ) ) {
			return null;
		}
		$first = ord( $der[ $offset ] );
		++$offset;
		if ( 0 === ( $first & 0x80 ) ) {
			return $first;
		}
		$n = $first & 0x7f;
		if ( $n < 1 || $n > 2 || ! isset( $der[ $offset + $n - 1 ] ) ) {
			return null;
		}
		$len = 0;
		for ( $i = 0; $i < $n; $i++ ) {
			$len = ( $len << 8 ) | ord( $der[ $offset + $i ] );
		}
		$offset += $n;
		return $len;
	}

	/**
	 * Read a DER INTEGER and advance $offset past it.
	 *
	 * @param string $der    DER bytes.
	 * @param int    $offset Current offset (by ref).
	 */
	private static function read_der_integer( string $der, int &$offset ): ?string {
		if ( ! isset( $der[ $offset ] ) || "\x02" !== $der[ $offset ] ) {
			return null;
		}
		++$offset;
		$len = self::read_der_length( $der, $offset );
		if ( null === $len || $len < 1 || ! isset( $der[ $offset + $len - 1 ] ) ) {
			return null;
		}
		$value   = substr( $der, $offset, $len );
		$offset += $len;
		return $value;
	}
}
