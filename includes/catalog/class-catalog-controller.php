<?php
/**
 * REST routes for the UCP catalog capability.
 *
 * @package MuseConnect
 */

namespace MuseConnect\Catalog;

use MuseConnect\Discovery\Manifest_Builder;
use MuseConnect\Plugin;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * POST /catalog/search, /catalog/lookup, and /catalog/product.
 */
final class Catalog_Controller {

	public const SEARCH_CAPABILITY = 'dev.ucp.shopping.catalog.search';

	public const LOOKUP_CAPABILITY = 'dev.ucp.shopping.catalog.lookup';

	/**
	 * Query service.
	 *
	 * @var Catalog_Query
	 */
	private Catalog_Query $query;

	/**
	 * Wire the query service.
	 *
	 * @param Catalog_Query|null $query Query instance. A default is created when omitted.
	 */
	public function __construct( ?Catalog_Query $query = null ) {
		$this->query = $query ?? new Catalog_Query();
	}

	/**
	 * Register the three catalog routes. Public and read-only.
	 */
	public function register_routes(): void {
		add_filter( 'rest_pre_dispatch', array( $this, 'intercept_invalid_json' ), 10, 3 );

		$routes = array(
			'/catalog/search'  => 'search',
			'/catalog/lookup'  => 'lookup',
			'/catalog/product' => 'product',
		);
		foreach ( $routes as $route => $callback ) {
			register_rest_route(
				Plugin::REST_NAMESPACE,
				$route,
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, $callback ),
					// Public on purpose: agents discover and browse the store catalog without auth.
					'permission_callback' => '__return_true',
				)
			);
		}
	}

	/**
	 * POST /catalog/search.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 */
	public function search( WP_REST_Request $request ): WP_REST_Response {
		return $this->dispatch( $request, self::SEARCH_CAPABILITY, 'search' );
	}

	/**
	 * POST /catalog/lookup.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 */
	public function lookup( WP_REST_Request $request ): WP_REST_Response {
		return $this->dispatch( $request, self::LOOKUP_CAPABILITY, 'lookup' );
	}

	/**
	 * POST /catalog/product.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 */
	public function product( WP_REST_Request $request ): WP_REST_Response {
		$body = $this->json_body( $request );
		if ( $body instanceof WP_REST_Response ) {
			return $body;
		}

		$limited = Catalog_Rate_Limiter::acquire( $request );
		if ( $limited instanceof WP_REST_Response ) {
			return $limited;
		}

		$result = $this->query->get_product( $body );
		if ( isset( $result['error'] ) ) {
			return $this->transport( $result['error']['code'], $result['error']['content'] );
		}
		if ( isset( $result['not_found'] ) ) {
			return $this->not_found( (string) $result['not_found'] );
		}

		return new WP_REST_Response( $this->success( self::LOOKUP_CAPABILITY, $result['payload'] ), 200 );
	}

	/**
	 * Return UCP-shaped transport errors for malformed JSON before WP core parses the body.
	 *
	 * @param mixed           $result  Response to short-circuit, or null to continue.
	 * @param WP_REST_Server  $server  REST server instance.
	 * @param WP_REST_Request $request Incoming request.
	 * @return mixed
	 */
	public function intercept_invalid_json( $result, $server, $request ) {
		if ( ! $request instanceof WP_REST_Request || 'POST' !== $request->get_method() ) {
			return $result;
		}

		$prefix = '/' . Plugin::REST_NAMESPACE . '/catalog/';
		if ( ! str_starts_with( (string) $request->get_route(), $prefix ) ) {
			return $result;
		}

		$content_type = $request->get_content_type();
		$mime         = is_array( $content_type ) ? (string) ( $content_type['value'] ?? '' ) : '';
		if ( ! str_contains( strtolower( $mime ), 'application/json' ) ) {
			return $result;
		}

		$raw = (string) $request->get_body();
		if ( '' === $raw ) {
			return $result;
		}

		json_decode( $raw );
		if ( JSON_ERROR_NONE !== json_last_error() ) {
			return new WP_REST_Response(
				array(
					'code'    => 'invalid_request',
					'content' => __( 'Request body must be a JSON object.', 'museconnect' ),
				),
				400
			);
		}

		return $result;
	}

	/**
	 * Parse the body, run a query method, and wrap a success envelope.
	 *
	 * @param WP_REST_Request $request    Incoming request.
	 * @param string          $capability Capability advertised on success.
	 * @param string          $method     Catalog_Query method, search or lookup.
	 */
	private function dispatch( WP_REST_Request $request, string $capability, string $method ): WP_REST_Response {
		$body = $this->json_body( $request );
		if ( $body instanceof WP_REST_Response ) {
			return $body;
		}

		$limited = Catalog_Rate_Limiter::acquire( $request );
		if ( $limited instanceof WP_REST_Response ) {
			return $limited;
		}

		$result = $this->query->$method( $body );
		if ( isset( $result['error'] ) ) {
			return $this->transport( $result['error']['code'], $result['error']['content'] );
		}

		return new WP_REST_Response( $this->success( $capability, $result['payload'] ), 200 );
	}

	/**
	 * Decode a JSON object body. Transport failures carry no ucp envelope.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return array<string, mixed>|WP_REST_Response
	 */
	private function json_body( WP_REST_Request $request ) {
		$raw = (string) $request->get_body();
		if ( '' === $raw ) {
			return array();
		}
		$data = json_decode( $raw, true );
		if ( ! is_array( $data ) ) {
			return $this->transport( 'invalid_request', __( 'Request body must be a JSON object.', 'museconnect' ) );
		}
		return $data;
	}

	/**
	 * Success envelope advertising one capability version.
	 *
	 * @param string $capability Capability name.
	 * @param array  $payload    Response fields besides ucp.
	 * @return array
	 */
	private function success( string $capability, array $payload ): array {
		return array_merge(
			array(
				'ucp' => array(
					'version'      => Manifest_Builder::UCP_VERSION,
					'capabilities' => array(
						$capability => array(
							array( 'version' => Manifest_Builder::UCP_VERSION ),
						),
					),
				),
			),
			$payload
		);
	}

	/**
	 * HTTP 200 application error for an unknown get-product id.
	 *
	 * @param string $id Requested id.
	 */
	private function not_found( string $id ): WP_REST_Response {
		return new WP_REST_Response(
			array(
				'ucp'      => array(
					'version' => Manifest_Builder::UCP_VERSION,
					'status'  => 'error',
				),
				'messages' => array(
					array(
						'type'     => 'error',
						'code'     => 'not_found',
						'severity' => 'unrecoverable',
						'content'  => sprintf(
							/* translators: %s: product id */
							__( 'Product not found: %s', 'museconnect' ),
							$id
						),
					),
				),
			),
			200
		);
	}

	/**
	 * HTTP 400 without a ucp envelope.
	 *
	 * @param string $code    Machine code.
	 * @param string $content Human-readable explanation.
	 */
	private function transport( string $code, string $content ): WP_REST_Response {
		return new WP_REST_Response(
			array(
				'code'    => $code,
				'content' => $content,
			),
			400
		);
	}
}
