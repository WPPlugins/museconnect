<?php
/**
 * Remove MuseConnect data when the plugin is deleted, if the merchant opted in.
 *
 * WooCommerce orders and their _museconnect_* order meta are left in place.
 * Opt-in cleanup also removes per-product _museconnect_hidden flags.
 *
 * @package MuseConnect
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

if ( ! function_exists( 'museconnect_uninstall_site' ) ) {
	/**
	 * Remove the current site's data when its merchant opted in.
	 *
	 * @return bool Whether data was removed.
	 */
	function museconnect_uninstall_site(): bool {
		global $wpdb;

		$settings = get_option( 'museconnect_settings', array() );
		if ( ! is_array( $settings ) || empty( $settings['delete_data_on_uninstall'] ) ) {
			return false;
		}

		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . 'museconnect_checkout_sessions' ) );
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . 'museconnect_idempotency_keys' ) );

		delete_option( 'museconnect_settings' );
		delete_option( 'museconnect_db_version' );
		delete_option( 'museconnect_alerts' );
		delete_option( 'museconnect_signing_private_jwk' );
		delete_transient( 'museconnect_status_probe' );
		delete_transient( 'museconnect_schema_retry' );
		delete_transient( 'museconnect_sig_directory_seen' );
		wp_clear_scheduled_hook( 'museconnect_daily_purge' );

		// Per-product agent visibility flag (kept only while the plugin is installed).
		delete_metadata( 'post', 0, '_museconnect_hidden', '', true );

		// Transients keyed by client, order, agent, or user.
		foreach ( array( 'attempts_', 'create_', 'catalog_', 'jk_', 'jm_', 'ap2k_', 'ap2m_', 'acp_key_', 'alert_mail_', 'key_fetch_' ) as $group ) {
			foreach ( array( '_transient_museconnect_', '_transient_timeout_museconnect_' ) as $prefix ) {
				$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name LIKE %s', $wpdb->options, $wpdb->esc_like( $prefix . $group ) . '%' ) );
			}
		}

		return true;
	}
}//end if

$museconnect_removed = false;
if ( is_multisite() ) {
	$museconnect_site_ids = get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	);
	foreach ( $museconnect_site_ids as $museconnect_site_id ) {
		switch_to_blog( $museconnect_site_id );
		$museconnect_removed = museconnect_uninstall_site() || $museconnect_removed;
		restore_current_blog();
	}
} else {
	$museconnect_removed = museconnect_uninstall_site();
}

// User meta is shared by every site in a network.
if ( $museconnect_removed ) {
	delete_metadata( 'user', 0, 'museconnect_dismiss_merchant_alerts', '', true );
	delete_metadata( 'user', 0, 'museconnect_dismissed_notices', '', true );
}
