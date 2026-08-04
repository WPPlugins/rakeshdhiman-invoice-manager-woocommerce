<?php
/**
 * Uninstall RakeshDhiman Invoice Manager for WooCommerce.
 *
 * Cleans up plugin settings, order meta (legacy post-type and HPOS),
 * and product meta when the user has opted in to data removal.
 *
 * @package WooCommerceDynamicInvoice
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

$settings = get_option( 'wcdi_settings', array() );

if ( ! is_array( $settings ) || 'yes' !== ( $settings['delete_data_on_uninstall'] ?? 'no' ) ) {
	return;
}

delete_option( 'wcdi_settings' );
delete_option( 'wcdi_invoice_sequence_lock' );

global $wpdb;

$order_meta_keys = array(
	'_wcdi_invoice_number',
	'_wcdi_invoice_sequence',
	'_wcdi_invoice_date',
);

$product_meta_keys = array(
	'_wcdi_hsn_code',
);

// Clean legacy post-type order meta.
foreach ( $order_meta_keys as $meta_key ) {
	$wpdb->delete( $wpdb->postmeta, array( 'meta_key' => $meta_key ), array( '%s' ) ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
}

// Clean product meta.
foreach ( $product_meta_keys as $meta_key ) {
	$wpdb->delete( $wpdb->postmeta, array( 'meta_key' => $meta_key ), array( '%s' ) ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
}

// Clean HPOS order meta if the table exists.
$hpos_meta_table = $wpdb->prefix . 'wc_orders_meta';

// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
$hpos_table_exists = $wpdb->get_var(
	$wpdb->prepare( 'SHOW TABLES LIKE %s', $hpos_meta_table )
);

if ( $hpos_table_exists ) {
	foreach ( $order_meta_keys as $meta_key ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->delete( $hpos_meta_table, array( 'meta_key' => $meta_key ), array( '%s' ) ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
	}
}

// Clean up cached PDF files.
$upload_dir = wp_upload_dir();

if ( empty( $upload_dir['error'] ) ) {
	$pdf_dir = trailingslashit( $upload_dir['basedir'] ) . 'wcdi-invoices';

	if ( is_dir( $pdf_dir ) ) {
		$files = glob( trailingslashit( $pdf_dir ) . '*' );

		if ( is_array( $files ) ) {
			foreach ( $files as $file ) {
				if ( is_file( $file ) ) {
					wp_delete_file( $file );
				}
			}
		}

		// Remove subdirectories (tmp, etc.).
		$tmp_dir = trailingslashit( $pdf_dir ) . 'tmp';

		if ( is_dir( $tmp_dir ) ) {
			$tmp_files = glob( trailingslashit( $tmp_dir ) . '*' );

			if ( is_array( $tmp_files ) ) {
				foreach ( $tmp_files as $file ) {
					if ( is_file( $file ) ) {
						wp_delete_file( $file );
					}
				}
			}

			rmdir( $tmp_dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
		}

		rmdir( $pdf_dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
	}
}
