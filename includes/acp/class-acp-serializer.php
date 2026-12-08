<?php
/**
 * Maps MuseConnect checkout sessions onto ACP checkout JSON.
 *
 * @package MuseConnect
 */

namespace MuseConnect\Acp;

use MuseConnect\Checkout\Checkout_Session;
use MuseConnect\Checkout\Status_Lifecycle;
use MuseConnect\Payments\Instrument_Sanitizer;
use MuseConnect\Settings;
use WP_REST_Response;

defined( 'ABSPATH' ) || exit;

/**
 * ACP response shaping: status map, totals, messages, and protocol Error envelopes.
 */
final class Acp_Serializer {

	public const API_VERSION = '2026-04-17';

	/**
	 * UCP status => ACP status. Only mapped values are emitted; others fall through as incomplete.
	 *
	 * @var array<string, string>
	 */
	private const STATUS_MAP = array(
		Status_Lifecycle::INCOMPLETE           => 'incomplete',
		Status_Lifecycle::READY_FOR_COMPLETE   => 'ready_for_payment',
		Status_Lifecycle::REQUIRES_ESCALATION  => 'requires_escalation',
		Status_Lifecycle::CANCELED             => 'canceled',
		Status_Lifecycle::COMPLETE_IN_PROGRESS => 'complete_in_progress',
		Status_Lifecycle::COMPLETED            => 'completed',
	);

	/**
	 * Human labels for totals[].display_text.
	 *
	 * @var array<string, string>
	 */
	private const TOTAL_LABELS = array(
		'subtotal'          => 'Subtotal',
		'items_base_amount' => 'Item(s) total',
		'items_discount'    => 'Item discount',
		'discount'          => 'Discount',
		'fulfillment'       => 'Shipping',
		'tax'               => 'Tax',
		'fee'               => 'Fee',
		'tip'               => 'Tip',
		'total'             => 'Total',
		'amount_refunded'   => 'Refunded',
	);

	/**
	 * Map a UCP session status onto an ACP status string.
	 *
	 * @param string $ucp_status Stored session status.
	 */
	public static function map_status( string $ucp_status ): string {
		return self::STATUS_MAP[ $ucp_status ] ?? 'incomplete';
	}

	/**
	 * ACP CheckoutSession resource from a stored session.
	 *
	 * @param Checkout_Session                      $session  Session.
	 * @param array<int, array<string, mixed>>|null $messages Override messages for this response only.
	 * @param string|null                           $continue_to Optional continue_url override; null uses default handoff URL rules.
	 * @return array<string, mixed>
	 */
	public static function session( Checkout_Session $session, ?array $messages = null, ?string $continue_to = null ): array {
		$currency = strtolower( '' !== $session->currency ? $session->currency : get_woocommerce_currency() );
		$payload  = array(
			'id'                  => $session->id,
			'status'              => self::map_status( $session->status ),
			'currency'            => $currency,
			'line_items'          => self::line_items( $session->line_items ),
			'totals'              => self::totals( $session->totals ),
			'fulfillment_options' => array(),
			'messages'            => self::messages( $messages ?? $session->messages ),
			'links'               => self::links(),
			'capabilities'        => new \stdClass(),
		);

		$expires = '' !== $session->expires_at ? strtotime( $session->expires_at . ' UTC' ) : false;
		if ( false !== $expires ) {
			$payload['expires_at'] = gmdate( 'Y-m-d\\TH:i:s\\Z', $expires );
		}
		if ( is_array( $session->buyer ) && $session->buyer ) {
			$payload['buyer'] = $session->buyer;
		}

		$payment_data = self::payment_data( $session->payment );
		if ( null !== $payment_data ) {
			$payload['payment_data'] = $payment_data;
		}

		$url = $continue_to;
		if ( null === $url ) {
			$url = self::continue_url( $session->id, $session->status );
		}
		if ( null !== $url && '' !== $url ) {
			$payload['continue_url'] = $url;
		}

		return $payload;
	}

	/**
	 * Protocol-level Error response (no CheckoutSession).
	 *
	 * @param int         $status  HTTP status.
	 * @param string      $type    invalid_request|processing_error|service_unavailable.
	 * @param string      $code    Machine code.
	 * @param string      $message Human message.
	 * @param string|null $param   Optional JSONPath.
	 * @param array       $extra   Extra fields (e.g. supported_versions).
	 */
	public static function error( int $status, string $type, string $code, string $message, ?string $param = null, array $extra = array() ): WP_REST_Response {
		$body = array_merge(
			array(
				'type'    => $type,
				'code'    => $code,
				'message' => $message,
			),
			$extra
		);
		if ( null !== $param && '' !== $param ) {
			$body['param'] = $param;
		}
		return new WP_REST_Response( $body, $status );
	}

	/**
	 * 400 for a missing or unsupported API-Version header.
	 *
	 * @param string $received Header value as sent (may be empty).
	 */
	public static function version_error( string $received ): WP_REST_Response {
		$extra = array( 'supported_versions' => array( self::API_VERSION ) );
		if ( '' === $received ) {
			return self::error(
				400,
				'invalid_request',
				'missing_api_version',
				__( 'API-Version header is required.', 'museconnect' ),
				null,
				$extra
			);
		}
		return self::error(
			400,
			'invalid_request',
			'unsupported_api_version',
			sprintf(
				/* translators: %s: API-Version header value */
				__( "API version '%s' is not supported", 'museconnect' ),
				$received
			),
			null,
			$extra
		);
	}

	/**
	 * Map UCP totals onto ACP {type, display_text, amount}.
	 *
	 * @param array<int, array<string, mixed>> $totals UCP totals.
	 * @return array<int, array{type: string, display_text: string, amount: int}>
	 */
	public static function totals( array $totals ): array {
		$out = array();
		foreach ( $totals as $entry ) {
			if ( ! is_array( $entry ) ) {
				continue;
			}
			$type = (string) ( $entry['type'] ?? '' );
			if ( '' === $type || ! isset( $entry['amount'] ) || ! is_numeric( $entry['amount'] ) ) {
				continue;
			}
			$label = self::TOTAL_LABELS[ $type ] ?? ucwords( str_replace( '_', ' ', $type ) );
			$out[] = array(
				'type'         => $type,
				'display_text' => $label,
				'amount'       => (int) $entry['amount'],
			);
		}
		return $out;
	}

	/**
	 * Best-effort UCP messages[] → ACP MessageInfo|MessageWarning|MessageError.
	 *
	 * @param array<int, array<string, mixed>> $messages UCP messages.
	 * @return array<int, array<string, mixed>>
	 */
	public static function messages( array $messages ): array {
		$out = array();
		foreach ( $messages as $entry ) {
			if ( ! is_array( $entry ) ) {
				continue;
			}
			$mapped = self::map_message( $entry );
			if ( null !== $mapped ) {
				$out[] = $mapped;
			}
		}
		return $out;
	}

	/**
	 * Map one UCP message.
	 *
	 * @param array<string, mixed> $entry UCP message.
	 * @return array<string, mixed>|null
	 */
	private static function map_message( array $entry ): ?array {
		$content = (string) ( $entry['content'] ?? '' );
		if ( '' === $content ) {
			return null;
		}

		$ucp_type = (string) ( $entry['type'] ?? 'error' );
		$code     = (string) ( $entry['code'] ?? '' );
		$path     = isset( $entry['path'] ) ? (string) $entry['path'] : '';
		$severity = (string) ( $entry['severity'] ?? '' );

		if ( 'warning' === $ucp_type ) {
			$message = array(
				'type'         => 'warning',
				'code'         => self::warning_code( $code ),
				'content_type' => 'plain',
				'content'      => $content,
			);
		} elseif ( 'info' === $ucp_type ) {
			$message = array(
				'type'         => 'info',
				'content_type' => 'plain',
				'content'      => $content,
			);
		} else {
			$message = array(
				'type'         => 'error',
				'code'         => self::error_code( $code ),
				'content_type' => 'plain',
				'content'      => $content,
			);
		}//end if

		$severity_map = self::map_severity( $severity );
		if ( null !== $severity_map ) {
			$message['severity'] = $severity_map['severity'];
			if ( isset( $severity_map['resolution'] ) ) {
				$message['resolution'] = $severity_map['resolution'];
			}
		}

		if ( '' !== $path ) {
			$message['param'] = self::map_path( $path );
		}

		return $message;
	}

	/**
	 * ACP MessageError codes are a closed enum; map UCP codes best-effort.
	 *
	 * @param string $code UCP code.
	 */
	private static function error_code( string $code ): string {
		$map = array(
			'out_of_stock'               => 'out_of_stock',
			'item_unavailable'           => 'not_found',
			'payment_declined'           => 'payment_declined',
			'payment_failed'             => 'payment_declined',
			'payment_required'           => 'missing',
			'requires_3ds'               => 'requires_3ds',
			'invalid_request'            => 'invalid',
			'buyer_incomplete'           => 'missing',
			'fulfillment_incomplete'     => 'missing',
			'destination_not_found'      => 'invalid',
			'not_found'                  => 'not_found',
			'agent_blocked'              => 'unsupported',
			'agent_handoff_required'     => 'intervention_required',
			'requires_buyer_review'      => 'approval_required',
			'checkout_immutable'         => 'conflict',
			'checkout_changed'           => 'conflict',
			'totals_changed'             => 'conflict',
			'complete_in_progress'       => 'conflict',
			'canceled'                   => 'expired',
			'order_failed'               => 'conflict',
			'payment_unconfirmed'        => 'requires_3ds',
			'payment_instrument_invalid' => 'invalid',
		);
		if ( isset( $map[ $code ] ) ) {
			return $map[ $code ];
		}
		$allowed = array(
			'missing',
			'invalid',
			'out_of_stock',
			'payment_declined',
			'requires_sign_in',
			'requires_3ds',
			'low_stock',
			'quantity_exceeded',
			'coupon_invalid',
			'coupon_expired',
			'minimum_not_met',
			'maximum_exceeded',
			'region_restricted',
			'age_verification_required',
			'approval_required',
			'unsupported',
			'not_found',
			'conflict',
			'rate_limited',
			'expired',
			'intervention_required',
		);
		return in_array( $code, $allowed, true ) ? $code : 'invalid';
	}

	/**
	 * ACP MessageWarning codes; unknown codes become limited_availability.
	 *
	 * @param string $code UCP or ACP code.
	 */
	private static function warning_code( string $code ): string {
		$allowed = array(
			'low_stock',
			'high_demand',
			'shipping_delay',
			'price_change',
			'expiring_promotion',
			'limited_availability',
			'discount_code_expired',
			'discount_code_invalid',
			'discount_code_already_applied',
			'discount_code_combination_disallowed',
			'discount_code_minimum_not_met',
			'discount_code_user_not_logged_in',
			'discount_code_user_ineligible',
			'discount_code_usage_limit_reached',
		);
		return in_array( $code, $allowed, true ) ? $code : 'limited_availability';
	}

	/**
	 * UCP severity → ACP severity + resolution.
	 *
	 * @param string $severity UCP severity.
	 * @return array{severity: string, resolution?: string}|null
	 */
	private static function map_severity( string $severity ): ?array {
		switch ( $severity ) {
			case 'recoverable':
				return array(
					'severity'   => 'medium',
					'resolution' => 'recoverable',
				);
			case 'requires_buyer_input':
				return array(
					'severity'   => 'high',
					'resolution' => 'requires_buyer_input',
				);
			case 'requires_buyer_review':
				return array(
					'severity'   => 'high',
					'resolution' => 'requires_buyer_review',
				);
			case 'unrecoverable':
				return array(
					'severity'   => 'critical',
					'resolution' => 'requires_buyer_review',
				);
			default:
				return null;
		}//end switch
	}

	/**
	 * Rewrite common UCP JSONPaths to ACP-ish paths.
	 *
	 * @param string $path UCP path.
	 */
	private static function map_path( string $path ): string {
		$path = str_replace( '$.payment', '$.payment_data', $path );
		$path = str_replace( '$.fulfillment', '$.fulfillment_details', $path );
		return $path;
	}

	/**
	 * Serialize UCP line_items to ACP LineItem objects.
	 *
	 * @param array<int, array<string, mixed>> $lines Stored lines.
	 * @return array<int, array<string, mixed>>
	 */
	private static function line_items( array $lines ): array {
		$out = array();
		foreach ( $lines as $line ) {
			if ( ! is_array( $line ) ) {
				continue;
			}
			$item = is_array( $line['item'] ?? null ) ? $line['item'] : array();
			$id   = (string) ( $line['id'] ?? '' );
			if ( '' === $id ) {
				$id = 'li_' . count( $out );
			}
			$entry = array(
				'id'       => $id,
				'item'     => array(
					'id' => (string) ( $item['id'] ?? '' ),
				),
				'quantity' => max( 1, (int) ( $line['quantity'] ?? 1 ) ),
				'totals'   => self::totals( is_array( $line['totals'] ?? null ) ? $line['totals'] : array() ),
			);
			if ( isset( $item['title'] ) && is_scalar( $item['title'] ) && '' !== (string) $item['title'] ) {
				$entry['name']         = (string) $item['title'];
				$entry['item']['name'] = (string) $item['title'];
			}
			if ( isset( $item['price'] ) && is_numeric( $item['price'] ) ) {
				$entry['unit_amount']         = (int) $item['price'];
				$entry['item']['unit_amount'] = (int) $item['price'];
			}
			$out[] = $entry;
		}//end foreach
		return $out;
	}

	/**
	 * Public ACP payment_data from a stored UCP payment (credentials stripped).
	 *
	 * @param array<string, mixed>|null $payment Stored payment.
	 * @return array<string, mixed>|null
	 */
	private static function payment_data( ?array $payment ): ?array {
		$view = Instrument_Sanitizer::public_view( $payment );
		if ( ! is_array( $view ) || empty( $view['instruments'] ) || ! is_array( $view['instruments'] ) ) {
			return null;
		}
		$first = $view['instruments'][0] ?? null;
		if ( ! is_array( $first ) ) {
			return null;
		}
		$out = array();
		if ( isset( $first['handler_id'] ) ) {
			$out['handler_id'] = (string) $first['handler_id'];
		}
		$instrument = array();
		if ( isset( $first['type'] ) ) {
			$instrument['type'] = (string) $first['type'];
		}
		if ( $instrument ) {
			$out['instrument'] = $instrument;
		}
		return $out ? $out : null;
	}

	/**
	 * Policy links from settings, with the same fallbacks as UCP checkout.
	 *
	 * @return array<int, array{type: string, url: string}>
	 */
	private static function links(): array {
		return Settings::response_links();
	}

	/**
	 * Handoff URL; omitted for terminal ACP statuses.
	 *
	 * @param string $id     Session id.
	 * @param string $status UCP status.
	 */
	private static function continue_url( string $id, string $status ): ?string {
		if ( Status_Lifecycle::CANCELED === $status || Status_Lifecycle::COMPLETED === $status ) {
			return null;
		}
		return home_url( '/ucp-checkout/' . $id );
	}
}
