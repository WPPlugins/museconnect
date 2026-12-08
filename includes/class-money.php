<?php
/**
 * ISO 4217 minor-unit money conversion shared by catalog and checkout.
 *
 * @package MuseConnect
 */

namespace MuseConnect;

defined( 'ABSPATH' ) || exit;

/**
 * Converts store amounts into UCP price objects.
 */
final class Money {

	/**
	 * Currencies with exponent 0.
	 *
	 * @var string[]
	 */
	private const ZERO_DECIMAL = array(
		'BIF',
		'CLP',
		'DJF',
		'GNF',
		'ISK',
		'JPY',
		'KMF',
		'KRW',
		'PYG',
		'RWF',
		'UGX',
		'UYI',
		'VND',
		'VUV',
		'XAF',
		'XOF',
		'XPF',
	);

	/**
	 * Currencies with exponent 3.
	 *
	 * @var string[]
	 */
	private const THREE_DECIMAL = array(
		'BHD',
		'IQD',
		'JOD',
		'KWD',
		'LYD',
		'OMR',
		'TND',
	);

	/**
	 * Currencies with exponent 4.
	 *
	 * @var string[]
	 */
	private const FOUR_DECIMAL = array(
		'CLF',
		'UYW',
	);

	/**
	 * ISO 4217 exponent. Ignores the store's display-decimal setting.
	 *
	 * @param string $currency ISO currency code.
	 */
	public static function exponent( string $currency ): int {
		$currency = strtoupper( $currency );
		if ( in_array( $currency, self::ZERO_DECIMAL, true ) ) {
			return 0;
		}
		if ( in_array( $currency, self::THREE_DECIMAL, true ) ) {
			return 3;
		}
		if ( in_array( $currency, self::FOUR_DECIMAL, true ) ) {
			return 4;
		}
		return 2;
	}

	/**
	 * Integer minor units, rounded half-up once.
	 *
	 * @param int|float|string $amount   Major-unit amount.
	 * @param string           $currency ISO currency code.
	 * @throws \OverflowException When the scaled amount is not finite.
	 */
	public static function to_minor( $amount, string $currency ): int {
		if ( is_string( $amount ) ) {
			$amount = trim( $amount );
		}
		$scaled   = (float) $amount;
		$exponent = self::exponent( $currency );
		if ( $exponent > 0 ) {
			$scaled *= 10 ** $exponent;
		}
		if ( ! is_finite( $scaled ) ) {
			throw new \OverflowException( 'Amount is out of range.' );
		}
		if ( $scaled > PHP_INT_MAX ) {
			return PHP_INT_MAX;
		}
		if ( $scaled < PHP_INT_MIN ) {
			return PHP_INT_MIN;
		}
		return (int) round( $scaled, 0, PHP_ROUND_HALF_UP );
	}

	/**
	 * UCP price object.
	 *
	 * @param int|float|string $amount   Major-unit amount.
	 * @param string           $currency ISO currency code.
	 * @return array{amount: int, currency: string}
	 */
	public static function price( $amount, string $currency ): array {
		$currency = strtoupper( $currency );
		return array(
			'amount'   => self::to_minor( $amount, $currency ),
			'currency' => $currency,
		);
	}
}
