<?php
/**
 * Admin bootstrap: settings page, notices, assets and the admin-side sub-features.
 *
 * @package MuseConnect
 */

namespace MuseConnect\Admin;

use MuseConnect\Installer;
use MuseConnect\Plugin;
use MuseConnect\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Wires every admin-only hook.
 */
final class Admin {

	public const TAB = 'museconnect';

	/**
	 * Register admin hooks.
	 */
	public static function init(): void {
		add_filter( 'woocommerce_get_settings_pages', array( self::class, 'register_settings_page' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue_assets' ) );
		add_action( 'admin_notices', array( self::class, 'render_notices' ) );
		add_action( 'wp_ajax_museconnect_dismiss_notice', array( self::class, 'dismiss_notice' ) );

		Reconcile_Action::init();
		Product_Visibility::init();
		Merchant_Alerts::init();
	}

	/**
	 * Add the MuseConnect tab to WooCommerce settings.
	 *
	 * @param array $pages Existing settings pages.
	 * @return array
	 */
	public static function register_settings_page( $pages ): array {
		$pages   = is_array( $pages ) ? $pages : array();
		$pages[] = new Settings_Page();
		return $pages;
	}

	/**
	 * Whether the current request is our settings tab.
	 */
	public static function is_museconnect_screen(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : '';
		return 'wc-settings' === $page && self::TAB === $tab;
	}

	/**
	 * Whether the current screen is the WooCommerce dashboard.
	 */
	private static function is_wc_dashboard(): bool {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		return $screen && 'woocommerce_page_wc-admin' === $screen->id;
	}

	/**
	 * Whether a known page-cache plugin is active.
	 */
	private static function cache_plugin_active(): bool {
		/**
		 * Filters whether a page cache or CDN is in front of this store.
		 *
		 * @since 0.1.0
		 *
		 * @param bool $active True when a cache plugin is active.
		 */
		if ( apply_filters( 'museconnect_cache_plugin_active', false ) ) {
			return true;
		}
		if ( ! function_exists( 'is_plugin_active' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$basenames = array(
			'wp-rocket/wp-rocket.php',
			'w3-total-cache/w3-total-cache.php',
			'litespeed-cache/litespeed-cache.php',
			'wp-super-cache/wp-cache.php',
			'wp-fastest-cache/wpFastestCache.php',
			'autoptimize/autoptimize.php',
			'sg-cachepress/sg-cachepress.php',
			'hummingbird-performance/wp-hummingbird.php',
			'cache-enabler/cache-enabler.php',
		);
		foreach ( $basenames as $file ) {
			if ( is_plugin_active( $file ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether the current screen is a WooCommerce admin screen (id starts with "woocommerce").
	 */
	public static function is_wc_screen(): bool {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		return $screen && str_starts_with( (string) $screen->id, 'woocommerce' );
	}

	/**
	 * Whether a dismissible MuseConnect notice or the settings form can render here:
	 * the MuseConnect screen or any WooCommerce screen.
	 */
	public static function is_notice_screen(): bool {
		return self::is_museconnect_screen() || self::is_wc_screen();
	}

	/**
	 * Enqueue the stylesheet on our screens, and the script wherever a dismissible notice can show.
	 */
	public static function enqueue_assets(): void {
		if ( self::is_museconnect_screen() ) {
			wp_enqueue_style( 'museconnect-admin', plugins_url( 'assets/admin.css', MUSECONNECT_FILE ), array(), MUSECONNECT_VERSION );
		}

		if ( ! current_user_can( 'manage_woocommerce' ) || ! self::is_notice_screen() ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce capability.
			return;
		}
		wp_enqueue_script(
			'museconnect-admin',
			plugins_url( 'assets/admin.js', MUSECONNECT_FILE ),
			array(),
			MUSECONNECT_VERSION,
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
		wp_add_inline_script(
			'museconnect-admin',
			'window.museconnectAdmin = ' . wp_json_encode(
				array(
					'ajaxUrl' => admin_url( 'admin-ajax.php' ),
					'nonce'   => wp_create_nonce( 'museconnect_dismiss_notice' ),
				)
			) . ';',
			'before'
		);
	}

	/**
	 * URL of a section of our settings tab.
	 *
	 * @param string $section Section id.
	 */
	public static function section_url( string $section = 'settings' ): string {
		$args = array(
			'page' => 'wc-settings',
			'tab'  => self::TAB,
		);
		if ( 'settings' !== $section ) {
			$args['section'] = $section;
		}
		return add_query_arg( $args, admin_url( 'admin.php' ) );
	}

	/**
	 * Merchant warnings: discovery blockers and payment misconfiguration.
	 */
	public static function render_notices(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce capability.
			return;
		}
		if ( ! self::is_museconnect_screen() && ! self::is_wc_dashboard() ) {
			return;
		}

		$notices = array();

		if ( ! Installer::is_current() ) {
			$notices[] = array(
				'key'   => 'schema-' . Installer::DB_VERSION,
				'level' => 'error',
				'html'  => esc_html__( 'MuseConnect: its database tables could not be created, so agent checkouts will not work. Ask your host to check that the database user can create tables, then deactivate and reactivate MuseConnect. It also retries automatically once an hour.', 'museconnect' ),
			);
		}

		if ( '' === (string) get_option( 'permalink_structure' ) ) {
			$notices[] = array(
				'key'   => 'permalinks',
				'level' => 'warning',
				'html'  => sprintf(
					/* translators: %s: link to the permalinks settings screen. */
					__( 'MuseConnect: your permalinks are set to Plain, so /.well-known/ucp and /ucp-checkout/ return 404. AI agents cannot discover this store, and shoppers cannot finish a handed-off checkout. Change them under %s.', 'museconnect' ),
					'<a href="' . esc_url( admin_url( 'options-permalink.php' ) ) . '">' . esc_html__( 'Settings → Permalinks', 'museconnect' ) . '</a>'
				),
			);
		}

		if ( self::is_museconnect_screen() && self::cache_plugin_active() ) {
			$notices[] = array(
				'key'   => 'cache',
				'level' => 'warning',
				'html'  => esc_html__( 'MuseConnect: exclude /.well-known/ucp, /ucp-checkout/, the cart, and the checkout page from any page cache or CDN. A cached copy can drop the cart or store a checkout link.', 'museconnect' ),
			);
		}

		if ( 'https' !== wp_parse_url( home_url(), PHP_URL_SCHEME ) ) {
			$notices[] = array(
				'key'   => 'https',
				'level' => 'warning',
				'html'  => esc_html__( 'MuseConnect: UCP requires HTTPS, but this site is not served over https. Agents will not be able to use this store.', 'museconnect' ),
			);
		}

		if ( Settings::is_autonomous() && null === Plugin::instance()->payment_bridges()->active() ) {
			$notices[] = array(
				'key'   => 'bridge',
				'level' => 'warning',
				'html'  => esc_html__( 'MuseConnect: autonomous checkout is selected but no payment bridge is active, so every checkout will be escalated to a human.', 'museconnect' ),
			);
		}

		if ( self::is_museconnect_screen() && Settings::SIGNATURES_LOG_ONLY === Settings::get( 'signature_mode' ) ) {
			$notices[] = array(
				'key'   => 'signatures',
				'level' => 'warning',
				'html'  => sprintf(
					/* translators: %s: link to signature settings. */
					__( 'MuseConnect: signature verification is in log-only mode. Switch to strict under %s once agent signatures verify.', 'museconnect' ),
					'<a href="' . esc_url( self::section_url( 'settings' ) ) . '">' . esc_html__( 'MuseConnect settings', 'museconnect' ) . '</a>'
				),
			);
		}

		$stuck = count( Reconcile_Action::stuck_sessions() );
		if ( $stuck > 0 ) {
			$notices[] = array(
				'key'   => 'reconcile-' . $stuck,
				'level' => 'warning',
				'html'  => sprintf(
					/* translators: 1: number of sessions, 2: link to the reconcile list. */
					esc_html( _n( 'MuseConnect: %1$d checkout session needs reconciling. %2$s', 'MuseConnect: %1$d checkout sessions need reconciling. %2$s', $stuck, 'museconnect' ) ),
					$stuck,
					'<a href="' . esc_url( self::section_url( 'status' ) ) . '">' . esc_html__( 'Review them', 'museconnect' ) . '</a>'
				),
			);
		}

		$dismissed = self::dismissed_notices();
		foreach ( $notices as $notice ) {
			if ( isset( $dismissed[ $notice['key'] ] ) ) {
				continue;
			}
			printf(
				'<div class="notice notice-%1$s is-dismissible" data-museconnect-notice="%2$s"><p>%3$s</p></div>',
				esc_attr( $notice['level'] ),
				esc_attr( $notice['key'] ),
				wp_kses( $notice['html'], array( 'a' => array( 'href' => array() ) ) )
			);
		}
	}

	/**
	 * Notice keys this user has dismissed.
	 *
	 * @return array<string, true>
	 */
	private static function dismissed_notices(): array {
		$user_id = get_current_user_id();
		if ( ! $user_id ) {
			return array();
		}
		$stored = get_user_meta( $user_id, 'museconnect_dismissed_notices', true );
		if ( ! is_array( $stored ) ) {
			return array();
		}
		$keys = array();
		foreach ( $stored as $key => $on ) {
			if ( $on && is_string( $key ) ) {
				$keys[ $key ] = true;
			}
		}
		return $keys;
	}

	/**
	 * Remember a dismiss click for this user.
	 */
	public static function dismiss_notice(): void {
		check_ajax_referer( 'museconnect_dismiss_notice' );
		if ( ! current_user_can( 'manage_woocommerce' ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce capability.
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'museconnect' ), 403 );
		}

		$key = isset( $_POST['notice'] ) ? sanitize_key( wp_unslash( $_POST['notice'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- check_ajax_referer above.
		if ( 'merchant_alerts' === $key ) {
			Merchant_Alerts::remember_dismissal();
			wp_die( '1' );
		}

		$allowed   = array( 'permalinks', 'cache', 'https', 'bridge', 'signatures' );
		$reconcile = 1 === preg_match( '/\Areconcile-[1-9][0-9]{0,5}\z/', $key );
		$schema    = 1 === preg_match( '/\Aschema-[1-9][0-9]{0,5}\z/', $key );
		if ( ! $reconcile && ! $schema && ! in_array( $key, $allowed, true ) ) {
			wp_die( esc_html__( 'Unknown notice.', 'museconnect' ), 400 );
		}

		$user_id = get_current_user_id();
		$stored  = get_user_meta( $user_id, 'museconnect_dismissed_notices', true );
		if ( ! is_array( $stored ) ) {
			$stored = array();
		}
		$stored[ $key ] = 1;
		update_user_meta( $user_id, 'museconnect_dismissed_notices', $stored );
		wp_die( '1' );
	}
}
