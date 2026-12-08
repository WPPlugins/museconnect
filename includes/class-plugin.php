<?php
/**
 * Plugin bootstrap: wires hooks once WooCommerce is available.
 *
 * @package MuseConnect
 */

namespace MuseConnect;

defined( 'ABSPATH' ) || exit;

/**
 * Main plugin singleton.
 */
final class Plugin {

	public const REST_NAMESPACE = 'museconnect/ucp/v1';

	public const ACP_REST_NAMESPACE = 'museconnect/acp/v1';

	/**
	 * Singleton instance.
	 *
	 * @var Plugin|null
	 */
	private static ?Plugin $instance = null;

	/**
	 * Whether init() already ran.
	 *
	 * @var bool
	 */
	private bool $initialized = false;

	/**
	 * Payment bridge registry, created lazily.
	 *
	 * @var Payments\Payment_Bridge_Registry|null
	 */
	private ?Payments\Payment_Bridge_Registry $payment_bridges = null;

	/**
	 * Get the singleton.
	 */
	public static function instance(): Plugin {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Register hooks. Each roadmap phase adds its controllers to rest_controllers().
	 */
	public function init(): void {
		if ( $this->initialized ) {
			return;
		}
		$this->initialized = true;

		Installer::maybe_upgrade();
		Security\Signing_Keys::register();

		add_action( 'parse_request', array( Discovery\Well_Known_Controller::class, 'handle_request' ), 0 );
		add_action( 'parse_request', array( Checkout\Handoff_Controller::class, 'handle_request' ), 0 );
		add_filter( 'woocommerce_checkout_get_value', array( Checkout\Handoff_Controller::class, 'checkout_value' ), 10, 2 );
		add_action( 'woocommerce_after_checkout_validation', array( Checkout\Handoff_Controller::class, 'refuse_closed_session_checkout' ), 10, 2 );
		add_action( 'woocommerce_store_api_checkout_update_order_from_request', array( Checkout\Handoff_Controller::class, 'refuse_closed_session_store_api' ), PHP_INT_MAX, 1 );
		add_action( 'woocommerce_checkout_order_processed', array( Checkout\Handoff_Controller::class, 'link_checkout_order' ), 5, 3 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( Checkout\Handoff_Controller::class, 'link_checkout_order' ), 5, 1 );
		add_action( 'woocommerce_checkout_order_processed', array( Checkout\Handoff_Controller::class, 'clear_prefill' ) );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( Checkout\Handoff_Controller::class, 'clear_prefill' ) );
		add_action( 'woocommerce_payment_complete', array( Checkout\Handoff_Controller::class, 'settle_paid_order' ) );
		add_action( 'woocommerce_order_status_processing', array( Checkout\Handoff_Controller::class, 'settle_paid_order' ) );
		add_action( 'woocommerce_order_status_completed', array( Checkout\Handoff_Controller::class, 'settle_paid_order' ) );

		add_action( 'rest_api_init', array( $this, 'register_rest_routes' ) );

		add_filter( 'museconnect_payment_handlers', array( $this->payment_bridges(), 'handlers' ) );

		Admin\Merchant_Alerts::register_listeners();
		Privacy\Personal_Data::register();

		if ( is_admin() ) {
			Admin\Admin::init();
		}
	}

	/**
	 * Payment bridge registry.
	 */
	public function payment_bridges(): Payments\Payment_Bridge_Registry {
		if ( null === $this->payment_bridges ) {
			$this->payment_bridges = new Payments\Payment_Bridge_Registry();
			$this->payment_bridges->register( new Payments\Stripe_Bridge() );
		}
		return $this->payment_bridges;
	}

	/**
	 * REST controllers exposing UCP routes under REST_NAMESPACE.
	 *
	 * Each entry must be a class with a public register_routes() method.
	 *
	 * @return string[]
	 */
	public function rest_controllers(): array {
		$controllers = array(
			Catalog\Catalog_Controller::class,
			Checkout\Checkout_Controller::class,
			Acp\Acp_Controller::class,
		);

		/**
		 * Filters the REST controller class names registered by the plugin.
		 *
		 * Used to append protocol adapters (for example ACP) without forking Plugin.
		 *
		 * @since 0.1.0
		 * @param string[] $controllers Class names with a public register_routes() method.
		 */
		return apply_filters( 'museconnect_rest_controllers', $controllers );
	}

	/**
	 * Register every controller's routes.
	 */
	public function register_rest_routes(): void {
		foreach ( $this->rest_controllers() as $controller_class ) {
			( new $controller_class() )->register_routes();
		}
	}

	/**
	 * Admin notice shown when WooCommerce is inactive.
	 */
	public static function render_missing_woocommerce_notice(): void {
		if ( ! current_user_can( 'activate_plugins' ) ) {
			return;
		}
		printf(
			'<div class="notice notice-error"><p>%s</p></div>',
			esc_html__( 'MuseConnect requires WooCommerce to be installed and active.', 'museconnect' )
		);
	}
}
