<?php
/**
 * Detects whether the OpenSSL extension can verify and sign.
 *
 * @package MuseConnect
 */

namespace MuseConnect\Security;

defined( 'ABSPATH' ) || exit;

/**
 * Shared OpenSSL availability check for signature and AP2 paths.
 */
final class Openssl {

	/**
	 * Whether OpenSSL functions and SHA-256 algorithm constants are available.
	 */
	public static function loaded(): bool {
		return function_exists( 'openssl_verify' )
			&& function_exists( 'openssl_sign' )
			&& function_exists( 'openssl_pkey_get_public' )
			&& function_exists( 'openssl_pkey_get_private' )
			&& defined( 'OPENSSL_ALGO_SHA256' );
	}
}
