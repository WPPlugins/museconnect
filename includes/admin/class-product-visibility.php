<?php
/**
 * Per-product "Hide from AI agents" toggle.
 *
 * @package MuseConnect
 */

namespace MuseConnect\Admin;

use WC_Product;

defined( 'ABSPATH' ) || exit;

/**
 * Adds the checkbox on the product General tab and answers whether a product is hidden.
 */
final class Product_Visibility {

	public const META_KEY = '_museconnect_hidden';

	/**
	 * Register hooks.
	 */
	public static function init(): void {
		add_action( 'woocommerce_product_options_general_product_data', array( __CLASS__, 'render_field' ) );
		add_action( 'woocommerce_process_product_meta', array( __CLASS__, 'save_field' ) );
	}

	/**
	 * Whether the merchant hid this product (or, for a variation, its parent) from agents.
	 *
	 * @param WC_Product $product Product or variation.
	 */
	public static function is_hidden( WC_Product $product ): bool {
		if ( $product->is_type( 'variation' ) ) {
			$parent = wc_get_product( $product->get_parent_id() );
			return $parent instanceof WC_Product && self::is_hidden( $parent );
		}
		// WC_Product::get_meta() runs one query per product, but catalog scans prime the post meta cache.
		// Only trust that cache for products stored as posts; any other store is always asked.
		if (
			$product->get_id() > 0
			&& is_a( $product->get_data_store()->get_current_class_name(), 'WC_Product_Data_Store_CPT', true )
			&& ! metadata_exists( 'post', $product->get_id(), self::META_KEY )
		) {
			return false;
		}
		return 'yes' === $product->get_meta( self::META_KEY );
	}

	/**
	 * Output the checkbox.
	 */
	public static function render_field(): void {
		echo '<div class="options_group">';
		woocommerce_wp_checkbox(
			array(
				'id'          => self::META_KEY,
				'label'       => __( 'Hide from AI agents', 'museconnect' ),
				'description' => __( 'Do not expose this product through the MuseConnect catalog.', 'museconnect' ),
			)
		);
		echo '</div>';
	}

	/**
	 * Persist the checkbox. Only a real product-edit form submission by a user who may edit the product
	 * changes the flag. Quick edit, bulk edit and REST saves never send this form, so they leave it alone.
	 *
	 * @param int $post_id Product id.
	 */
	public static function save_field( $post_id ): void {
		$post_id = absint( $post_id );
		if ( ! $post_id || ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}
		$nonce = isset( $_POST['woocommerce_meta_nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['woocommerce_meta_nonce'] ) ) : '';
		if ( '' === $nonce || ! wp_verify_nonce( $nonce, 'woocommerce_save_data' ) ) {
			return;
		}
		$product = wc_get_product( $post_id );
		if ( ! $product instanceof WC_Product ) {
			return;
		}
		$hidden = isset( $_POST[ self::META_KEY ] ) ? 'yes' : 'no';
		$product->update_meta_data( self::META_KEY, $hidden );
		$product->save_meta_data();
	}
}
