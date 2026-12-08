<?php
/**
 * Serves /.well-known/ucp ahead of WordPress routing.
 *
 * @package MuseConnect
 */

namespace MuseConnect\Discovery;

use MuseConnect\Security\Signing_Keys;

defined( 'ABSPATH' ) || exit;

/**
 * Handles requests for the UCP discovery manifest.
 */
final class Well_Known_Controller {

	private const PATH = '/.well-known/ucp';

	private const ALLOWED_METHODS = 'GET, HEAD, OPTIONS';

	/**
	 * Serve the manifest and exit when the request targets /.well-known/ucp.
	 */
	public static function handle_request(): void {
		$uri  = isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
		$path = wp_parse_url( $uri, PHP_URL_PATH );

		if ( ! is_string( $path ) || ! self::is_ucp_path( $path ) ) {
			return;
		}

		$method   = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';
		$response = self::response_for( $method );

		status_header( $response['status'] );
		self::send_headers( $response['headers'] );
		echo $response['body']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON response body.
		exit;
	}

	/**
	 * Status, headers, and body for a request to the manifest URL.
	 *
	 * @param string $method Upper-case HTTP method.
	 * @return array{status:int, headers:array<string, string>, body:string}
	 */
	public static function response_for( string $method ): array {
		if ( 'OPTIONS' === $method ) {
			return array(
				'status'  => 204,
				'headers' => self::cors_headers() + array( 'Access-Control-Allow-Methods' => self::ALLOWED_METHODS ),
				'body'    => '',
			);
		}

		if ( 'GET' !== $method && 'HEAD' !== $method ) {
			return array(
				'status'  => 405,
				'headers' => array(
					'Allow'         => self::ALLOWED_METHODS,
					'Cache-Control' => 'no-store',
				) + self::cors_headers(),
				'body'    => '',
			);
		}

		if ( 'GET' === $method ) {
			Signing_Keys::ensure_generated();
		}

		return array(
			'status'  => 200,
			'headers' => self::headers(),
			'body'    => 'HEAD' === $method ? '' : (string) wp_json_encode( ( new Manifest_Builder() )->build() ),
		);
	}

	/**
	 * Whether a URL path is this site's /.well-known/ucp (trailing slash allowed).
	 *
	 * @param string $path Request path, without query string.
	 */
	public static function is_ucp_path( string $path ): bool {
		$home_path = wp_parse_url( home_url(), PHP_URL_PATH );
		$home_path = is_string( $home_path ) ? untrailingslashit( $home_path ) : '';

		return untrailingslashit( $path ) === $home_path . self::PATH;
	}

	/**
	 * Response headers for the manifest.
	 *
	 * @return array<string, string>
	 */
	public static function headers(): array {
		return array(
			'Content-Type'  => 'application/json; charset=utf-8',
			'Cache-Control' => 'public, max-age=300',
		) + self::cors_headers();
	}

	/**
	 * CORS headers; the manifest is public.
	 *
	 * @return array<string, string>
	 */
	private static function cors_headers(): array {
		return array(
			'Access-Control-Allow-Origin' => '*',
		);
	}

	/**
	 * Emit headers.
	 *
	 * @param array<string, string> $headers Header name => value.
	 */
	private static function send_headers( array $headers ): void {
		foreach ( $headers as $name => $value ) {
			header( $name . ': ' . $value );
		}
	}
}
