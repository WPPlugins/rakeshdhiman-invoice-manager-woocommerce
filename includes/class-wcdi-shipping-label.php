<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Printable shipping address labels for WooCommerce orders.
 *
 * @since 2.1.4
 */
class WCDI_Shipping_Label {

	/** Register admin-only shipping-label actions. */
	public static function init() {
		add_action( 'admin_post_wcdi_shipping_label', array( __CLASS__, 'render_shipping_label' ) );
		add_filter( 'woocommerce_admin_order_actions', array( __CLASS__, 'add_admin_order_action' ), 20, 2 );
		add_action( 'wcdi_admin_order_buttons', array( __CLASS__, 'render_admin_button' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_admin_order_action_style' ), 20 );
	}

	/**
	 * Add a shipping-label shortcut to the WooCommerce orders list.
	 *
	 * @param array    $actions Existing order actions.
	 * @param WC_Order $order   Order object.
	 * @return array
	 */
	public static function add_admin_order_action( $actions, $order ) {
		if ( ! $order instanceof WC_Order || ! self::order_has_shipping_address( $order ) ) {
			return $actions;
		}

		$actions['wcdi_shipping_label'] = array(
			'url'    => self::get_shipping_label_url( $order ),
			'name'   => __( 'Print Shipping Label', 'rakeshdhiman-invoice-manager-woocommerce' ),
			'action' => 'view wcdi-shipping-label',
		);

		return $actions;
	}

	/**
	 * Render the shipping-label button in the order document tools.
	 *
	 * @param WC_Order $order Order object.
	 */
	public static function render_admin_button( $order ) {
		if ( ! $order instanceof WC_Order || ! self::order_has_shipping_address( $order ) ) {
			return;
		}

		printf(
			'<p><a class="button button-compact" href="%1$s" target="_blank" rel="noopener noreferrer"><span class="dashicons dashicons-location-alt" style="margin-right: 4px;"></span>%2$s</a></p>',
			esc_url( self::get_shipping_label_url( $order ) ),
			esc_html__( 'Print Shipping Label', 'rakeshdhiman-invoice-manager-woocommerce' )
		);

		echo '<p class="description" style="max-width: 360px; margin-top: 6px;">';
		esc_html_e(
			'Note: This plugin creates custom shipping address labels from order details only. It does not connect to courier services (USPS, FedEx, UPS, or similar) and does not generate carrier postage or tracking labels.',
			'rakeshdhiman-invoice-manager-woocommerce'
		);
		echo '</p>';
	}

	/**
	 * Check whether WooCommerce has a usable shipping address for the order.
	 *
	 * @param WC_Order $order Order object.
	 * @return bool
	 */
	protected static function order_has_shipping_address( WC_Order $order ) {
		return '' !== trim( wp_strip_all_tags( (string) $order->get_formatted_shipping_address() ) );
	}

	/**
	 * Add the icon for the WooCommerce orders-list action.
	 *
	 * @param string $hook Current admin screen hook.
	 */
	public static function enqueue_admin_order_action_style( $hook ) {
		if ( ! in_array( $hook, array( 'edit.php', 'woocommerce_page_wc-orders' ), true ) ) {
			return;
		}

		wp_register_style( 'wcdi-shipping-label-admin', false, array(), WCDI_VERSION );
		wp_enqueue_style( 'wcdi-shipping-label-admin' );
		wp_add_inline_style(
			'wcdi-shipping-label-admin',
			'.wc-action-button-view.wcdi-shipping-label::after,.wc-action-button-wcdi-shipping-label::after{font-family:Dashicons;content:"\\f230";}'
		);
	}

	/**
	 * Create a nonce-protected admin URL for one order's shipping label.
	 *
	 * @param WC_Order $order Order object.
	 * @return string
	 */
	public static function get_shipping_label_url( WC_Order $order ) {
		return add_query_arg(
			array(
				'action'   => 'wcdi_shipping_label',
				'order_id' => $order->get_id(),
				'_wpnonce' => wp_create_nonce( 'wcdi_shipping_label_' . $order->get_id() ),
			),
			admin_url( 'admin-post.php' )
		);
	}

	/** Validate the request and render a browser-printable 4 x 6 inch label. */
	public static function render_shipping_label() {
		$order_id = isset( $_GET['order_id'] ) ? absint( wp_unslash( $_GET['order_id'] ) ) : 0;
		$nonce    = isset( $_GET['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ) : '';

		if ( ! wp_verify_nonce( $nonce, 'wcdi_shipping_label_' . $order_id ) ) {
			wp_die( esc_html__( 'Security check failed.', 'rakeshdhiman-invoice-manager-woocommerce' ), '', array( 'response' => 403 ) );
		}

		if ( ! current_user_can( 'manage_woocommerce' ) && ! current_user_can( 'edit_shop_orders' ) ) {
			wp_die( esc_html__( 'You are not allowed to view this document.', 'rakeshdhiman-invoice-manager-woocommerce' ), '', array( 'response' => 403 ) );
		}

		$order = wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order ) {
			wp_die( esc_html__( 'Invalid order.', 'rakeshdhiman-invoice-manager-woocommerce' ), '', array( 'response' => 404 ) );
		}

		if ( ! self::order_has_shipping_address( $order ) ) {
			wp_die( esc_html__( 'This order does not have a shipping address. Add one before printing a shipping label.', 'rakeshdhiman-invoice-manager-woocommerce' ), '', array( 'response' => 400 ) );
		}

		$label = self::build_label_data( $order );

		status_header( 200 );
		nocache_headers();

		include WCDI_PATH . 'templates/shipping-label.php';
		exit;
	}

	/**
	 * Build shipping label data for one order.
	 *
	 * @param WC_Order $order Order object.
	 * @return array
	 */
	public static function build_label_data( WC_Order $order ) {
		$settings = WCDI_Settings::get_settings();

		$recipient_name = trim( (string) $order->get_formatted_shipping_full_name() );
		if ( '' === $recipient_name ) {
			$recipient_name = trim( (string) $order->get_shipping_company() );
		}
		if ( '' === $recipient_name ) {
			$recipient_name = trim( (string) $order->get_formatted_billing_full_name() );
		}

		$company_name = isset( $settings['company_name'] ) ? trim( (string) $settings['company_name'] ) : '';
		if ( '' === $company_name ) {
			$company_name = get_bloginfo( 'name' );
		}

		$company_address       = isset( $settings['company_address'] ) && is_string( $settings['company_address'] ) ? $settings['company_address'] : '';
		$company_address_lines = array_filter( array_map( 'trim', preg_split( '/\r\n|\r|\n/', $company_address ) ) );
		$shipping_phone        = method_exists( $order, 'get_shipping_phone' ) ? trim( (string) $order->get_shipping_phone() ) : '';

		// Address lines only — no name (name is shown separately).
		$shipping_address_lines = array_filter(
			array(
				trim( (string) $order->get_shipping_address_1() ),
				trim( (string) $order->get_shipping_address_2() ),
				trim(
					implode(
						' ',
						array_filter(
							array(
								trim( (string) $order->get_shipping_city() ),
								trim( (string) $order->get_shipping_state() ),
								trim( (string) $order->get_shipping_postcode() ),
							)
						)
					)
				),
				trim( (string) $order->get_shipping_country() )
					? ( WC()->countries->countries[ $order->get_shipping_country() ] ?? $order->get_shipping_country() )
					: '',
			)
		);

		return array(
			'order_number'           => $order->get_order_number(),
			'accent_color'           => isset( $settings['accent_color'] ) ? sanitize_hex_color( $settings['accent_color'] ) : '#5b2c8d',
			'company_name'           => $company_name,
			'company_address'        => $company_address_lines,
			'company_logo'           => isset( $settings['logo_url'] ) ? $settings['logo_url'] : '',
			'recipient_name'         => $recipient_name,
			'shipping_address_lines' => array_values( $shipping_address_lines ),
			'shipping_phone'         => $shipping_phone,
			'shipping_company'       => trim( (string) $order->get_shipping_company() ),
			'shipping_method'        => $order->get_shipping_method(),
		);
	}
}
