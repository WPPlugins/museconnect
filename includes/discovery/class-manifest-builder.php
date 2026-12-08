<?php
/**
 * Builds the /.well-known/ucp business profile.
 *
 * @package MuseConnect
 */

namespace MuseConnect\Discovery;

use MuseConnect\Plugin;
use MuseConnect\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Assembles the UCP manifest at request time.
 */
final class Manifest_Builder {

	public const UCP_VERSION = '2026-08-25';

	/**
	 * Build the manifest array, ready for wp_json_encode().
	 *
	 * Signing keys go in the top-level `keys` array (sibling of `ucp`), only when there are any.
	 *
	 * @return array{ucp: array<string, mixed>, keys?: array<int, array<string, string>>}
	 */
	public function build(): array {
		$manifest = array(
			'ucp' => array(
				'version'          => self::UCP_VERSION,
				'services'         => $this->services(),
				'capabilities'     => $this->capabilities(),
				'payment_handlers' => $this->payment_handlers(),
			),
		);

		$keys = $this->signing_keys();
		if ( $keys ) {
			$manifest['keys'] = $keys;
		}

		return $manifest;
	}

	/**
	 * Base URL for versioned ucp.dev documents.
	 */
	private function spec_base(): string {
		return 'https://ucp.dev/' . self::UCP_VERSION . '/';
	}

	/**
	 * REST base URL for this site's UCP namespace (respects permalink / REST prefix settings).
	 */
	private function rest_endpoint(): string {
		return untrailingslashit( rest_url( Plugin::REST_NAMESPACE ) );
	}

	/**
	 * Service bindings.
	 *
	 * @return array<string, array<int, array<string, string>>>
	 */
	private function services(): array {
		return array(
			'dev.ucp.shopping' => array(
				array(
					'version'   => self::UCP_VERSION,
					'spec'      => $this->spec_base() . 'specification/overview',
					'transport' => 'rest',
					'schema'    => $this->spec_base() . 'services/shopping/rest.openapi.json',
					'endpoint'  => $this->rest_endpoint(),
				),
			),
		);
	}

	/**
	 * Capabilities this store supports.
	 *
	 * @return array<string, array<int, array<string, mixed>>>
	 */
	private function capabilities(): array {
		$capabilities = array(
			'dev.ucp.shopping.catalog.search' => array( 'shopping/catalog/search', 'catalog_search' ),
			'dev.ucp.shopping.catalog.lookup' => array( 'shopping/catalog/lookup', 'catalog_lookup' ),
			'dev.ucp.shopping.checkout'       => array( 'shopping/checkout', 'checkout' ),
		);

		$out = array();
		foreach ( $capabilities as $name => list( $spec, $schema ) ) {
			$out[ $name ] = array(
				array(
					'version' => self::UCP_VERSION,
					'spec'    => $this->spec_base() . 'specification/' . $spec,
					'schema'  => $this->spec_base() . 'schemas/shopping/' . $schema . '.json',
				),
			);
		}

		if ( Settings::get( 'ap2_enabled' ) ) {
			$out['dev.ucp.common.payment.ap2_mandate'] = array(
				array(
					'version' => self::UCP_VERSION,
					'spec'    => $this->spec_base() . 'specification/payment/extensions/ap2-mandates',
					'schema'  => $this->spec_base() . 'schemas/common/payment_ap2_mandate.json',
					'extends' => 'dev.ucp.shopping.checkout',
					'config'  => array(
						'vp_formats_supported' => array(
							'dc+sd-jwt' => new \stdClass(),
						),
					),
				),
			);
		}

		return $out;
	}

	/**
	 * Payment handlers, supplied by payment bridges via filter. Empty encodes as {}.
	 *
	 * @return array<string, mixed>|\stdClass
	 */
	private function payment_handlers() {
		/**
		 * Filters the payment handlers advertised in the manifest, keyed by handler name.
		 *
		 * @since 0.1.0
		 *
		 * @param array $handlers Handler name => list of handler declarations.
		 */
		$handlers = apply_filters( 'museconnect_payment_handlers', array() );
		return self::normalize_handler_map( $handlers );
	}

	/**
	 * Public signing keys (JWKs), supplied via filter.
	 *
	 * @return array<int, array<string, string>>
	 */
	private function signing_keys(): array {
		/**
		 * Filters the public JWKs advertised in the manifest.
		 *
		 * @since 0.1.0
		 *
		 * @param array $keys List of public JWKs.
		 */
		$keys = apply_filters( 'museconnect_signing_keys', array() );
		return $this->normalize_jwks( $keys );
	}

	/**
	 * Handler map as an object when empty, so the manifest emits {}.
	 *
	 * @param mixed $handlers Filter return value.
	 * @return array<string, mixed>|\stdClass
	 */
	public static function normalize_handler_map( $handlers ) {
		if ( $handlers instanceof \stdClass ) {
			$handlers = (array) $handlers;
		}
		if ( ! is_array( $handlers ) || ! $handlers ) {
			return new \stdClass();
		}
		$out = array();
		foreach ( $handlers as $key => $value ) {
			if ( ! is_string( $key ) || '' === $key ) {
				continue;
			}
			$out[ $key ] = $value;
		}
		return $out ? $out : new \stdClass();
	}

	/**
	 * Public JWKs as a list. A single JWK object is wrapped.
	 *
	 * @param mixed $keys Filter return value.
	 * @return array<int, array<string, string>>
	 */
	private function normalize_jwks( $keys ): array {
		if ( empty( $keys ) ) {
			return array();
		}
		if ( is_array( $keys ) && isset( $keys['kty'] ) ) {
			return array( $this->public_jwk( $keys ) );
		}
		if ( ! is_array( $keys ) ) {
			return array();
		}
		$out = array();
		foreach ( $keys as $key ) {
			if ( is_array( $key ) && isset( $key['kty'] ) ) {
				$out[] = $this->public_jwk( $key );
			}
		}
		return array_values( $out );
	}

	/**
	 * Public JWK members only, in the order the merchant supplied them.
	 *
	 * @param array<string, mixed> $key One JWK.
	 * @return array<string, string>
	 */
	private function public_jwk( array $key ): array {
		$allowed = array(
			'kty' => true,
			'crv' => true,
			'x'   => true,
			'y'   => true,
			'n'   => true,
			'e'   => true,
			'kid' => true,
			'alg' => true,
			'use' => true,
		);
		$public  = array();
		foreach ( $key as $field => $value ) {
			if ( ! is_string( $field ) || ! isset( $allowed[ $field ] ) || ! is_scalar( $value ) ) {
				continue;
			}
			$public[ $field ] = (string) $value;
		}
		return $public;
	}
}
