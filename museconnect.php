<?php
/**
 * Plugin Name:          MuseConnect
 * Description:          Makes a WooCommerce store discoverable and purchasable by AI shopping agents via the Universal Commerce Protocol (UCP).
 * Version:              0.1.1
 * Requires at least:    6.5
 * Requires PHP:         8.1
 * Requires Plugins:     woocommerce
 * Author:               Carenet Solutions Limited
 * Author URI:           https://carenetsolutions.co.uk/
 * WC requires at least: 8.0
 * WC tested up to:      11.3
 * Text Domain:          museconnect
 * Domain Path:          /languages
 * License:              GPLv2 or later
 * License URI:          https://www.gnu.org/licenses/gpl-2.0.html
 *
 * Header Version and MUSECONNECT_VERSION must be updated together on every release.
 * Update URI is omitted so WordPress.org can deliver updates.
 *
 * @package MuseConnect
 */

defined( 'ABSPATH' ) || exit;

define( 'MUSECONNECT_VERSION', '0.1.1' );
define( 'MUSECONNECT_FILE', __FILE__ );
define( 'MUSECONNECT_DIR', plugin_dir_path( __FILE__ ) );

require_once MUSECONNECT_DIR . 'includes/class-autoloader.php';
MuseConnect\Autoloader::register();

register_activation_hook( __FILE__, array( MuseConnect\Installer::class, 'install' ) );
register_deactivation_hook( __FILE__, array( MuseConnect\Installer::class, 'clear_purge' ) );
add_action( 'museconnect_daily_purge', array( MuseConnect\Installer::class, 'purge' ) );

add_action(
	'before_woocommerce_init',
	static function () {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', MUSECONNECT_FILE, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', MUSECONNECT_FILE, true );
		}
	}
);

add_action(
	'plugins_loaded',
	static function () {
		if ( ! class_exists( 'WooCommerce' ) ) {
			add_action( 'admin_notices', array( MuseConnect\Plugin::class, 'render_missing_woocommerce_notice' ) );
			return;
		}
		MuseConnect\Plugin::instance()->init();
	}
);
