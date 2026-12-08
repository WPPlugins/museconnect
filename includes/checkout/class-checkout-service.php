<?php
/**
 * Protocol-neutral checkout quoting: lines, totals, and confirmation-mode gating.
 *
 * @package MuseConnect
 */

namespace MuseConnect\Checkout;

use MuseConnect\Catalog\Catalog_Query;
use MuseConnect\Money;
use MuseConnect\Payments\Instrument_Sanitizer;
use MuseConnect\Security\Agent_Policy;
use WC_Product;

defined( 'ABSPATH' ) || exit;

/**
 * Builds and re-gates checkout sessions without HTTP serialization.
 */
final class Checkout_Service {

	/**
	 * Largest line quantity the checkout schema accepts (Number.MAX_SAFE_INTEGER).
	 */
	private const MAX_LINE_QUANTITY = 9007199254740991;

	/**
	 * Hard cap on how many line_items one create/update may carry (avoids unbounded cart work).
	 */
	private const MAX_LINE_ITEMS = 50;

	/**
	 * Session store.
	 *
	 * @var Session_Repository
	 */
	private Session_Repository $sessions;

	/**
	 * Status rules.
	 *
	 * @var Status_Lifecycle
	 */
	private Status_Lifecycle $lifecycle;

	/**
	 * Cart totals.
	 *
	 * @var Cart_Calculator
	 */
	private Cart_Calculator $cart;

	/**
	 * Catalog visibility.
	 *
	 * @var Catalog_Query
	 */
	private Catalog_Query $catalog;

	/**
	 * Wire collaborators.
	 *
	 * @param Session_Repository|null $sessions  Session store.
	 * @param Status_Lifecycle|null   $lifecycle Status rules.
	 * @param Cart_Calculator|null    $cart      Totals.
	 * @param Catalog_Query|null      $catalog   Visibility.
	 */
	public function __construct(
		?Session_Repository $sessions = null,
		?Status_Lifecycle $lifecycle = null,
		?Cart_Calculator $cart = null,
		?Catalog_Query $catalog = null
	) {
		$this->sessions  = $sessions ?? new Session_Repository();
		$this->lifecycle = $lifecycle ?? new Status_Lifecycle();
		$this->cart      = $cart ?? new Cart_Calculator();
		$this->catalog   = $catalog ?? new Catalog_Query();
	}

	/**
	 * Validate a body and price the purchasable lines.
	 *
	 * @param array<string, mixed> $body       Request body.
	 * @param bool                 $scan_lines Whether to scan line_items for card data (false for the stored lines).
	 * @param array|null           $policy     Agent_Policy decision for the caller, or null.
	 * @return array{session: Checkout_Session}|array{error: array<int, array<string, mixed>>}
	 */
	public function build( array $body, bool $scan_lines = true, ?array $policy = null ): array {
		$buyer       = $this->object_or_null( $body['buyer'] ?? null );
		$fulfillment = $this->object_or_null( $body['fulfillment'] ?? null );
		if ( $this->card_like( $buyer ) || $this->card_like( $fulfillment ) ) {
			return array( 'error' => array( $this->raw_card_message( null ) ) );
		}
		if ( $scan_lines && $this->card_like( $body['line_items'] ?? null ) ) {
			return array( 'error' => array( $this->raw_card_message( null ) ) );
		}

		$resolved = $this->resolve_lines( $body['line_items'] ?? null );
		if ( $resolved['all_failed'] ) {
			return array( 'error' => $resolved['messages'] );
		}

		$payment = Instrument_Sanitizer::sanitize( $this->object_or_null( $body['payment'] ?? null ) );
		if ( ! $payment['valid'] && 'card' === $payment['reason'] ) {
			return array( 'error' => array( $this->raw_card_message( null ) ) );
		}
		$dropped = (int) ( $payment['dropped'] ?? 0 );
		$payment = $payment['payment'];
		$address = $this->destination( $fulfillment, $buyer );

		$quote = $this->cart->quote( $resolved['purchasable'], $address );
		if ( $quote['failed'] ) {
			$resolved = $this->reject_unpriced( $resolved, $quote['failed'] );
			if ( $resolved['all_failed'] ) {
				return array( 'error' => $resolved['messages'] );
			}
		}

		foreach ( $quote['lines'] as $index => $line_totals ) {
			if ( isset( $resolved['line_items'][ $index ] ) ) {
				$resolved['line_items'][ $index ]['totals'] = $line_totals;
			}
		}

		$has_fulfillment = $this->has_fulfillment( $fulfillment );
		$decision        = $this->lifecycle->evaluate(
			array(
				'line_messages'              => $resolved['messages'],
				'has_buyer'                  => $this->has_buyer( $buyer ),
				'needs_fulfillment'          => $resolved['needs_fulfillment'],
				'has_fulfillment'            => $has_fulfillment,
				'unmatched_destination_path' => Address_Normalizer::unmatched_selection( $fulfillment ),
				'shipping_unavailable'       => $resolved['needs_fulfillment']
					&& $has_fulfillment
					&& ! empty( $quote['shipping_unavailable'] ),
				'agent_policy'               => $policy,
				'order_total'                => $this->total_amount( $quote['totals'] ),
				'quote_total_missing'        => ! $this->has_usable_quote_total( $quote['totals'] ),
			)
		);

		$session              = new Checkout_Session();
		$session->status      = $decision['status'];
		$session->line_items  = array_values( $resolved['line_items'] );
		$session->buyer       = $buyer;
		$session->fulfillment = $fulfillment;
		$session->payment     = $payment;
		$session->messages    = $decision['messages'];
		if ( $dropped > 0 ) {
			$session->messages[] = $this->instrument_invalid_message( $dropped );
		}
		$session->currency = get_woocommerce_currency();
		$session->totals   = $quote['totals'];

		return array( 'session' => $session );
	}

	/**
	 * Persist a status change when the store's confirmation mode no longer matches.
	 *
	 * @param Checkout_Session $session Loaded session.
	 */
	public function apply_mode( Checkout_Session $session ): Checkout_Session {
		if ( Status_Lifecycle::CANCELED === $session->status || Status_Lifecycle::INCOMPLETE === $session->status || $this->is_locked( $session->status ) || $this->is_held( $session ) ) {
			return $session;
		}

		$gated = $this->lifecycle->gate( $session->status, $session->messages, Agent_Policy::for_session( $session ) );
		if ( $gated['status'] === $session->status ) {
			return $session;
		}

		$session->status   = $gated['status'];
		$session->messages = $gated['messages'];
		return $this->persist( $session );
	}

	/**
	 * Minor-unit checkout total, or 0 when the quote has no total entry.
	 *
	 * @param array<int, array<string, mixed>> $totals UCP totals.
	 */
	public function total_amount( array $totals ): int {
		foreach ( $totals as $entry ) {
			if ( is_array( $entry ) && 'total' === ( $entry['type'] ?? '' ) && is_numeric( $entry['amount'] ?? null ) ) {
				return (int) $entry['amount'];
			}
		}
		return 0;
	}

	/**
	 * Whether the quote includes a numeric total row.
	 *
	 * @param array<int, array<string, mixed>> $totals UCP totals.
	 */
	public function has_usable_quote_total( array $totals ): bool {
		foreach ( $totals as $entry ) {
			if ( is_array( $entry ) && 'total' === ( $entry['type'] ?? '' ) ) {
				return isset( $entry['amount'] ) && is_numeric( $entry['amount'] );
			}
		}
		return false;
	}

	/**
	 * Keep associative objects; drop anything else.
	 *
	 * @param mixed $value Raw field.
	 * @return array<string, mixed>|null
	 */
	public function object_or_null( $value ): ?array {
		if ( ! is_array( $value ) || $this->is_list( $value ) ) {
			return null;
		}
		return $value;
	}

	/**
	 * True when every key is 0..n-1, the shape of a JSON array.
	 *
	 * @param array $value Array to test.
	 * @return bool
	 */
	public function is_list( array $value ): bool {
		$index = 0;
		foreach ( array_keys( $value ) as $key ) {
			if ( $key !== $index ) {
				return false;
			}
			++$index;
		}
		return true;
	}

	/**
	 * Strict card scan plus any float of 13 or more integer digits, which cannot be an id or quantity.
	 *
	 * @param mixed $value Value to scan.
	 */
	public function card_like( $value ): bool {
		return Instrument_Sanitizer::looks_like_card( $value ) || $this->has_large_float( $value );
	}

	/**
	 * Refusal for raw card-shaped input.
	 *
	 * @param string|null $path JSONPath of the offending field, when the response contains it.
	 * @return array<string, mixed>
	 */
	public function raw_card_message( ?string $path ): array {
		return Status_Lifecycle::message(
			'invalid_request',
			'unrecoverable',
			__( 'Raw card details are not accepted. Send an opaque payment instrument only.', 'museconnect' ),
			$path
		);
	}

	/**
	 * Warning that some supplied payment instruments were discarded.
	 *
	 * A warning, not an error, so it never changes the status or makes an escalation sticky.
	 *
	 * @param int $dropped Number of discarded instruments.
	 * @return array<string, mixed>
	 */
	public function instrument_invalid_message( int $dropped ): array {
		return array(
			'type'    => 'warning',
			'code'    => 'payment_instrument_invalid',
			'content' => sprintf(
				/* translators: %d: number of discarded payment instruments */
				_n(
					'%d payment instrument was ignored because it is invalid or over the limit of 10. Check id, handler_id, type and credential.',
					'%d payment instruments were ignored because they are invalid or over the limit of 10. Check id, handler_id, type and credential.',
					$dropped,
					'museconnect'
				),
				$dropped
			),
			'path'    => '$.payment.instruments',
		);
	}

	/**
	 * Classify each line item against the live catalog.
	 *
	 * @param mixed $raw line_items.
	 * @return array{line_items: array, purchasable: array, messages: array, all_failed: bool, needs_fulfillment: bool}
	 */
	private function resolve_lines( $raw ): array {
		$items = is_array( $raw ) ? array_values( $raw ) : array();
		if ( ! $items ) {
			return array(
				'line_items'        => array(),
				'purchasable'       => array(),
				'messages'          => array(
					Status_Lifecycle::message(
						'item_unavailable',
						'unrecoverable',
						__( 'At least one line item is required.', 'museconnect' ),
						'$.line_items'
					),
				),
				'all_failed'        => true,
				'needs_fulfillment' => false,
			);
		}

		/**
		 * Filters how many line_items one checkout create/update may carry.
		 *
		 * @since 0.1.0
		 *
		 * @param int $max Maximum line items. Default 50. Values below 1 are treated as 1.
		 */
		$max_lines = max( 1, (int) apply_filters( 'museconnect_max_line_items', self::MAX_LINE_ITEMS ) );
		if ( count( $items ) > $max_lines ) {
			return array(
				'line_items'        => array(),
				'purchasable'       => array(),
				'messages'          => array(
					Status_Lifecycle::message(
						'invalid_request',
						'unrecoverable',
						sprintf(
							/* translators: %d: maximum number of line items */
							__( 'At most %d line items are allowed per checkout request.', 'museconnect' ),
							$max_lines
						),
						'$.line_items'
					),
				),
				'all_failed'        => true,
				'needs_fulfillment' => false,
			);
		}

		$parsed_lines    = array();
		$quantity_errors = array();
		foreach ( $items as $index => $item ) {
			$parsed = $this->parse_line( $item );
			if ( '' !== $parsed['error'] ) {
				$quantity_errors[] = Status_Lifecycle::message(
					'invalid_request',
					'unrecoverable',
					$parsed['error'],
					'$.line_items[' . $index . '].quantity'
				);
				continue;
			}
			$parsed_lines[ $index ] = $parsed;
		}
		if ( $quantity_errors ) {
			return array(
				'line_items'        => array(),
				'purchasable'       => array(),
				'messages'          => $quantity_errors,
				'all_failed'        => true,
				'needs_fulfillment' => false,
			);
		}

		$currency          = get_woocommerce_currency();
		$line_items        = array();
		$purchasable       = array();
		$messages          = array();
		$needs_fulfillment = false;
		$failures          = 0;

		foreach ( $parsed_lines as $index => $parsed ) {
			$item    = $items[ $index ];
			$product = $this->visible_product( $parsed['id'] );

			$line_items[ $index ] = $this->line_item( $index, $item, $parsed, $product, $currency );

			if ( ! $product instanceof WC_Product || ! $product->is_purchasable() ) {
				++$failures;
				$messages[] = Status_Lifecycle::message(
					'item_unavailable',
					'unrecoverable',
					sprintf(
						/* translators: %s: catalog item id */
						__( 'Item is not available: %s', 'museconnect' ),
						$parsed['id']
					),
					'$.line_items[' . $index . '].item.id'
				);
				continue;
			}

			if ( ! $product->is_in_stock() || ! $product->has_enough_stock( $parsed['quantity'] ) ) {
				++$failures;
				$messages[] = Status_Lifecycle::message(
					'out_of_stock',
					'recoverable',
					sprintf(
						/* translators: %s: catalog item id */
						__( 'Item is out of stock: %s', 'museconnect' ),
						$parsed['id']
					),
					'$.line_items[' . $index . '].quantity'
				);
				continue;
			}

			if ( ! $product->is_virtual() ) {
				$needs_fulfillment = true;
			}
			$purchasable[] = array(
				'product'  => $product,
				'quantity' => $parsed['quantity'],
				'index'    => $index,
			);
		}//end foreach

		if ( 0 === count( $purchasable ) ) {
			foreach ( $messages as &$message ) {
				$message['severity'] = 'unrecoverable';
			}
			unset( $message );
		} elseif ( $failures > 0 ) {
			foreach ( $messages as &$message ) {
				if ( 'unrecoverable' === ( $message['severity'] ?? '' ) ) {
					$message['severity'] = 'recoverable';
				}
			}
			unset( $message );
		}

		return array(
			'line_items'        => $line_items,
			'purchasable'       => $purchasable,
			'messages'          => $messages,
			'all_failed'        => count( $purchasable ) === 0,
			'needs_fulfillment' => $needs_fulfillment,
		);
	}

	/**
	 * Normalize one requested line.
	 *
	 * A missing, non-integer, non-positive, or oversized quantity is an error.
	 * The caller rejects the whole request so nothing is stored.
	 *
	 * @param mixed $item Raw line.
	 * @return array{id: string, quantity: int, error: string}
	 */
	private function parse_line( $item ): array {
		$record  = is_array( $item ) ? $item : array();
		$nested  = is_array( $record['item'] ?? null ) ? $record['item'] : array();
		$id      = trim( (string) ( $nested['id'] ?? '' ) );
		$invalid = __( 'Quantity must be at least 1.', 'museconnect' );
		if ( ! array_key_exists( 'quantity', $record ) ) {
			return array(
				'id'       => $id,
				'quantity' => 0,
				'error'    => __( 'Quantity is required.', 'museconnect' ),
			);
		}
		$raw = $record['quantity'];
		if ( is_int( $raw ) ) {
			if ( $raw > self::MAX_LINE_QUANTITY ) {
				return array(
					'id'       => $id,
					'quantity' => 0,
					'error'    => __( 'Quantity is too large.', 'museconnect' ),
				);
			}
			if ( $raw >= 1 ) {
				return array(
					'id'       => $id,
					'quantity' => $raw,
					'error'    => '',
				);
			}
		} elseif ( is_string( $raw ) && ctype_digit( $raw ) && strlen( $raw ) <= 9 ) {
			$qty = (int) $raw;
			if ( $qty >= 1 ) {
				return array(
					'id'       => $id,
					'quantity' => $qty,
					'error'    => '',
				);
			}
		}//end if
		return array(
			'id'       => $id,
			'quantity' => 0,
			'error'    => $invalid,
		);
	}

	/**
	 * A published, visible, purchasable product or variation.
	 *
	 * @param string $id Catalog item id.
	 */
	private function visible_product( string $id ): ?WC_Product {
		if ( '' === $id || ! ctype_digit( $id ) ) {
			return null;
		}
		$product = wc_get_product( (int) $id );
		if ( ! $product instanceof WC_Product || $product->is_type( 'variable' ) ) {
			return null;
		}
		if ( ! $this->catalog->is_visible( $product ) ) {
			return null;
		}
		if ( 'publish' !== $product->get_status() ) {
			return null;
		}
		return $product;
	}

	/**
	 * Turn cart-rejected lines into messages and drop them from the priced set.
	 *
	 * @param array{line_items: array, purchasable: array, messages: array, all_failed: bool, needs_fulfillment: bool} $resolved Resolved lines.
	 * @param array<int, int>                                                                                          $failed   Request indexes WooCommerce refused.
	 * @return array{line_items: array, purchasable: array, messages: array, all_failed: bool, needs_fulfillment: bool}
	 */
	private function reject_unpriced( array $resolved, array $failed ): array {
		$failed_lookup = array_fill_keys( $failed, true );
		foreach ( $failed as $index ) {
			$resolved['messages'][] = Status_Lifecycle::message(
				'out_of_stock',
				'recoverable',
				__( 'Item could not be added at the requested quantity.', 'museconnect' ),
				'$.line_items[' . $index . '].quantity'
			);
		}

		$purchasable       = array();
		$needs_fulfillment = false;
		foreach ( $resolved['purchasable'] as $line ) {
			if ( isset( $failed_lookup[ $line['index'] ] ) ) {
				continue;
			}
			$purchasable[] = $line;
			if ( ! $line['product']->is_virtual() ) {
				$needs_fulfillment = true;
			}
		}

		$resolved['purchasable']       = $purchasable;
		$resolved['needs_fulfillment'] = $needs_fulfillment;
		$resolved['all_failed']        = ! $purchasable;
		if ( $resolved['all_failed'] ) {
			foreach ( $resolved['messages'] as &$message ) {
				$message['severity'] = 'unrecoverable';
			}
			unset( $message );
		}

		return $resolved;
	}

	/**
	 * Response line item. Title, unit price, and totals are required by the checkout schema.
	 *
	 * @param int             $index    Request index.
	 * @param mixed           $raw      Original line, used to echo an update id.
	 * @param array           $parsed   Normalized id and quantity.
	 * @param WC_Product|null $product  Resolved product, when the catalog knows it.
	 * @param string          $currency Store currency.
	 * @return array<string, mixed>
	 */
	private function line_item( int $index, $raw, array $parsed, ?WC_Product $product, string $currency ): array {
		$line_id = '';
		if ( is_array( $raw ) && isset( $raw['id'] ) && is_scalar( $raw['id'] ) ) {
			$line_id = sanitize_text_field( (string) $raw['id'] );
		}
		if ( '' === $line_id ) {
			$line_id = 'li_' . $index;
		}

		return array(
			'id'       => $line_id,
			'item'     => array(
				'id'    => $parsed['id'],
				'title' => $product instanceof WC_Product ? $product->get_name() : __( 'Unavailable', 'museconnect' ),
				'price' => $product instanceof WC_Product ? Money::to_minor( (string) $product->get_price(), $currency ) : 0,
			),
			'quantity' => $parsed['quantity'],
			'totals'   => array(
				array(
					'type'   => 'subtotal',
					'amount' => 0,
				),
				array(
					'type'   => 'total',
					'amount' => 0,
				),
			),
		);
	}

	/**
	 * Address used for tax and shipping: fulfillment, then buyer.
	 *
	 * @param array<string, mixed>|null $fulfillment Fulfillment object.
	 * @param array<string, mixed>|null $buyer       Buyer object.
	 * @return array<string, mixed>|null
	 */
	private function destination( ?array $fulfillment, ?array $buyer ): ?array {
		return Address_Normalizer::destination( $fulfillment, $buyer );
	}

	/**
	 * Buyer email is the field Update Checkout can supply in-band.
	 *
	 * @param array<string, mixed>|null $buyer Buyer object.
	 */
	private function has_buyer( ?array $buyer ): bool {
		return '' !== Address_Normalizer::buyer( $buyer )['email'];
	}

	/**
	 * A shipping destination address counts as collected fulfillment.
	 *
	 * @param array<string, mixed>|null $fulfillment Fulfillment object.
	 */
	private function has_fulfillment( ?array $fulfillment ): bool {
		return null !== Address_Normalizer::fulfillment_address( $fulfillment );
	}

	/**
	 * Whether a decoded value holds a non-integer JSON number of 13 or more digits.
	 *
	 * @param mixed $value Value.
	 */
	private function has_large_float( $value ): bool {
		if ( is_array( $value ) ) {
			foreach ( $value as $child ) {
				if ( $this->has_large_float( $child ) ) {
					return true;
				}
			}
			return false;
		}
		return is_float( $value ) && abs( $value ) >= 1.0e12;
	}

	/**
	 * Store a status change unless the row got locked meanwhile; then return the row as it is.
	 *
	 * @param Checkout_Session $session Changed session.
	 */
	private function persist( Checkout_Session $session ): Checkout_Session {
		if ( $this->sessions->save_unless_locked( $session ) ) {
			return $session;
		}
		return $this->sessions->find( $session->id ) ?? $session;
	}

	/**
	 * Whether the session is a requires_escalation hold on a live order (a payment awaiting buyer action).
	 *
	 * @param Checkout_Session $session Loaded session.
	 */
	private function is_held( Checkout_Session $session ): bool {
		return Status_Lifecycle::REQUIRES_ESCALATION === $session->status && (bool) $session->order_id;
	}

	/**
	 * True for statuses that must not be expired, re-gated, or mutated.
	 *
	 * @param string $status Session status.
	 */
	private function is_locked( string $status ): bool {
		return Status_Lifecycle::COMPLETED === $status || Status_Lifecycle::COMPLETE_IN_PROGRESS === $status;
	}
}
