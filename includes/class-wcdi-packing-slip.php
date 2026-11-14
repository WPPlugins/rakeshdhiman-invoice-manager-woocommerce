<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Generates packing slips for WooCommerce orders.
 *
 * Packing slips are warehouse-friendly documents showing product names
 * and quantities without any pricing information.
 *
 * @since 2.0.0
 */
class WCDI_Packing_Slip {

	/**
	 * Initialise hooks.
	 */
	public static function init() {
		add_action( 'admin_post_wcdi_packing_slip', array( __CLASS__, 'render_packing_slip' ) );
		add_action( 'admin_post_wcdi_packing_slip_pdf', array( __CLASS__, 'download_packing_slip_pdf' ) );
		add_filter( 'woocommerce_admin_order_actions', array( __CLASS__, 'add_admin_order_action' ), 10, 2 );
		add_action( 'wcdi_admin_order_buttons', array( __CLASS__, 'render_admin_button' ) );
        
		// Orders list: Packing Slip column (after Invoice / Status) — legacy + HPOS.
		add_filter( 'manage_edit-shop_order_columns', array( __CLASS__, 'add_orders_list_packing_column' ), 25 );
		add_action( 'manage_shop_order_posts_custom_column', array( __CLASS__, 'render_orders_list_packing_column' ), 25, 2 );
		add_filter( 'manage_woocommerce_page_wc-orders_columns', array( __CLASS__, 'add_orders_list_packing_column' ), 25 );
		add_action( 'manage_woocommerce_page_wc-orders_custom_column', array( __CLASS__, 'render_orders_list_packing_column' ), 25, 2 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_orders_list_assets' ) );

	}

	/**
	 * Add packing-slip action button in admin orders list.
	 *
	 * @param array    $actions Existing actions.
	 * @param WC_Order $order   Order object.
	 * @return array
	 */
	public static function add_admin_order_action( $actions, $order ) {
		if ( ! $order instanceof WC_Order ) {
			return $actions;
		}

		$settings = WCDI_Settings::get_settings();

		if ( 'yes' !== ( $settings['enable_packing_slip'] ?? 'yes' ) ) {
			return $actions;
		}

		$actions['wcdi_packing_slip'] = array(
			'url'    => self::get_packing_slip_url( $order ),
			'name'   => __( 'Packing Slip', 'rakeshdhiman-invoice-manager-woocommerce' ),
			'action' => 'view wcdi-packing-slip',
		);

		return $actions;
	}

	/**
	 * Render packing-slip button on order detail screen.
	 *
	 * @param WC_Order $order Order object.
	 */
	public static function render_admin_button( $order ) {
		if ( ! $order instanceof WC_Order ) {
			return;
		}

		$settings = WCDI_Settings::get_settings();

		if ( 'yes' !== ( $settings['enable_packing_slip'] ?? 'yes' ) ) {
			return;
		}

		printf(
			'<p><a class="button button-compact" href="%1$s" target="_blank" rel="noopener noreferrer"><span class="dashicons dashicons-clipboard" style="margin-right: 4px;"></span>%2$s</a></p>',
			esc_url( self::get_packing_slip_url( $order ) ),
			esc_html__( 'Packing Slip', 'rakeshdhiman-invoice-manager-woocommerce' )
		);
	}


	/**
 * Insert Packing Slip column after Invoice (or Status) on the orders list.
 *
 * @param array $columns Existing columns.
 * @return array
 */
public static function add_orders_list_packing_column( $columns ) {
	$settings = class_exists( 'WCDI_Settings' ) ? WCDI_Settings::get_settings() : array();
	if ( 'yes' !== ( $settings['enable_packing_slip'] ?? 'yes' ) ) {
		return $columns;
	}

	$new = array();

	foreach ( (array) $columns as $key => $label ) {
		$new[ $key ] = $label;
		// Prefer right after free plugin's Invoice column; else after Status.
		if ( 'wcdi_invoice' === $key || ( 'order_status' === $key && ! isset( $columns['wcdi_invoice'] ) ) ) {
			$new['wcdi_packing_slip'] = __( 'View Packing Slip', 'rakeshdhiman-invoice-manager-woocommerce' );
		}
	}

	if ( ! isset( $new['wcdi_packing_slip'] ) ) {
		$new['wcdi_packing_slip'] = __( 'Packing Slip', 'rakeshdhiman-invoice-manager-woocommerce' );
	}

	return $new;
}

/**
 * Render Packing Slip button in the orders list column.
 *
 * @param string       $column   Column key.
 * @param int|WC_Order $order_id Order ID or object.
 */
public static function render_orders_list_packing_column( $column, $order_id ) {
	if ( 'wcdi_packing_slip' !== $column ) {
		return;
	}

	$settings = class_exists( 'WCDI_Settings' ) ? WCDI_Settings::get_settings() : array();
	if ( 'yes' !== ( $settings['enable_packing_slip'] ?? 'yes' ) ) {
		return;
	}

	$order = $order_id instanceof WC_Order ? $order_id : wc_get_order( $order_id );
	if ( ! $order instanceof WC_Order ) {
		return;
	}

	printf(
		'<a class="button button-compact wcdi-orders-list-packing-slip" href="%1$s" target="_blank" rel="noopener noreferrer"><span class="dashicons dashicons-clipboard" style="margin-right: 4px;"></span>%2$s</a>',
		esc_url( self::get_packing_slip_url( $order ) ),
		esc_html__( 'Packing Slip', 'rakeshdhiman-invoice-manager-woocommerce' )
	);
}

/**
 * Narrow column styling on the orders list screen.
 *
 * @param string $hook Current admin page hook.
 */
public static function enqueue_orders_list_assets( $hook ) {
	$order_screens = array( 'edit.php', 'woocommerce_page_wc-orders' );
	if ( ! in_array( $hook, $order_screens, true ) ) {
		return;
	}

	wp_register_style( 'wcdi-orders-list-packing', false, array(), WCDI_VERSION );
	wp_enqueue_style( 'wcdi-orders-list-packing' );
	wp_add_inline_style(
		'wcdi-orders-list-packing',
		'.column-wcdi_packing_slip{width:120px;text-align:left;}.wcdi-orders-list-packing-slip{white-space:nowrap;}'
	);
}

	/**
	 * Build packing-slip URL.
	 *
	 * @param WC_Order $order   Order object.
	 * @param string   $format  'html' or 'pdf'.
	 * @return string
	 */
	public static function get_packing_slip_url( WC_Order $order, $format = 'html' ) {
		$action = 'pdf' === $format ? 'wcdi_packing_slip_pdf' : 'wcdi_packing_slip';

		return add_query_arg(
			array(
				'action'   => $action,
				'order_id' => $order->get_id(),
				'_wpnonce' => wp_create_nonce( 'wcdi_packing_slip_' . $order->get_id() ),
			),
			admin_url( 'admin-post.php' )
		);
	}

	/**
	 * Render the packing-slip HTML page (print view).
	 */
	public static function render_packing_slip() {
		$order = self::validate_request();

		if ( ! $order ) {
			return; // validate_request calls wp_die.
		}

		$slip = self::build_slip_data( $order );

		status_header( 200 );
		nocache_headers();

		include WCDI_PATH . 'templates/packing-slip.php';
		exit;
	}

	/**
	 * Stream the packing-slip as a PDF download.
	 */
	public static function download_packing_slip_pdf() {
		$order = self::validate_request();

		if ( ! $order ) {
			return;
		}

		$html     = self::render_slip_to_html( $order );
		$filename = WCDI_PDF_Generator::get_packing_slip_filename( $order );

		WCDI_PDF_Generator::stream( $html, $filename, true );
		exit;
	}

	/**
	 * Validate the current request and return the order if valid.
	 *
	 * @return WC_Order|null
	 */
	protected static function validate_request() {
		$order_id = isset( $_GET['order_id'] ) ? absint( wp_unslash( $_GET['order_id'] ) ) : 0;
		$nonce    = isset( $_GET['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ) : '';

		if ( ! wp_verify_nonce( $nonce, 'wcdi_packing_slip_' . $order_id ) ) {
			wp_die( esc_html__( 'Security check failed.', 'rakeshdhiman-invoice-manager-woocommerce' ), '', array( 'response' => 403 ) );
			return null;
		}

		if ( ! current_user_can( 'manage_woocommerce' ) && ! current_user_can( 'edit_shop_orders' ) ) {
			wp_die( esc_html__( 'You are not allowed to view this document.', 'rakeshdhiman-invoice-manager-woocommerce' ), '', array( 'response' => 403 ) );
			return null;
		}

		$order = wc_get_order( $order_id );

		if ( ! $order ) {
			wp_die( esc_html__( 'Invalid order.', 'rakeshdhiman-invoice-manager-woocommerce' ), '', array( 'response' => 404 ) );
			return null;
		}

		return $order;
	}

	protected static function normalize_multiline_text( $text ) {
		$lines = preg_split( "/\r\n|\n|\r/", (string) $text );
		return array_values( array_filter( array_map( 'trim', $lines ) ) );
	}

	protected static function get_initials( $company_name ) {
		$words    = preg_split( '/\s+/', trim( (string) $company_name ) );
		$initials = '';

		foreach ( $words as $word ) {
			$initials .= strtoupper( substr( $word, 0, 1 ) );
			if ( strlen( $initials ) >= 2 ) {
				break;
			}
		}

		return $initials ?: 'IN';
	}

	/**
	 * Build data array for the packing-slip template.
	 *
	 * @param WC_Order $order WooCommerce order.
	 * @return array
	 */
	public static function build_slip_data( WC_Order $order ) {
		$settings        = WCDI_Settings::get_settings();
		$line_items      = $order->get_items( 'line_item' );
		$products        = array();
		$total_qty       = 0;
		$company_name    = trim( (string) $settings['company_name'] );
		$company_address = self::normalize_multiline_text( $settings['company_address'] );

		if ( '' === $company_name ) {
			$company_name = get_bloginfo( 'name' );
		}

		foreach ( $line_items as $item ) {
			$qty = (float) $item->get_quantity();

			if ( $qty <= 0 ) {
				continue;
			}

			$product   = $item->get_product();
			$sku       = $product instanceof WC_Product ? $product->get_sku() : '';
			$total_qty += $qty;

			$products[] = array(
				'name'     => $item->get_name(),
				'sku'      => $sku,
				'quantity' => WCDI_Invoice_Manager::format_quantity_static(
				$qty,
				true,
				WCDI_Invoice_Manager::get_quantity_unit( $product )
			),
			);
		}

		$shipping_method = $order->get_shipping_method();

		return array(
			'settings'         => $settings,
			'order_number'     => $order->get_order_number(),
			//'order_date'       => wc_format_datetime( $order->get_date_created(), get_option( 'date_format' ) ),
			'order_date'     => wc_format_datetime(
				wc_string_to_datetime(
					$order->get_meta( '_wcdi_invoice_date', true )
				),
				! empty( $settings['invoice_date_format'] )
					? $settings['invoice_date_format']
					: get_option( 'date_format' )
			),
			'company_name'     => $company_name,
			'company_phone'    => $settings['company_phone'],
			'logo_url'         => $settings['logo_url'],
			'logo_max_height'  => $settings['logo_max_height'],
			'accent_color'     => $settings['accent_color'],
			'shipping_name'    => trim( $order->get_formatted_shipping_full_name() ),
			'shipping_address' => self::get_shipping_lines( $order ),
			'shipping_phone'   => $order->get_shipping_phone() ? $order->get_shipping_phone() : $order->get_billing_phone(),
			'shipping_method'  => $shipping_method ? $shipping_method : '',
			'products'         => $products,
			'total_quantity'   => WCDI_Invoice_Manager::format_quantity_static( $total_qty, false ),
			'order_notes'      => $order->get_customer_note(),
			'store_lines'      => $company_address,
			'company_email'    => $settings['company_email'],
			'company_gstin'    => $settings['company_gstin'],
			'company_initials' => self::get_initials( $company_name ),
		);
	}

	/**
	 * Get shipping address lines, fallback to billing.
	 *
	 * @param WC_Order $order Order object.
	 * @return array
	 */
	protected static function get_shipping_lines( WC_Order $order ) {
		$address = trim(
			preg_replace(
				'/\s+/',
				' ',
				preg_replace(
					'/<br\s*\/?>/i',
					' ',
					$order->get_formatted_shipping_address()
				)
			)
		);

		// Fallback to billing address if shipping address is empty
		if ( empty( $address ) ) {
			$address = trim(
				preg_replace(
					'/\s+/',
					' ',
					preg_replace(
						'/<br\s*\/?>/i',
						' ',
						$order->get_formatted_billing_address()
					)
				)
			);
		}

		$name = trim( $order->get_formatted_shipping_full_name() );

		// Fallback to billing name if shipping name is empty
		if ( empty( $name ) ) {
			$name = trim( $order->get_formatted_billing_full_name() );
		}

		// Remove name from address
		$address = trim( str_replace( $name, '', $address ) );

		$lines = array_filter( array( $address ) );

		if ( empty( $lines ) ) {
			$lines[] = __( 'Shipping details not available.', 'rakeshdhiman-invoice-manager-woocommerce' );
		}

		return $lines;
	}

	/**
	 * Render the packing slip to a complete HTML string (for PDF generation).
	 *
	 * @param WC_Order $order WooCommerce order.
	 * @return string Complete HTML document.
	 */
	public static function render_slip_to_html( WC_Order $order ) {
		$slip          = self::build_slip_data( $order );
		$accent_color  = ! empty( $slip['accent_color'] ) ? sanitize_hex_color( $slip['accent_color'] ) : '#5b2c8d';

		$wcdi_text_color = ( ! empty( $accent_color ) && ! in_array( strtolower( $accent_color ), array( '#fff', '#ffffff' ), true ) )
		? '#fff'
		: '#000';

		$slip_css_path = WCDI_PATH . 'assets/css/packing-slip.css';
		$slip_css      = is_readable( $slip_css_path ) ? file_get_contents( $slip_css_path ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_get_contents

		ob_start();
		?>
		<!DOCTYPE html>
		<html <?php language_attributes(); ?>>

		<head>
		<meta charset="<?php bloginfo( 'charset' ); ?>">

		<?php /* translators: %s: Order number */ ?>
		<title><?php printf( esc_html__( 'Packing Slip - Order #%s', 'rakeshdhiman-invoice-manager-woocommerce' ), esc_html( $slip['order_number'] ) ); ?></title>

		<?php
		wp_enqueue_style(
			'wcdi-packing-slip',
			WCDI_URL . 'assets/css/packing-slip.css',
			array(),
			WCDI_VERSION
		);

		if ( ! wp_style_is( 'wcdi-packing-slip-inline', 'registered' ) ) {
			wp_register_style(
				'wcdi-packing-slip-inline',
				false,
				array( 'wcdi-packing-slip' ),
				WCDI_VERSION
			);
		}

		wp_add_inline_style(
			'wcdi-packing-slip-inline',
			'body{font-size:13px;margin:0;color:#111827;font-family:"DejaVu Sans",Arial,sans-serif;background:#fff;}
			.wcdi-toolbar{display:none;}
			.wcdi-slip-page{margin:0;padding:36px 40px 32px;box-shadow:none;}
			.wcdi-slip-logo{max-height:' . absint( $slip['settings']['logo_max_height'] ?? 54 ) . 'px;}
			.wcdi-logo-placeholder{
			    background:' . esc_attr(
					in_array(
						strtolower( $accent_color ),
						array( '#fff', '#ffffff' ),
						true
					) ? '#000' : $accent_color
				) . ';
			}
			.wcdi-slip-products thead tr{background:' . esc_html( $accent_color ) . ';color:' . esc_html( $wcdi_text_color ) . ';}
			.wcdi-slip-title{
				color:' . esc_attr(
					in_array(
						strtolower( $accent_color ),
						array( '#fff', '#ffffff' ),
						true
					) ? '#000' : $accent_color
				) . ';
		    }
			'
		);

		wp_enqueue_style( 'wcdi-packing-slip-inline' );

		wp_print_styles(
			array(
				'wcdi-packing-slip',
				'wcdi-packing-slip-inline',
			)
		);
		?>
		</head>

		<body>
			<?php include WCDI_PATH . 'templates/packing-slip-body.php'; ?>
		</body>

		</html>
		<?php

		return ob_get_clean();
	}
}
