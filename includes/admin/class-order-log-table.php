<?php
/**
 * Read-only list of orders created through UCP.
 *
 * @package MuseConnect
 */

namespace MuseConnect\Admin;

use MuseConnect\Order_Meta;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( '\WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

/**
 * Filtered view over real WC_Orders where created_via is "ucp".
 */
class Order_Log_Table extends \WP_List_Table {

	private const PER_PAGE = 20;

	/**
	 * Configure the list table.
	 */
	public function __construct() {
		parent::__construct(
			array(
				'singular' => 'ai_order',
				'plural'   => 'ai_orders',
				'ajax'     => false,
			)
		);
	}

	/**
	 * Columns.
	 *
	 * @return array<string,string>
	 */
	public function get_columns() {
		return array(
			'order'     => __( 'Order', 'museconnect' ),
			'date'      => __( 'Date', 'museconnect' ),
			'agent'     => __( 'Agent', 'museconnect' ),
			'session'   => __( 'Session', 'museconnect' ),
			'items'     => __( 'Items', 'museconnect' ),
			'total'     => __( 'Total', 'museconnect' ),
			'status'    => __( 'Status', 'museconnect' ),
			'charge'    => __( 'Charge outcome', 'museconnect' ),
			'signature' => __( 'Signature', 'museconnect' ),
		);
	}

	/**
	 * Status filter links.
	 *
	 * @return array<string,string>
	 */
	protected function get_views() {
		$current = $this->current_status();
		$views   = array(
			'all' => sprintf(
				'<a href="%s"%s>%s</a>',
				esc_url( Admin::section_url( 'orders' ) ),
				'' === $current ? ' class="current"' : '',
				esc_html__( 'All', 'museconnect' )
			),
		);
		foreach ( wc_get_order_statuses() as $slug => $label ) {
			$key           = str_replace( 'wc-', '', $slug );
			$views[ $key ] = sprintf(
				'<a href="%s"%s>%s</a>',
				esc_url( add_query_arg( 'order_status', $key, Admin::section_url( 'orders' ) ) ),
				$key === $current ? ' class="current"' : '',
				esc_html( $label )
			);
		}
		return $views;
	}

	/**
	 * Selected order status filter, or '' for all.
	 */
	private function current_status(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$status = isset( $_GET['order_status'] ) ? sanitize_key( wp_unslash( $_GET['order_status'] ) ) : '';
		return array_key_exists( 'wc-' . $status, wc_get_order_statuses() ) ? $status : '';
	}

	/**
	 * Load the current page of orders.
	 */
	public function prepare_items() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$paged  = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1;
		$status = $this->current_status();

		$result = wc_get_orders(
			array(
				'created_via' => 'ucp',
				'status'      => '' === $status ? array_keys( wc_get_order_statuses() ) : array( $status ),
				'limit'       => self::PER_PAGE,
				'paged'       => $paged,
				'orderby'     => 'date',
				'order'       => 'DESC',
				'paginate'    => true,
			)
		);

		$this->_column_headers = array( $this->get_columns(), array(), array() );
		$this->items           = $result->orders;
		$this->set_pagination_args(
			array(
				'total_items' => (int) $result->total,
				'per_page'    => self::PER_PAGE,
			)
		);
	}

	/**
	 * Message when there are no orders.
	 */
	public function no_items() {
		esc_html_e( 'No orders have been placed through AI agents yet.', 'museconnect' );
	}

	/**
	 * Order number, linked to the order edit screen.
	 *
	 * @param \WC_Order $item Order.
	 */
	protected function column_order( $item ) {
		return sprintf( '<a href="%s"><strong>#%s</strong></a>', esc_url( $item->get_edit_order_url() ), esc_html( $item->get_order_number() ) );
	}

	/**
	 * Created date.
	 *
	 * @param \WC_Order $item Order.
	 */
	protected function column_date( $item ) {
		$date = $item->get_date_created();
		return $date ? esc_html( wc_format_datetime( $date ) ) : '';
	}

	/**
	 * Agent profile that placed the order.
	 *
	 * @param \WC_Order $item Order.
	 */
	protected function column_agent( $item ) {
		return esc_html( (string) $item->get_meta( Order_Meta::AGENT ) );
	}

	/**
	 * Checkout session id.
	 *
	 * @param \WC_Order $item Order.
	 */
	protected function column_session( $item ) {
		return '<code>' . esc_html( (string) $item->get_meta( Order_Meta::SESSION_ID ) ) . '</code>';
	}

	/**
	 * Item count.
	 *
	 * @param \WC_Order $item Order.
	 */
	protected function column_items( $item ) {
		return esc_html( (string) $item->get_item_count() );
	}

	/**
	 * Formatted total.
	 *
	 * @param \WC_Order $item Order.
	 */
	protected function column_total( $item ) {
		return wp_kses_post( $item->get_formatted_order_total() );
	}

	/**
	 * WooCommerce order status.
	 *
	 * @param \WC_Order $item Order.
	 */
	protected function column_status( $item ) {
		return '<span class="museconnect-badge">' . esc_html( wc_get_order_status_name( $item->get_status() ) ) . '</span>';
	}

	/**
	 * Gateway charge outcome and bridge.
	 *
	 * @param \WC_Order $item Order.
	 */
	protected function column_charge( $item ) {
		$outcome = (string) $item->get_meta( Order_Meta::CHARGE_OUTCOME );
		if ( '' === $outcome ) {
			return '&mdash;';
		}
		$bridge = (string) $item->get_meta( Order_Meta::PAYMENT_BRIDGE );
		$class  = 'unknown' === $outcome ? 'museconnect-badge museconnect-badge--warn' : 'museconnect-badge';
		return sprintf(
			'<span class="%s">%s</span>%s',
			esc_attr( $class ),
			esc_html( $outcome ),
			'' !== $bridge ? '<br /><small>' . esc_html( $bridge ) . '</small>' : ''
		);
	}

	/**
	 * Inbound signature verdict stored when the order was created.
	 *
	 * @param \WC_Order $item Order.
	 */
	protected function column_signature( $item ) {
		$verdict = (string) $item->get_meta( Order_Meta::SIGNATURE );
		if ( 'pass' !== $verdict && 'fail' !== $verdict ) {
			return '&mdash;';
		}
		return esc_html( $verdict );
	}
}
