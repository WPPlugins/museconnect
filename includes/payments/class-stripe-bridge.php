<?php
/**
 * Payment bridge for the WooCommerce Stripe Gateway.
 *
 * @package MuseConnect
 */

namespace MuseConnect\Payments;

use MuseConnect\Settings;
use Throwable;
use WC_Order;

defined( 'ABSPATH' ) || exit;

/**
 * Charges a pending order by calling the Stripe gateway's own process_payment().
 * No Stripe SDK or API calls are made here; only an opaque pm_ id is handled.
 */
class Stripe_Bridge implements Payment_Bridge, Configurable_Handler {

	private const GATEWAY_ID = 'stripe';

	/**
	 * Live-mode PaymentMethod ids (alphanumeric after pm_ only).
	 */
	private const PM_PATTERN_LIVE = '/\Apm_[A-Za-z0-9]{1,250}\z/';

	/**
	 * Test-mode PaymentMethod ids — allows underscores so Stripe documented
	 * fixtures (pm_card_visa, pm_card_authenticationRequired, …) work.
	 */
	private const PM_PATTERN_TEST = '/\Apm_[A-Za-z0-9_]{1,250}\z/';

	/**
	 * WooCommerce Stripe Gateway versions this bridge calls into.
	 * 11.1.0 is the release the bridge was exercised against; the next major is untested.
	 */
	private const STRIPE_PLUGIN_MIN = '11.1.0';

	private const STRIPE_PLUGIN_MAX = '12.0.0';

	/**
	 * Failure context captured from the gateway's error action during a charge.
	 *
	 * @var array{message:string,decline:bool}|null
	 */
	private ?array $captured_error = null;

	/**
	 * Idempotency key base for the charge in progress.
	 *
	 * @var string
	 */
	private string $active_attempt_key = '';

	/**
	 * Bridge id; the declared handler name when one is configured, else "stripe".
	 */
	public function get_id(): string {
		$handler = $this->handler_declaration();
		return '' !== $handler['name'] ? $handler['name'] : self::GATEWAY_ID;
	}

	/**
	 * WooCommerce gateway id.
	 */
	public function get_gateway_id(): string {
		return self::GATEWAY_ID;
	}

	/**
	 * Gateway enabled, keyed, and a complete handler declaration is configured.
	 * Without a verified handler declaration the manifest advertises nothing.
	 */
	public function is_available(): bool {
		if ( '' !== $this->version_failure() ) {
			return false;
		}
		$gateway = $this->gateway();
		if ( null === $gateway || 'yes' !== ( $gateway->enabled ?? '' ) ) {
			return false;
		}
		if ( empty( $gateway->secret_key ) || empty( $gateway->publishable_key ) ) {
			return false;
		}

		$handler = $this->handler_declaration();
		return '' !== $handler['name'] && '' !== $handler['id'] && '' !== $handler['version']
			&& '' !== $handler['spec'] && '' !== $handler['schema'];
	}

	/**
	 * Manifest declaration for the handler, without its name (the manifest key).
	 *
	 * @return array<string,mixed>
	 */
	public function describe_handler(): array {
		$handler     = $this->handler_declaration();
		$declaration = array(
			'id'      => $handler['id'],
			'version' => $handler['version'],
			'spec'    => $handler['spec'],
			'schema'  => $handler['schema'],
		);
		if ( ! empty( $handler['config'] ) ) {
			$declaration['config'] = $handler['config'];
		}
		return $declaration;
	}

	/**
	 * Only Stripe PaymentMethod ids are accepted.
	 *
	 * @param array<string,mixed> $instrument Instrument from payment.instruments[].
	 */
	public function supports_instrument( array $instrument ): bool {
		return null !== $this->payment_method_id( $instrument );
	}

	/**
	 * Charge the pending order through the gateway.
	 *
	 * @param WC_Order            $order       Pending order.
	 * @param array<string,mixed> $instrument  Opaque instrument.
	 * @param string              $attempt_key Stable key for this attempt.
	 */
	public function charge( WC_Order $order, array $instrument, string $attempt_key ): Charge_Result {
		$pm_id   = $this->payment_method_id( $instrument );
		$gateway = $this->gateway();
		if ( null === $pm_id ) {
			return Charge_Result::error( 'invalid_instrument', 'Unsupported payment instrument.' );
		}
		if ( null === $gateway || ! $this->is_available() ) {
			return Charge_Result::error( 'gateway_unavailable', 'Payment gateway is not available.' );
		}

		$order->set_payment_method( $gateway );
		$order->save();

		$this->captured_error     = null;
		$this->active_attempt_key = $attempt_key;
		$capture                  = function ( $exception ): void {
			$this->capture_error( $exception );
		};
		$key_filter               = function ( $key, $request ) {
			return $this->scope_idempotency_key( $key, $request );
		};

		add_action( 'wc_gateway_stripe_process_payment_error', $capture );
		add_filter( 'wc_stripe_idempotency_key', $key_filter, 10, 2 );
		// Why $_POST is replaced (for reviewers):
		// WooCommerce Stripe's process_payment() takes no payment-method argument; it reads
		// payment_method and wc-stripe-payment-method from $_POST. This REST charge is not a browser
		// form, so those keys are supplied here. While the gateway runs, $_POST holds exactly two
		// values, $_GET is empty, and $_REQUEST matches $_POST — nothing else the agent sent
		// reaches the gateway. Originals are restored in finally. $pm_id already matched the pm_… pattern.
		$saved_post    = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- backup only, restored in finally; never read.
		$saved_get     = $_GET; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- backup only, restored in finally; never read.
		$saved_request = $_REQUEST; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- backup only, restored in finally; never read.
		$result        = null;
		$thrown        = false;

		try {
			$_POST    = array( // phpcs:ignore WordPress.Security.NonceVerification.Missing
				'payment_method'           => self::GATEWAY_ID,
				'wc-stripe-payment-method' => $pm_id,
			);
			$_GET     = array(); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$_REQUEST = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.NonceVerification.Recommended -- isolated gateway input, not a form submission.
			$result   = $gateway->process_payment( $order->get_id() );
		} catch ( Throwable $e ) {
			$thrown = true;
			$this->capture_error( $e );
		} finally {
			$_POST    = $saved_post;
			$_GET     = $saved_get;
			$_REQUEST = $saved_request;
			remove_action( 'wc_gateway_stripe_process_payment_error', $capture );
			remove_filter( 'wc_stripe_idempotency_key', $key_filter, 10 );
			$this->active_attempt_key = '';
			if ( function_exists( 'wc_clear_notices' ) && function_exists( 'WC' ) && WC()->session ) {
				wc_clear_notices();
			}
		}//end try

		return $this->map_result( $order, $gateway, $result, $thrown );
	}

	/**
	 * Translate the gateway's return value into a Charge_Result.
	 *
	 * @param WC_Order $order   Order that was charged.
	 * @param object   $gateway Stripe gateway.
	 * @param mixed    $result  Return value of process_payment().
	 * @param bool     $thrown  Whether process_payment() threw.
	 */
	private function map_result( WC_Order $order, object $gateway, $result, bool $thrown ): Charge_Result {
		$fresh  = wc_get_order( $order->get_id() );
		$fresh  = $fresh instanceof WC_Order ? $fresh : $order;
		$status = $fresh->get_status();

		if ( ! $thrown && is_array( $result ) && 'success' === ( $result['result'] ?? '' ) ) {
			if ( in_array( $status, array( 'processing', 'completed' ), true ) ) {
				return Charge_Result::paid( (string) $fresh->get_transaction_id() );
			}

			$redirect = (string) ( $result['redirect'] ?? '' );
			if ( in_array( $status, array( 'pending', 'failed' ), true ) && $this->is_confirmation_redirect( $redirect )
				&& 'yes' === $this->intent_state( $fresh, $gateway ) ) {
				$intent = $fresh->get_meta( '_stripe_intent_id' );
				return Charge_Result::requires_action(
					'requires_action',
					'The payment needs buyer authentication.',
					is_string( $intent ) && 1 === preg_match( '/\A[A-Za-z0-9_]{1,255}\z/', $intent ) ? $intent : ''
				);
			}

			return Charge_Result::unknown( 'payment_state_unknown', 'The payment outcome could not be confirmed.' );
		}

		$paid = $fresh->is_paid() || in_array( $status, array( 'processing', 'completed' ), true );
		if ( ! $paid && null !== $this->captured_error && $this->captured_error['decline'] ) {
			return Charge_Result::declined( 'card_declined', 'The payment was declined.' );
		}

		return Charge_Result::unknown( 'payment_state_unknown', 'The payment outcome could not be confirmed.' );
	}

	/**
	 * Whether the redirect is the Stripe gateway's in-page confirmation fragment.
	 *
	 * @param string $redirect Redirect returned by process_payment().
	 */
	private function is_confirmation_redirect( string $redirect ): bool {
		return str_contains( $redirect, '#wc-stripe-' );
	}

	/**
	 * Record whether a gateway failure was a card decline; the message is never kept.
	 *
	 * @param mixed $exception Exception raised by the gateway.
	 */
	private function capture_error( $exception ): void {
		$text                 = $exception instanceof Throwable ? $exception->getMessage() : '';
		$this->captured_error = array(
			'message' => '',
			'decline' => ( null !== $this->captured_error && $this->captured_error['decline'] )
				|| str_contains( $text, 'card_declined' ) || str_contains( $text, '[type] => card_error' ),
		);
	}

	/**
	 * Give every keyed Stripe request a key derived from this attempt.
	 *
	 * @param mixed $key     Key chosen by the gateway, or null when it sends none.
	 * @param mixed $request Request body.
	 * @return mixed
	 */
	private function scope_idempotency_key( $key, $request ) {
		if ( empty( $key ) || '' === $this->active_attempt_key ) {
			return $key;
		}
		return substr( $this->active_attempt_key, 0, 200 ) . '-' . substr( md5( (string) wp_json_encode( $request ) ), 0, 16 );
	}

	/**
	 * Whether the gateway created a PaymentIntent/charge for the order.
	 *
	 * @param WC_Order    $order   Order.
	 * @param object|null $gateway Stripe gateway.
	 * @return string 'yes', 'no' or 'unknown'.
	 */
	private function intent_state( WC_Order $order, ?object $gateway ): string {
		foreach ( array( '_stripe_intent_id', '_stripe_charge_id' ) as $meta_key ) {
			$value = $order->get_meta( $meta_key );
			if ( is_string( $value ) && '' !== $value ) {
				return 'yes';
			}
		}

		try {
			if ( null !== $gateway && method_exists( $gateway, 'get_intent_id_from_order' ) ) {
				$intent_id = $gateway->get_intent_id_from_order( $order );
				if ( is_string( $intent_id ) && '' !== $intent_id ) {
					return 'yes';
				}
			}
			if ( class_exists( 'WC_Stripe_Order_Helper' ) ) {
				$intent_id = \WC_Stripe_Order_Helper::get_instance()->get_intent_id_from_order( $order );
				if ( is_string( $intent_id ) && '' !== $intent_id ) {
					return 'yes';
				}
			}
		} catch ( Throwable $e ) {
			return 'unknown';
		}

		return 'no';
	}

	/**
	 * Chargeable pm_ token from credential.token. Null unless the instrument names this bridge's
	 * declared handler id and carries no card-shaped data.
	 *
	 * @param array<string,mixed> $instrument Instrument.
	 */
	private function payment_method_id( array $instrument ): ?string {
		if ( Instrument_Sanitizer::looks_like_card( $instrument, true ) ) {
			return null;
		}

		$declared   = $this->handler_declaration()['id'];
		$handler_id = $instrument['handler_id'] ?? null;
		if ( '' === $declared || ! is_string( $handler_id ) || $handler_id !== $declared ) {
			return null;
		}

		$credential = $instrument['credential'] ?? null;
		$token      = is_array( $credential ) ? ( $credential['token'] ?? null ) : null;
		$pattern    = $this->is_stripe_test_mode() ? self::PM_PATTERN_TEST : self::PM_PATTERN_LIVE;

		return is_string( $token ) && 1 === preg_match( $pattern, $token ) ? $token : null;
	}

	/**
	 * Whether the WooCommerce Stripe gateway is in test mode.
	 * Underscore test PaymentMethod ids are accepted only then. Fail closed when unknown.
	 */
	private function is_stripe_test_mode(): bool {
		$gateway = $this->gateway();

		// Prefer the live gateway instance (and test stand-ins) over the static helper so
		// FakeStripeGateway::$testmode can drive unit tests without fighting WC_Stripe_Mode.
		if ( null !== $gateway ) {
			if ( method_exists( $gateway, 'is_in_test_mode' ) ) {
				return (bool) $gateway->is_in_test_mode();
			}
			if ( isset( $gateway->testmode ) ) {
				$mode = $gateway->testmode;
				if ( true === $mode || 'yes' === $mode || 1 === $mode || '1' === $mode ) {
					return true;
				}
				if ( false === $mode || 'no' === $mode || 0 === $mode || '0' === $mode ) {
					return false;
				}
			}
		}

		if ( class_exists( 'WC_Stripe_Mode' ) && is_callable( array( 'WC_Stripe_Mode', 'is_test' ) ) ) {
			return (bool) \WC_Stripe_Mode::is_test();
		}

		$settings = get_option( 'woocommerce_stripe_settings', array() );
		if ( is_array( $settings ) && isset( $settings['testmode'] ) ) {
			return 'yes' === $settings['testmode'];
		}

		return false;
	}

	/**
	 * Why the installed WooCommerce Stripe plugin cannot be charged, or an empty string.
	 *
	 * A missing plugin with no gateway registered is not a version failure. An installed plugin
	 * whose version is outside 11.1.0 <= version < 12.0.0 is refused. Another gateway that only
	 * reuses the id stripe is refused unless museconnect_allow_stripe_stand_in is true.
	 */
	public function version_failure(): string {
		if ( defined( 'WC_STRIPE_VERSION' ) ) {
			$version = (string) WC_STRIPE_VERSION;
			if ( version_compare( $version, self::STRIPE_PLUGIN_MIN, '>=' ) && version_compare( $version, self::STRIPE_PLUGIN_MAX, '<' ) ) {
				return '';
			}
			return sprintf(
				/* translators: 1: installed WooCommerce Stripe version, 2: minimum supported version, 3: first unsupported version. */
				__( 'WooCommerce Stripe Gateway %1$s is outside the supported range %2$s up to %3$s. Checkout will be handed to a human.', 'museconnect' ),
				$version,
				self::STRIPE_PLUGIN_MIN,
				self::STRIPE_PLUGIN_MAX
			);
		}

		if ( class_exists( 'WC_Stripe_UPE_Payment_Gateway' ) || class_exists( 'WC_Gateway_Stripe' ) ) {
			return __( 'WooCommerce Stripe Gateway is active but its version could not be read. Checkout will be handed to a human.', 'museconnect' );
		}

		/**
		 * Filters whether a gateway registered as stripe may be charged without the WooCommerce Stripe plugin.
		 *
		 * Tests enable this for the stand-in gateway. A store should leave it false.
		 *
		 * @since 0.1.0
		 *
		 * @param bool $allow Whether an unversioned stand-in is allowed. Default false.
		 */
		if ( apply_filters( 'museconnect_allow_stripe_stand_in', false ) ) {
			return '';
		}

		if ( null !== $this->gateway() ) {
			return __( 'The payment gateway registered as stripe is not the WooCommerce Stripe Gateway this bridge supports. Checkout will be handed to a human.', 'museconnect' );
		}

		return '';
	}

	/**
	 * The Stripe gateway instance, or null when not installed.
	 */
	private function gateway(): ?object {
		if ( ! function_exists( 'WC' ) || ! WC()->payment_gateways() ) {
			return null;
		}
		$gateways = WC()->payment_gateways()->payment_gateways();
		$gateway  = $gateways[ self::GATEWAY_ID ] ?? null;
		return is_object( $gateway ) && method_exists( $gateway, 'process_payment' ) ? $gateway : null;
	}

	/**
	 * Key under the handlers setting.
	 */
	public function handler_key(): string {
		return Settings::STRIPE_HANDLER_KEY;
	}

	/**
	 * Name shown in the settings page and status check.
	 */
	public function handler_label(): string {
		return 'Stripe';
	}

	/**
	 * Version or stand-in problem with the gateway, or an empty string.
	 */
	public function handler_warning(): string {
		return $this->version_failure();
	}

	/**
	 * Fields of the resolved handler that are still empty.
	 *
	 * @return string[]
	 */
	public function missing_handler_fields(): array {
		return $this->gaps( $this->handler_declaration() );
	}

	/**
	 * Saved settings, replaced only when the filter returns a complete declaration.
	 *
	 * A partial filter result is ignored. Config is filter-only and is kept only
	 * on that complete replacement.
	 *
	 * @return array{name:string,id:string,version:string,spec:string,schema:string,config:array<string,mixed>}
	 */
	private function handler_declaration(): array {
		$settings = $this->with_config( Settings::handler( $this->handler_key() ), array() );

		/**
		 * Filters the UCP payment-handler declaration for the Stripe bridge.
		 *
		 * The value passed in is the sanitized settings. Return a complete
		 * declaration (name, id, version, spec, schema) to replace those settings.
		 * A partial return is ignored. Optional config is kept only on a complete return.
		 *
		 * Upstream UCP defines no Stripe handler. Until name, id, version, spec and
		 * schema are all set, the bridge is unavailable and the manifest stays empty.
		 *
		 * @since 0.1.0
		 *
		 * @param array $declaration Keys: name, id, version, spec, schema, config.
		 */
		$declared = apply_filters( 'museconnect_stripe_handler', $settings );
		if ( ! is_array( $declared ) ) {
			return $settings;
		}

		$candidate = $this->with_config(
			Settings::sanitize_handler( $declared ),
			isset( $declared['config'] ) && is_array( $declared['config'] ) ? $declared['config'] : array()
		);
		if ( array() !== $this->gaps( $candidate ) ) {
			return $settings;
		}
		return $candidate;
	}

	/**
	 * Handler fields plus a config array.
	 *
	 * @param array{name:string,id:string,version:string,spec:string,schema:string} $handler Sanitized fields.
	 * @param array<string,mixed>                                                   $config  Filter-only config.
	 * @return array{name:string,id:string,version:string,spec:string,schema:string,config:array<string,mixed>}
	 */
	private function with_config( array $handler, array $config ): array {
		$handler['config'] = $config;
		return $handler;
	}

	/**
	 * Empty required fields on a declaration.
	 *
	 * @param array<string,mixed> $handler Declaration.
	 * @return string[]
	 */
	private function gaps( array $handler ): array {
		$missing = array();
		foreach ( array( 'name', 'id', 'version', 'spec', 'schema' ) as $field ) {
			if ( '' === (string) ( $handler[ $field ] ?? '' ) ) {
				$missing[] = $field;
			}
		}
		return $missing;
	}
}
