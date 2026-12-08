<?php
/**
 * Fetch and cache public JWKs from an HTTPS platform profile.
 *
 * Shared by AP2 mandate verification. Signature_Verifier keeps its own RFC 9421 path.
 *
 * @package MuseConnect
 */

namespace MuseConnect\Security;

use MuseConnect\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Resolves platform/public EC keys by profile URL and kid.
 */
final class Key_Resolver {

	private const FETCH_TIMEOUT = 5;
	private const MAX_BODY      = 65536;
	private const CACHE_TTL     = 600;
	private const MAX_KEYS      = 20;

	/**
	 * Allowed JWS algorithms for AP2.
	 */
	public const AP2_ALGS = array( 'ES256', 'ES384', 'ES512' );

	/**
	 * Public JWKs from a profile, JWK set, or single JWK document.
	 *
	 * @param string $url HTTPS profile URL.
	 * @return array<int, array<string, mixed>>
	 */
	public static function keys_from( string $url ): array {
		if ( ! self::is_https( $url ) ) {
			return array();
		}

		$cached = get_transient( self::cache_key( $url ) );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		if ( get_transient( self::miss_key( $url ) ) ) {
			return array();
		}
		// Nothing is fetched while remote fetch is off, so no miss is recorded either; otherwise turning
		// the setting on would still fail for CACHE_TTL.
		if ( ! Settings::get( 'allow_remote_key_fetch' ) ) {
			return array();
		}
		if ( ! Key_Fetch_Budget::allow_fetch( $url ) ) {
			return array();
		}

		$document = self::fetch_json( $url );
		$keys     = self::keys_in( $document );
		if ( array() === $keys && is_array( $document ) && isset( $document['jwks_uri'] ) && is_string( $document['jwks_uri'] ) && self::is_https( $document['jwks_uri'] ) && $document['jwks_uri'] !== $url ) {
			if ( Key_Fetch_Budget::allow_fetch( $document['jwks_uri'] ) ) {
				$keys = self::keys_in( self::fetch_json( $document['jwks_uri'] ) );
			}
		}

		$usable = array();
		foreach ( array_slice( $keys, 0, self::MAX_KEYS ) as $jwk ) {
			if ( is_array( $jwk ) && null !== self::public_ec_key( $jwk ) ) {
				unset( $jwk['d'] );
				$usable[] = $jwk;
			}
		}

		if ( array() !== $usable ) {
			set_transient( self::cache_key( $url ), $usable, self::CACHE_TTL );
			return $usable;
		}

		if ( Key_Fetch_Budget::allow_miss_write( $url, self::CACHE_TTL ) ) {
			set_transient( self::miss_key( $url ), '1', self::CACHE_TTL );
		}
		return array();
	}

	/**
	 * Find a public EC key by kid among keys from a profile URL.
	 *
	 * @param string $url Profile URL.
	 * @param string $kid Key id.
	 * @return array{pem:string,alg:int,raw_len:int}|null
	 */
	public static function find_ec_key( string $url, string $kid ): ?array {
		foreach ( self::keys_from( $url ) as $jwk ) {
			if ( (string) ( $jwk['kid'] ?? '' ) !== $kid ) {
				continue;
			}
			$key = self::public_ec_key( $jwk );
			if ( null !== $key ) {
				return $key;
			}
		}
		return null;
	}

	/**
	 * PEM + OpenSSL algo + expected raw signature length for an EC JWK (ES256/384/512).
	 *
	 * @param array<string, mixed> $jwk Public JWK.
	 * @return array{pem:string,alg:int,raw_len:int}|null
	 */
	public static function public_ec_key( array $jwk ): ?array {
		if ( ! Openssl::loaded() ) {
			return null;
		}

		$kty = $jwk['kty'] ?? '';
		$crv = $jwk['crv'] ?? '';
		$alg = isset( $jwk['alg'] ) && is_string( $jwk['alg'] ) ? $jwk['alg'] : '';

		if ( 'EC' !== $kty ) {
			return null;
		}

		if ( 'P-256' === $crv && ( '' === $alg || 'ES256' === $alg ) ) {
			$point  = self::ec_point( $jwk, 32 );
			$algo   = OPENSSL_ALGO_SHA256;
			$len    = 64;
			$prefix = hex2bin( '3059301306072a8648ce3d020106082a8648ce3d030107034200' );
		} elseif ( 'P-384' === $crv && ( '' === $alg || 'ES384' === $alg ) && defined( 'OPENSSL_ALGO_SHA384' ) ) {
			$point  = self::ec_point( $jwk, 48 );
			$algo   = OPENSSL_ALGO_SHA384;
			$len    = 96;
			$prefix = hex2bin( '3076301006072a8648ce3d020106052b81040022036200' );
		} elseif ( 'P-521' === $crv && ( '' === $alg || 'ES512' === $alg ) && defined( 'OPENSSL_ALGO_SHA512' ) ) {
			$point  = self::ec_point( $jwk, 66 );
			$algo   = OPENSSL_ALGO_SHA512;
			$len    = 132;
			$prefix = hex2bin( '30819b301006072a8648ce3d020106052b8104002303818600' );
		} else {
			return null;
		}

		if ( ! is_string( $point ) || ! is_string( $prefix ) ) {
			return null;
		}

		$spki = $prefix . $point;
		$pem  = "-----BEGIN PUBLIC KEY-----\n" . chunk_split( base64_encode( $spki ), 64, "\n" ) . "-----END PUBLIC KEY-----\n"; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		$live = openssl_pkey_get_public( $pem );
		if ( false === $live ) {
			return null;
		}

		return array(
			'pem'     => $pem,
			'alg'     => $algo,
			'raw_len' => $len,
		);
	}

	/**
	 * Uncompressed EC point, or null.
	 *
	 * @param array<string, mixed> $jwk  Public JWK.
	 * @param int                  $size Coordinate length in bytes.
	 */
	private static function ec_point( array $jwk, int $size ): ?string {
		$x = isset( $jwk['x'] ) && is_string( $jwk['x'] ) ? self::b64url( $jwk['x'] ) : null;
		$y = isset( $jwk['y'] ) && is_string( $jwk['y'] ) ? self::b64url( $jwk['y'] ) : null;
		if ( null === $x || null === $y ) {
			return null;
		}
		$x = str_pad( $x, $size, "\0", STR_PAD_LEFT );
		$y = str_pad( $y, $size, "\0", STR_PAD_LEFT );
		if ( strlen( $x ) !== $size || strlen( $y ) !== $size ) {
			return null;
		}
		return "\x04" . $x . $y;
	}

	/**
	 * Key list inside a profile or JWK set.
	 *
	 * @param array<string, mixed>|null $document JSON object.
	 * @return array<int, mixed>
	 */
	private static function keys_in( ?array $document ): array {
		if ( ! is_array( $document ) ) {
			return array();
		}
		if ( isset( $document['keys'] ) && is_array( $document['keys'] ) ) {
			return array_values( $document['keys'] );
		}
		if ( isset( $document['jwks']['keys'] ) && is_array( $document['jwks']['keys'] ) ) {
			return array_values( $document['jwks']['keys'] );
		}
		if ( isset( $document['kty'] ) ) {
			return array( $document );
		}
		return array();
	}

	/**
	 * HTTPS JSON object, or null.
	 *
	 * @param string $url HTTPS URL.
	 * @return array<string, mixed>|null
	 */
	private static function fetch_json( string $url ): ?array {
		if ( ! Settings::get( 'allow_remote_key_fetch' ) ) {
			return null;
		}
		$response = wp_safe_remote_get(
			$url,
			array(
				'timeout'             => self::FETCH_TIMEOUT,
				'redirection'         => 2,
				'limit_response_size' => self::MAX_BODY,
				'user-agent'          => 'WordPress/' . get_bloginfo( 'version' ),
			)
		);
		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return null;
		}
		$body = wp_remote_retrieve_body( $response );
		if ( strlen( $body ) >= self::MAX_BODY ) {
			return null;
		}
		$decoded = json_decode( $body, true );
		return is_array( $decoded ) ? $decoded : null;
	}

	/**
	 * Whether the URL is HTTPS and accepted by wp_safe_remote_get.
	 *
	 * @param string $url URL to check.
	 */
	private static function is_https( string $url ): bool {
		if ( ! wp_http_validate_url( $url ) ) {
			return false;
		}
		return 'https' === strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) );
	}

	/**
	 * Decode base64url, or null.
	 *
	 * @param string $data Base64url text.
	 */
	public static function b64url( string $data ): ?string {
		$decoded = base64_decode( strtr( $data, '-_', '+/' ) . str_repeat( '=', ( 4 - strlen( $data ) % 4 ) % 4 ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		return false === $decoded ? null : $decoded;
	}

	/**
	 * Encode bytes as base64url without padding.
	 *
	 * @param string $raw Raw bytes.
	 */
	public static function b64url_encode( string $raw ): string {
		return rtrim( strtr( base64_encode( $raw ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
	}

	/**
	 * Transient name for one key-set URL.
	 *
	 * @param string $url Key-set URL.
	 */
	private static function cache_key( string $url ): string {
		return 'museconnect_ap2k_' . substr( hash( 'sha256', $url ), 0, 32 );
	}

	/**
	 * Transient key for a URL that failed to yield a usable key.
	 *
	 * @param string $url HTTPS URL.
	 */
	private static function miss_key( string $url ): string {
		return 'museconnect_ap2m_' . substr( hash( 'sha256', $url ), 0, 32 );
	}
}
