<?php
/**
 * PSR-4-style autoloader mapped onto WordPress file naming.
 *
 * MuseConnect\Checkout\Status_Lifecycle => includes/checkout/class-status-lifecycle.php
 * MuseConnect\Payments\Payment_Bridge   => includes/payments/interface-payment-bridge.php
 *
 * @package MuseConnect
 */

namespace MuseConnect;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the plugin autoloader.
 */
final class Autoloader {

	private const PREFIX = 'MuseConnect\\';

	/**
	 * Register with SPL.
	 */
	public static function register(): void {
		spl_autoload_register( array( self::class, 'load' ) );
	}

	/**
	 * Load a class, interface, or trait from includes/.
	 *
	 * @param string $class_name Fully qualified name.
	 */
	public static function load( string $class_name ): void {
		if ( ! str_starts_with( $class_name, self::PREFIX ) ) {
			return;
		}

		$parts = explode( '\\', substr( $class_name, strlen( self::PREFIX ) ) );
		$name  = strtolower( str_replace( '_', '-', array_pop( $parts ) ) );
		$dir   = MUSECONNECT_DIR . 'includes/' . ( $parts ? strtolower( str_replace( '_', '-', implode( '/', $parts ) ) ) . '/' : '' );

		foreach ( array( 'class', 'interface', 'trait' ) as $kind ) {
			$file = $dir . $kind . '-' . $name . '.php';
			if ( is_readable( $file ) ) {
				require_once $file;
				return;
			}
		}
	}
}
