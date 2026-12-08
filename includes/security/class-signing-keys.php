<?php
/**
 * Merchant signing keypair for manifest keys[] and future response signing.
 *
 * @package MuseConnect
 */

namespace MuseConnect\Security;

defined( 'ABSPATH' ) || exit;

/**
 * Generates an EC P-256 keypair on activation and publishes only the public JWK via
 * museconnect_signing_keys. The private JWK is kept in a non-autoloaded option, as
 * WordPress has no key store; it is never sent over HTTP.
 */
final class Signing_Keys {

	public const OPTION = 'museconnect_signing_private_jwk';

	/**
	 * Ensure a keypair exists (idempotent). Called on install and before the manifest is built.
	 */
	public static function ensure_generated(): void {
		$existing = get_option( self::OPTION, null );
		if ( is_array( $existing ) && self::is_private_jwk( $existing ) ) {
			return;
		}

		$pair = self::generate_p256_pair();
		if ( null === $pair ) {
			return;
		}

		if ( null !== $existing ) {
			delete_option( self::OPTION );
		}
		// add_option keeps the first key when two requests race.
		add_option( self::OPTION, $pair['private'], '', false );
	}

	/**
	 * Register the filter that advertises the public JWK in the discovery manifest.
	 */
	public static function register(): void {
		add_filter( 'museconnect_signing_keys', array( self::class, 'append_public_jwk' ) );
	}

	/**
	 * Append this store's public JWK to the filter list (skips duplicates by kid).
	 *
	 * @param mixed $keys Existing keys from earlier filters.
	 * @return array<int, array<string, mixed>>
	 */
	public static function append_public_jwk( $keys ): array {
		$out = is_array( $keys ) ? array_values( $keys ) : array();
		$pub = self::public_jwk();
		if ( null === $pub ) {
			return $out;
		}
		$kid = (string) ( $pub['kid'] ?? '' );
		foreach ( $out as $existing ) {
			if ( is_array( $existing ) && (string) ( $existing['kid'] ?? '' ) === $kid ) {
				return $out;
			}
		}
		$out[] = $pub;
		return $out;
	}

	/**
	 * Public JWK only (no private `d`), or null.
	 *
	 * @return array<string, mixed>|null
	 */
	public static function public_jwk(): ?array {
		$private = get_option( self::OPTION, null );
		if ( ! is_array( $private ) || ! self::is_private_jwk( $private ) ) {
			return null;
		}
		$public = $private;
		unset( $public['d'] );
		return $public;
	}

	/**
	 * Private JWK for tests / internal tooling. Never expose over HTTP.
	 *
	 * @return array<string, mixed>|null
	 */
	public static function private_jwk(): ?array {
		$private = get_option( self::OPTION, null );
		return is_array( $private ) && self::is_private_jwk( $private ) ? $private : null;
	}

	/**
	 * Delete stored key material (uninstall when delete-data is on).
	 */
	public static function delete(): void {
		delete_option( self::OPTION );
	}

	/**
	 * Check whether a JWK has the complete EC P-256 private key shape.
	 *
	 * @param array<string, mixed> $jwk Candidate.
	 */
	private static function is_private_jwk( array $jwk ): bool {
		return 'EC' === ( $jwk['kty'] ?? null )
			&& 'P-256' === ( $jwk['crv'] ?? null )
			&& is_string( $jwk['x'] ?? null )
			&& is_string( $jwk['y'] ?? null )
			&& is_string( $jwk['d'] ?? null )
			&& is_string( $jwk['kid'] ?? null )
			&& '' !== $jwk['kid'];
	}

	/**
	 * Generate a new EC P-256 key pair as private and public JWK arrays.
	 *
	 * @return array{private:array<string,mixed>,public:array<string,mixed>}|null
	 */
	private static function generate_p256_pair(): ?array {
		if ( ! Openssl::loaded() || ! function_exists( 'openssl_pkey_new' ) ) {
			return null;
		}
		$key = openssl_pkey_new(
			array(
				'curve_name'       => 'prime256v1',
				'private_key_type' => OPENSSL_KEYTYPE_EC,
			)
		);
		if ( false === $key ) {
			return null;
		}
		$details = openssl_pkey_get_details( $key );
		if ( ! is_array( $details ) || empty( $details['ec']['d'] ) || empty( $details['ec']['x'] ) || empty( $details['ec']['y'] ) ) {
			return null;
		}

		$kid = 'museconnect-' . substr( hash( 'sha256', wp_generate_uuid4() ), 0, 16 );
		$d   = Key_Resolver::b64url_encode( str_pad( $details['ec']['d'], 32, "\0", STR_PAD_LEFT ) );
		$x   = Key_Resolver::b64url_encode( str_pad( $details['ec']['x'], 32, "\0", STR_PAD_LEFT ) );
		$y   = Key_Resolver::b64url_encode( str_pad( $details['ec']['y'], 32, "\0", STR_PAD_LEFT ) );

		$public       = array(
			'kty' => 'EC',
			'crv' => 'P-256',
			'alg' => 'ES256',
			'use' => 'sig',
			'kid' => $kid,
			'x'   => $x,
			'y'   => $y,
		);
		$private      = $public;
		$private['d'] = $d;

		return array(
			'private' => $private,
			'public'  => $public,
		);
	}
}
