<?php
/**
 * Handles Orders List related features.
 *
 * @package RakeshDhiman_Invoice_Manager
 * @since   2.0.11
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class WCDI_Orders_List
 */
class WCDI_Orders_List {

	/**
	 * Initialize hooks.
	 */
	public static function init() {
		// Legacy orders table.
		add_filter( 'manage_edit-shop_order_columns', array( __CLASS__, 'add_invoice_number_column' ), 20 );
		add_action( 'manage_shop_order_posts_custom_column', array( __CLASS__, 'render_invoice_number_column' ), 20, 2 );

		// HPOS orders table.
		add_filter( 'manage_woocommerce_page_wc-orders_columns', array( __CLASS__, 'add_invoice_number_column' ), 20 );
		add_action( 'manage_woocommerce_page_wc-orders_custom_column', array( __CLASS__, 'render_invoice_number_column' ), 20, 2 );
	}

	/**
	 * Add Invoice Number column after Order Status.
	 *
	 * @param array $columns Existing columns.
	 * @return array
	 */
	public static function add_invoice_number_column( $columns ) {
		$new_columns = array();

		foreach ( $columns as $key => $label ) {
			$new_columns[ $key ] = $label;

			if ( 'order_status' === $key ) {
				$new_columns['wcdi_invoice_number'] = esc_html__( 'Invoice No.', 'rakeshdhiman-invoice-manager-woocommerce' );
			}
		}

		// Fallback.
		if ( ! isset( $new_columns['wcdi_invoice_number'] ) ) {
			$new_columns['wcdi_invoice_number'] = esc_html__( 'Invoice No.', 'rakeshdhiman-invoice-manager-woocommerce' );
		}

		return $new_columns;
	}

	/**
	 * Render Invoice Number column content.
	 *
	 * @param string       $column   Column ID.
	 * @param int|WC_Order $order_id Order ID or order object.
	 */
	public static function render_invoice_number_column( $column, $order_id ) {
		if ( 'wcdi_invoice_number' !== $column ) {
			return;
		}

		$order = ( $order_id instanceof WC_Order ) ? $order_id : wc_get_order( $order_id );

		if ( ! $order instanceof WC_Order ) {
			echo '&mdash;';
			return;
		}

		$invoice_number = $order->get_meta( '_wcdi_invoice_number', true );

		if ( empty( $invoice_number ) ) {
			echo '<span class="wcdi-no-invoice">&mdash;</span>';
			return;
		}

		$settings = WCDI_Settings::get_settings();
		$prefix   = isset( $settings['invoice_prefix'] ) ? sanitize_text_field( $settings['invoice_prefix'] ) : '';

		echo esc_html( $prefix . $invoice_number );
	}
}