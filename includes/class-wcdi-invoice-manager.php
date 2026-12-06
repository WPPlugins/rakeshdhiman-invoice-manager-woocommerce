<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WCDI_Invoice_Manager {

	public static function init() {
		add_action( 'woocommerce_order_status_processing', array( __CLASS__, 'ensure_invoice_created' ) );
		add_action( 'woocommerce_order_status_completed', array( __CLASS__, 'ensure_invoice_created' ) );
		add_action( 'admin_post_wcdi_invoice', array( __CLASS__, 'render_invoice' ) );
		add_action( 'admin_post_wcdi_invoice_pdf', array( __CLASS__, 'download_invoice_pdf' ) );
		add_filter( 'woocommerce_my_account_my_orders_actions', array( __CLASS__, 'add_my_account_action' ), 10, 2 );
		add_filter( 'woocommerce_admin_order_actions', array( __CLASS__, 'add_admin_order_action' ), 10, 2 );

		// Orders list: Open Invoice column after Status (legacy + HPOS).
		add_filter( 'manage_edit-shop_order_columns', array( __CLASS__, 'add_orders_list_invoice_column' ), 20 );
		add_action( 'manage_shop_order_posts_custom_column', array( __CLASS__, 'render_orders_list_invoice_column' ), 20, 2 );
		add_filter( 'manage_woocommerce_page_wc-orders_columns', array( __CLASS__, 'add_orders_list_invoice_column' ), 20 );
		add_action( 'manage_woocommerce_page_wc-orders_custom_column', array( __CLASS__, 'render_orders_list_invoice_column' ), 20, 2 );
		
		add_action( 'add_meta_boxes', function() {
			// Determine the correct screen ID (HPOS or legacy)
			$screen = class_exists( '\Automattic\WooCommerce\Internal\DataStores\Orders\CustomOrdersTableController' )
			&& wc_get_container()->get( \Automattic\WooCommerce\Internal\DataStores\Orders\CustomOrdersTableController::class )->custom_orders_table_usage_is_enabled()
			? wc_get_page_screen_id( 'shop-order' )
			: 'shop_order';

			// Remove any previously registered box (in case of conflicts)
			remove_meta_box( 'wcdi_invoice_box', $screen, 'side' );

			add_meta_box(
				'wcdi_invoice_box',
				__( 'Invoice / Packing', 'rakeshdhiman-invoice-manager-woocommerce' ),
				array( __CLASS__, 'render_admin_button' ),
				$screen,
				'side',
				'high'
			);
		}, 100 );

		add_action( 'woocommerce_product_options_inventory_product_data', array( __CLASS__, 'render_hsn_field' ) );
		add_action( 'woocommerce_process_product_meta', array( __CLASS__, 'save_hsn_field' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_admin_order_assets' ) );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue_my_account_order_assets' ) );
	}

	/**
	 * Enqueue admin CSS for order action icons.
	 *
	 * @since 2.0.0
	 * @param string $hook Current admin page hook.
	 */
	public static function enqueue_admin_order_assets( $hook ) {
		$order_screens = array(
			'edit.php',
			'woocommerce_page_wc-orders',
		);

		if ( ! in_array( $hook, $order_screens, true ) ) {
			return;
		}

		$suffix = defined( 'SCRIPT_DEBUG' ) && SCRIPT_DEBUG ? '' : '.min';

		wp_enqueue_style(
			'wcdi-admin-orders',
			WCDI_URL . 'assets/css/admin-orders' . $suffix . '.css',
			array(),
			WCDI_VERSION
		);
	}

	public static function enqueue_my_account_order_assets() {
		if (
			! function_exists( 'is_account_page' )
			|| ! function_exists( 'is_wc_endpoint_url' )
			|| ! is_account_page()
			|| ! is_wc_endpoint_url( 'orders' )
		) {
			return;
		}

		wp_register_script( 'wcdi-my-account-orders', false, array(), WCDI_VERSION, true );
		wp_enqueue_script( 'wcdi-my-account-orders' );
		wp_add_inline_script(
			'wcdi-my-account-orders',
			"document.addEventListener('DOMContentLoaded',function(){document.querySelectorAll('a.wcdi_invoice').forEach(function(link){link.setAttribute('target','_blank');link.setAttribute('rel','noopener noreferrer');});});"
		);
	}

	public static function ensure_invoice_created( $order ) {
		$order = $order instanceof WC_Order ? $order : wc_get_order( $order );

		if ( ! $order ) {
			return;
		}

		$invoice_number = $order->get_meta( '_wcdi_invoice_number', true );
		$invoice_date   = $order->get_meta( '_wcdi_invoice_date', true );

		if ( ! $invoice_number ) {
			$invoice_number = self::assign_invoice_number_atomic( $order );
		}

		if ( ! $invoice_date ) {
			$order->update_meta_data( '_wcdi_invoice_date', current_time( 'mysql' ) );
		}

		$order->save();
	}

	/**
	 * Render invoice logo watermark.
	 *
	 * @param array $invoice Invoice data.
	 * @return void
	 */
	public static function wcdi_render_logo_watermark( $invoice ) {

		$enabled = ( $invoice['settings']['logo_watermark_enabled'] ?? 'no' ) === 'yes';
		$logo    = $invoice['logo_url'] ?? '';

		if ( ! $enabled || empty( $logo ) ) {
			return;
		}

		$opacity = max(
			1,
			min(
				50,
				absint( $invoice['settings']['logo_watermark_opacity'] ?? 8 )
			)
		) / 100;
		?>

		<div class="wcdi-watermark-wrap">
			<img
			class="wcdi-watermark"
			src="<?php echo esc_url( $logo ); ?>"
			alt=""
			style="opacity: <?php echo esc_attr( $opacity ); ?>; width: 100%;">
		</div>

		<?php
	} 

	/**
	 * Atomically assign (or return the existing) invoice number for an order.
	 *
	 * Race-safety strategy:
	 *  1. Acquire a MySQL named lock keyed on the order ID. This serializes every
	 *     concurrent caller that targets the same order (order-status hook, email
	 *     hook, bulk-print, bulk-download, etc.) regardless of whether they run in
	 *     the same PHP request or different ones.
	 *  2. Under the lock, re-read `_wcdi_invoice_number` from a freshly loaded
	 *     `WC_Order` so we see the latest persisted value, not whatever the
	 *     in-memory `$order` object passed in happens to hold (which can be stale
	 *     due to object caching or a concurrent write from another request).
	 *  3. If the meta is already set, return it as-is WITHOUT touching the sequence
	 *     counter. This is the key invariant: the sequence is incremented only when
	 *     a new number is actually assigned.
	 *  4. If the meta is empty, perform the original transactional read/increment
	 *     of the sequence option, then persist the meta on the fresh order instance.
	 *  5. The named lock is always released in `finally`, even on error.
	 *
	 * @since 2.0.2
	 * @param WC_Order $order
	 * @return string Assigned (or pre-existing) invoice number string.
	 */
	protected static function assign_invoice_number_atomic( WC_Order $order ) {
		global $wpdb;

		$order_id = (int) $order->get_id();

		if ( $order_id <= 0 ) {
			return '';
		}

		$settings = WCDI_Settings::get_settings();
		$padding  = max( 1, absint( $settings['invoice_number_padding'] ) );

		// Per-order mutual-exclusion lock. 5s timeout to avoid hanging the request.
		$lock_name = 'wcdi_inv_' . $order_id;
		$acquired  = (bool) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 5)', $lock_name ) );

		if ( ! $acquired && function_exists( 'wc_get_logger' ) ) {
			wc_get_logger()->warning(
				sprintf( 'WCDI: could not acquire invoice lock for order #%d within 5s; proceeding without lock.', $order_id ),
				array( 'source' => 'rakeshdhiman-invoice-manager-woocommerce' )
			);
		}

		try {
			$fresh_order = wc_get_order( $order_id );
			$existing    = $fresh_order instanceof WC_Order
			? $fresh_order->get_meta( '_wcdi_invoice_number', true )
			: '';

			if ( '' !== (string) $existing ) {
				$existing_sequence = $fresh_order instanceof WC_Order
				? $fresh_order->get_meta( '_wcdi_invoice_sequence', true )
				: '';
				$order->update_meta_data( '_wcdi_invoice_number', $existing );
				if ( '' !== (string) $existing_sequence ) {
					$order->update_meta_data( '_wcdi_invoice_sequence', $existing_sequence );
				}
				return (string) $existing;
			}

			// Meta is genuinely empty: assign a new number.
			$wpdb->query( 'START TRANSACTION' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

			$row = $wpdb->get_row(
				$wpdb->prepare(
					"SELECT option_value FROM {$wpdb->options} WHERE option_name = %s FOR UPDATE",
					WCDI_Settings::OPTION_KEY
				)
			);

			if ( $row ) {
				$saved    = maybe_unserialize( $row->option_value );
				$sequence = max( 1, absint( $saved['next_invoice_number'] ?? 1 ) );
			} else {
				$sequence = max( 1, absint( $settings['next_invoice_number'] ) );
			}

			$invoice_number = sanitize_text_field(
				str_pad( (string) $sequence, $padding, '0', STR_PAD_LEFT )
			);

			$settings['next_invoice_number'] = $sequence + 1;
			WCDI_Settings::update_settings( $settings );

			$wpdb->query( 'COMMIT' );

			if ( $fresh_order instanceof WC_Order ) {
				$fresh_order->update_meta_data( '_wcdi_invoice_number', $invoice_number );
				$fresh_order->update_meta_data( '_wcdi_invoice_sequence', $sequence );
				$fresh_order->save();
			}
			$order->update_meta_data( '_wcdi_invoice_number', $invoice_number );
			$order->update_meta_data( '_wcdi_invoice_sequence', $sequence );

			return $invoice_number;
		} finally {
			if ( $acquired ) {
				$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_name ) );
			}
		}
	}

	public static function add_my_account_action( $actions, $order ) {
		if ( ! $order instanceof WC_Order ) {
			return $actions;
		}

		if ( ! $order->has_status( 'completed' ) ) {
			return $actions;
		}

		$actions['wcdi_invoice'] = array(
			'url'  => self::get_invoice_url( $order, 'customer' ),
			'name' => __( 'View Invoice', 'rakeshdhiman-invoice-manager-woocommerce' ),
		);

		if ( class_exists( 'WCDI_PDF_Generator' ) ) {
			$actions['wcdi_invoice_pdf'] = array(
				'url'  => self::get_invoice_pdf_url( $order, 'customer' ),
				'name' => __( 'Download PDF Invoice', 'rakeshdhiman-invoice-manager-woocommerce' ),
			);
		}

		return $actions;
	}

	public static function add_admin_order_action( $actions, $order ) {
		if ( ! $order instanceof WC_Order ) {
			return $actions;
		}

		$actions['wcdi_invoice'] = array(
			'url'    => self::get_invoice_url( $order, 'admin' ),
			'name'   => __( 'View Invoice', 'rakeshdhiman-invoice-manager-woocommerce' ),
			'action' => 'view wcdi-invoice',
		);

		return $actions;
	}

    /**
     * Insert an Open Invoice column after Status on the orders list table.
     *
     * @param array $columns Existing columns.
     * @return array
     */
    public static function add_orders_list_invoice_column( $columns ) {
    	$new = array();

    	foreach ( (array) $columns as $key => $label ) {
    		$new[ $key ] = $label;
    		if ( 'order_status' === $key ) {
    			$new['wcdi_invoice'] = __( 'View Invoice', 'rakeshdhiman-invoice-manager-woocommerce' );
    		}
    	}

    	// Fallback if Status column key differs.
    	if ( ! isset( $new['wcdi_invoice'] ) ) {
    		$new['wcdi_invoice'] = __( 'View Invoice', 'rakeshdhiman-invoice-manager-woocommerce' );
    	}

    	return $new;
    }

    /**
     * Render Open Invoice button in the orders list Invoice column.
     *
     * @param string $column Column key.
     * @param int|WC_Order $order_id Order ID (legacy) or order object (HPOS).
     */
    public static function render_orders_list_invoice_column( $column, $order_id ) {
    	if ( 'wcdi_invoice' !== $column ) {
    		return;
    	}

    	$order = $order_id instanceof WC_Order ? $order_id : wc_get_order( $order_id );
    	if ( ! $order instanceof WC_Order ) {
    		return;
    	}

    	printf(
    		'<a class="button button-compact wcdi-orders-list-invoice" href="%1$s" target="_blank" rel="noopener noreferrer"><span class="dashicons dashicons-media-document"></span>%2$s</a>',
    		esc_url( self::get_invoice_url( $order, 'admin' ) ),
    		esc_html__( 'View Invoice', 'rakeshdhiman-invoice-manager-woocommerce' )
    	);
    }


    // public static function render_admin_button( $post_or_order_object ) {
	// 	// Convert to WC_Order no matter what is passed
    // 	$order = ( $post_or_order_object instanceof WP_Post )
    // 	? wc_get_order( $post_or_order_object->ID )
    // 	: $post_or_order_object;

    // 	if ( ! $order instanceof WC_Order ) {
    // 		return;
    // 	}

    // 	printf(
    // 		'<p><a class="button button-compact" href="%1$s" target="_blank" rel="noopener noreferrer"><span class="dashicons dashicons-media-document"></span>%2$s</a></p>',
    // 		esc_url( self::get_invoice_url( $order, 'admin' ) ),
    // 		esc_html__( 'Open Invoice', 'rakeshdhiman-invoice-manager-woocommerce' )
    // 	);

	// 	/**
	// 	 * Allow Pro version to add more buttons.
	// 	 */
	// 	do_action( 'wcdi_admin_order_buttons', $order );
	// }


	public static function render_admin_button( $post_or_order_object ) {
	$order = ( $post_or_order_object instanceof WP_Post )
		? wc_get_order( $post_or_order_object->ID )
		: $post_or_order_object;

	if ( ! $order instanceof WC_Order ) {
		return;
	}

	$admin_url = self::get_invoice_url( $order, 'admin' );
	$guest_url = self::get_invoice_url( $order, 'customer' );

	$phone = $order->get_billing_phone()
		? preg_replace( '/[^0-9]/', '', $order->get_billing_phone() )
		: '';

	$whatsapp_url = '';

	if ( ! empty( $phone ) ) {

		$order_number   = $order->get_order_number();
		$customer_name  = $order->get_formatted_billing_full_name();
		//$order_date     = wc_format_datetime( $order->get_date_created() );


		$settings = get_option( 'wcdi_settings', array() );

		$invoice_date_format = $settings['invoice_date_format'] ?? '';

		$order_date = ! empty( $invoice_date_format )
			? wp_date( $invoice_date_format, $order->get_date_created()->getTimestamp() )
			: wc_format_datetime( $order->get_date_created() );

		$payment_method = $order->get_payment_method_title();
		$order_total    = html_entity_decode( wp_strip_all_tags( $order->get_formatted_order_total() ) );
		$store_name     = get_bloginfo( 'name' );
		

		// Professional WhatsApp message
		$message  = rawurlencode( "Hello {$customer_name}," ) . '%0A%0A';

		$message .= rawurlencode(
			"Thank you for placing your order with *{$store_name}*. We appreciate your business."
		) . '%0A%0A';

		$message .= rawurlencode( "*Order Details*" ) . '%0A';
		$message .= rawurlencode( "• *Order Number:* #{$order_number}" ) . '%0A';
		$message .= rawurlencode( "• *Order Date:* {$order_date}" ) . '%0A';
		$message .= rawurlencode( "• *Payment Method:* {$payment_method}" ) . '%0A';
		$message .= rawurlencode( "• *Order Total:* {$order_total}" ) . '%0A%0A';

		$message .= rawurlencode(
			"You can view or download your invoice here:"
		) . '%0A';

		$message .= rawurlencode( $guest_url ) . '%0A%0A';

		$message .= rawurlencode(
			"If you have any questions regarding your order or invoice, please feel free to contact us."
		) . '%0A%0A';

		$message .= rawurlencode(
			"Thank you for choosing *{$store_name}*."
		) . '%0A%0A';

		$message .= rawurlencode( "Best regards," ) . '%0A';
		$message .= rawurlencode( "*{$store_name}*" );

		$whatsapp_url = 'https://wa.me/' . $phone . '?text=' . $message;
	}
	?>
	<div class="wcdi-order-tools">
		<p class="wcdi-tool-row">
			<a class="button button-compact wcdi-tool-btn" href="<?php echo esc_url( $admin_url ); ?>" target="_blank" rel="noopener noreferrer">
				<span class="dashicons dashicons-media-document"></span>
				<span class="wcdi-btn-text"><?php esc_html_e( 'View Invoice', 'rakeshdhiman-invoice-manager-woocommerce' ); ?></span>
			</a>
		</p>

		<?php if ( $whatsapp_url ) : ?>
			<p class="wcdi-tool-row">
				<a class="button button-compact wcdi-tool-btn" href="<?php echo esc_attr( $whatsapp_url ); ?>" target="_blank" rel="noopener noreferrer">
					<span class="dashicons dashicons-share"></span>
					<span class="wcdi-btn-text"><?php esc_html_e( 'Send on WhatsApp', 'rakeshdhiman-invoice-manager-woocommerce' ); ?></span>
				</a>
			</p>
		<?php endif; ?>

		<?php
		/**
		 * Allow Pro version to add more buttons.
		 *
		 * @param WC_Order $order Order object.
		 */
		do_action( 'wcdi_admin_order_buttons', $order );
		?>
	</div>
	<?php
}

	public static function render_hsn_field() {
	$settings = class_exists( 'WCDI_Settings' ) ? WCDI_Settings::get_settings() : array();
	$label    = trim( (string) ( $settings['hsn_label'] ?? '' ) );

	if ( '' === $label ) {
			$label = __( 'HSN', 'rakeshdhiman-invoice-manager-woocommerce' );
	}

	echo '<div class="options_group">';
		woocommerce_wp_text_input(
			array(
				'id'          => '_wcdi_hsn_code',
				'label'       => $label,
				'description' => sprintf(
					/* translators: %s: column label from Invoice Settings, such as HSN or SAC. */
					__( 'Used as the %s value on the invoice product table.', 'rakeshdhiman-invoice-manager-woocommerce' ),
					$label
				),
				'desc_tip'    => true,
			)
		);

		woocommerce_wp_text_input(
			array(
				'id'          => '_wcdi_qty_unit',
				'label'       => __( 'Quantity unit', 'rakeshdhiman-invoice-manager-woocommerce' ),
				'description' => __( 'Optional. Example: Kg, Box, Hour. Leave empty to use the default from Invoice Settings.', 'rakeshdhiman-invoice-manager-woocommerce' ),
				'desc_tip'    => true,
			)
		); 

		echo '</div>';
	}

	public static function save_hsn_field( $product_id ) {
		$nonce = isset( $_POST['woocommerce_meta_nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['woocommerce_meta_nonce'] ) ) : '';

		if (
			! current_user_can( 'edit_post', $product_id )
			|| ! $nonce
			|| ! wp_verify_nonce( $nonce, 'woocommerce_save_data' )
			|| wp_is_post_revision( $product_id )
		) {
			return;
		}

		if ( isset( $_POST['_wcdi_hsn_code'] ) ) {
			update_post_meta( $product_id, '_wcdi_hsn_code', sanitize_text_field( wp_unslash( $_POST['_wcdi_hsn_code'] ) ) );
		}
        
		if ( isset( $_POST['_wcdi_qty_unit'] ) ) {
			update_post_meta( $product_id, '_wcdi_qty_unit', sanitize_text_field( wp_unslash( $_POST['_wcdi_qty_unit'] ) ) );
		}

	}

	public static function get_invoice_url( WC_Order $order, $context = 'customer' ) {
		$args = array(
			'action'   => 'wcdi_invoice',
			'order_id' => $order->get_id(),
		);

		if ( 'admin' === $context ) {
			$args['_wpnonce'] = wp_create_nonce( 'wcdi_invoice_' . $order->get_id() );
		} else {
			$args['key'] = $order->get_order_key();
		}

		return add_query_arg( $args, admin_url( 'admin-post.php' ) );
	}

	public static function is_custom_template_enabled( $settings = null ) {
		$settings = is_array( $settings ) ? $settings : WCDI_Settings::get_settings();

		/**
		 * Custom HTML/CSS invoice templates are a Pro-only feature. Their
		 * storage, sanitization, and rendering all live in the Pro add-on;
		 * the free plugin only exposes this filter point. Returns false
		 * (default layout) whenever Pro isn't active or hasn't hooked in.
		 *
		 * @param bool  $enabled  False by default.
		 * @param array $settings Current free-plugin settings array.
		 */
		return (bool) apply_filters( 'wcdi_is_custom_template_enabled', false, $settings );
	}

	public static function get_custom_template_css( $settings = null ) {
		$settings = is_array( $settings ) ? $settings : WCDI_Settings::get_settings();

		/**
		 * @param string $css      Empty string by default.
		 * @param array  $settings Current free-plugin settings array.
		 */
		return (string) apply_filters( 'wcdi_custom_template_css', '', $settings );
	}

	// public static function render_custom_template( $invoice ) {
	// 	/**
	// 	 * Pro hooks this to return its own rendered custom-template HTML,
	// 	 * built from its own stored template using get_template_replacements()
	// 	 * below (public, so Pro can reuse the same placeholder map).
	// 	 *
	// 	 * @param string $html    Empty string by default.
	// 	 * @param array  $invoice Invoice data array.
	// 	 */
	// 	return (string) apply_filters( 'wcdi_render_custom_template', '', $invoice );
	// }

	public static function render_custom_template( $invoice ) {

		ob_start();
		?>
		<div class="wcdi-custom-template-wrapper">
			<?php
			if ( method_exists( __CLASS__, 'wcdi_render_logo_watermark' ) ) {
				self::wcdi_render_logo_watermark( $invoice );
			}

			echo wp_kses(
				(string) apply_filters( 'wcdi_render_custom_template', '', $invoice ),
				WCDI_Settings::get_allowed_template_html()
			);
			?>
		</div>
		<?php

		return ob_get_clean();
	}

	public static function render_invoice() {
		// The request is authorized in user_can_view_invoice() below via the
		// admin nonce or the order key, so no additional nonce check is required here.
		$order_id = isset( $_GET['order_id'] ) ? absint( wp_unslash( $_GET['order_id'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$key      = isset( $_GET['key'] ) ? sanitize_text_field( wp_unslash( $_GET['key'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$nonce    = isset( $_GET['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$order    = wc_get_order( $order_id );

		if ( ! $order ) {
			wp_die( esc_html__( 'Invalid order.', 'rakeshdhiman-invoice-manager-woocommerce' ), '', array( 'response' => 404 ) );
		}

		if ( ! self::user_can_view_invoice( $order, $key, $nonce ) ) {
			wp_die( esc_html__( 'You are not allowed to view this invoice.', 'rakeshdhiman-invoice-manager-woocommerce' ), '', array( 'response' => 403 ) );
		}

		self::ensure_invoice_created( $order );

		$invoice = self::build_invoice_data( $order );

		status_header( 200 );
		nocache_headers();

		include WCDI_PATH . 'templates/invoice.php';
		exit;
	}

	/**
	 * Stream the invoice as a PDF download.
	 *
	 * @since 2.0.0
	 */
	public static function download_invoice_pdf() {
		// The request is authorized in user_can_view_invoice() below via the
		// admin nonce or the order key, so no additional nonce check is required here.
		$order_id = isset( $_GET['order_id'] ) ? absint( wp_unslash( $_GET['order_id'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$key      = isset( $_GET['key'] ) ? sanitize_text_field( wp_unslash( $_GET['key'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$nonce    = isset( $_GET['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$order    = wc_get_order( $order_id );

		if ( ! $order ) {
			wp_die( esc_html__( 'Invalid order.', 'rakeshdhiman-invoice-manager-woocommerce' ), '', array( 'response' => 404 ) );
		}

		if ( ! self::user_can_view_invoice( $order, $key, $nonce ) ) {
			wp_die( esc_html__( 'You are not allowed to view this invoice.', 'rakeshdhiman-invoice-manager-woocommerce' ), '', array( 'response' => 403 ) );
		}

		self::ensure_invoice_created( $order );

		$html     = self::render_invoice_to_html( $order );
		$filename = WCDI_PDF_Generator::get_invoice_filename( $order );

		WCDI_PDF_Generator::stream( $html, $filename, true );
		exit;
	}

	/**
	 * Render an invoice to a complete HTML string for PDF generation.
	 *
	 * @since 2.0.0
	 * @param WC_Order $order    WooCommerce order.
	 * @param array    $settings Optional settings override.
	 * @return string Full HTML document.
	 */
	public static function render_invoice_to_html( WC_Order $order, $settings = null ) {
		$invoice            = self::build_invoice_data( $order, $settings );
		$is_custom_template = self::is_custom_template_enabled( $invoice['settings'] );

		if ( $is_custom_template ) {
			$invoice_body = self::render_custom_template( $invoice );
			$custom_css   = self::get_custom_template_css( $invoice['settings'] );
		} else {
			ob_start();
			include WCDI_PATH . 'templates/default-invoice-layout.php';
			$invoice_body = ob_get_clean();
			$custom_css   = '';
		}

		//return self::build_preview_html( $invoice_body, $invoice, $is_custom_template, $custom_css );
		return self::build_preview_html( $invoice_body, $invoice, $is_custom_template, $custom_css, true );
	}

	/**
	 * Public wrapper for build_invoice_data.
	 *
	 * @since 2.0.0
	 * @param WC_Order $order    WooCommerce order.
	 * @param array    $settings Optional settings override.
	 * @return array Invoice data array.
	 */
	public static function build_invoice_data_public( WC_Order $order, $settings = null ) {
		return self::build_invoice_data( $order, $settings );
	}

	/**
	 * Public static alias for format_quantity.
	 *
	 * @since 2.0.0
	 * @param float $qty       Quantity.
	 * @param bool  $with_unit Include unit suffix.
	 * @return string
	 */
	public static function format_quantity_static( $qty, $with_unit = true, $unit = '' ) {
		return self::format_quantity( $qty, $with_unit, $unit );
	}

	/**
	 * Get PDF download URL for an invoice.
	 *
	 * @since 2.0.0
	 * @param WC_Order $order   WooCommerce order.
	 * @param string   $context 'admin' or 'customer'.
	 * @return string
	 */
	public static function get_invoice_pdf_url( WC_Order $order, $context = 'customer' ) {
		$args = array(
			'action'   => 'wcdi_invoice_pdf',
			'order_id' => $order->get_id(),
		);

		if ( 'admin' === $context ) {
			$args['_wpnonce'] = wp_create_nonce( 'wcdi_invoice_' . $order->get_id() );
		} else {
			$args['key'] = $order->get_order_key();
		}

		return add_query_arg( $args, admin_url( 'admin-post.php' ) );
	}

	/**
	 * Check if the current request is authorized to view an invoice.
	 *
	 * - Admins/managers: require a valid nonce.
	 * - Order owner (logged-in): require a valid order key for CSRF protection.
	 * - Guests: require a valid order key.
	 *
	 * @param WC_Order $order Order object.
	 * @param string   $key   Order key from the request.
	 * @param string   $nonce Nonce from the request.
	 * @return bool
	 */
	protected static function user_can_view_invoice( WC_Order $order, $key, $nonce = '' ) {
		// Logged-in admins / shop managers: require a valid nonce tied to the order.
		// The nonce is bound to the order ID and is the only thing that proves the
		// request originated from a trusted admin screen.
		if ( is_user_logged_in() && ( current_user_can( 'manage_woocommerce' ) || current_user_can( 'edit_shop_orders' ) ) ) {
			if ( '' !== $nonce && wp_verify_nonce( $nonce, 'wcdi_invoice_' . $order->get_id() ) ) {
				return true;
			}

			// Admin path failed - do NOT fall through to the customer key path.
			return false;
		}

		// Customer access (logged-in owner or guest): require a valid order key.
		// For logged-in customers we also enforce that the order belongs to them,
		// so a logged-in user cannot view another customer's invoice with a leaked key.
		if ( '' !== (string) $key && hash_equals( (string) $order->get_order_key(), (string) $key ) ) {
			$current_user_id = get_current_user_id();

			if ( $current_user_id && (int) $order->get_user_id() !== $current_user_id ) {
				return false;
			}

			return true;
		}

		return false;
	}


	protected static function build_invoice_data( WC_Order $order, $settings = null ) {

		if ( null === $settings ) {
			$settings = WCDI_Settings::get_settings();
		}

		$currency        = $order->get_currency();
		$line_items      = $order->get_items( 'line_item' );
		$product_rows    = array();
		$total_quantity  = 0;
		$taxable_amount  = 0.0;

		$shipping_amount = (float) $order->get_shipping_total() + (float) $order->get_shipping_tax();

		$company_name    = trim( (string) $settings['company_name'] );
		$company_address = self::normalize_multiline_text( $settings['company_address'] );

		$bank_details = self::filter_empty_details(
			array(
				__( 'Account Name', 'rakeshdhiman-invoice-manager-woocommerce' )      => $settings['bank_account_name'],
				__( 'Account No.', 'rakeshdhiman-invoice-manager-woocommerce' )       => $settings['bank_account_number'],
				__( 'IFSC / SWIFT / BIC', 'rakeshdhiman-invoice-manager-woocommerce' ) => $settings['bank_ifsc'],
				__( 'Bank & Branch', 'rakeshdhiman-invoice-manager-woocommerce' )     => $settings['bank_name_branch'],
			)
		);

		$notes           = trim( (string) $settings['notes'] );
		$terms           = trim( (string) $settings['terms'] );

		$signature_label = self::get_signature_label(
			$settings['signature_label'] ?? '',
			$company_name
		);

		$show_hsn_column = 'yes' === ( $settings['show_hsn_column'] ?? 'yes' );

		$hsn_label = trim( (string) ( $settings['hsn_label'] ?? 'HSN' ) );

		if ( '' === $company_name ) {
			$company_name = get_bloginfo( 'name' );
		}

		if ( '' === $hsn_label ) {
			$hsn_label = 'HSN';
		}

		foreach ( $line_items as $index => $item ) {

			$product = $item->get_product();

			$qty = (float) $item->get_quantity();

			if ( $qty <= 0 ) {
				continue;
			}

			/*
			|--------------------------------------------------------------------------
			| WooCommerce Values
			|--------------------------------------------------------------------------
			*/

			$line_subtotal     = (float) $item->get_subtotal(); // Before discount
			$line_subtotal_tax = (float) $item->get_subtotal_tax();

			$line_total        = (float) $item->get_total(); // After discount
			$line_tax          = (float) $item->get_total_tax();

			/*
			|--------------------------------------------------------------------------
			| Inclusive Totals
			|--------------------------------------------------------------------------
			*/

			$subtotal_gross   = $line_subtotal + $line_subtotal_tax;
			$line_total_gross = $line_total + $line_tax;

			/*
			|--------------------------------------------------------------------------
			| MRP (Including Tax)
			|--------------------------------------------------------------------------
			*/

			$mrp_total = $subtotal_gross > 0
			? $subtotal_gross
			: self::fallback_mrp_total( $product, $qty );

			/*
			|--------------------------------------------------------------------------
			| Actual Coupon Discount (WITHOUT TAX)
			|--------------------------------------------------------------------------
			|
			| Correct:
			| 18 - 8 = 10
			|
			| Wrong:
			| 19.26 - 8.56 = 10.70
			|--------------------------------------------------------------------------
			*/

			$discount_total = max( 0, $line_subtotal - $line_total );

			/*
			|--------------------------------------------------------------------------
			| Tax Percentage
			|--------------------------------------------------------------------------
			*/

			// $tax_rate_percent = 0;
			// $taxes           = $item->get_taxes();
			// if ( ! empty( $taxes['total'] ) ) {
			// 	foreach ( $taxes['total'] as $tax_rate_id => $tax_amount ) {
			// 		$tax_rate = WC_Tax::get_rate_percent( $tax_rate_id );
			// 		if ( $tax_rate ) {
			// 			$tax_rate_percent = (float) $tax_rate;
			// 			break;
			// 		}
			// 	}
			// }

			$tax_rate_percent = 0.0;
			$taxes            = $item->get_taxes();
			if ( ! empty( $taxes['total'] ) && is_array( $taxes['total'] ) ) {
				foreach ( $taxes['total'] as $tax_rate_id => $tax_amount ) {
					// Skip empty / zero tax slots.
					if ( '' === $tax_amount || null === $tax_amount || (float) $tax_amount <= 0 ) {
						continue;
					}
					$rate = WC_Tax::get_rate_percent( $tax_rate_id );
					if ( $rate ) {
						$tax_rate_percent += (float) $rate;  // ← sum all rates (CGST + SGST)
					}
				}
			}
			// Fallback: derive from amounts when rate lookup fails.
			if ( $tax_rate_percent <= 0 && $line_total > 0 && $line_tax > 0 ) {
				$tax_rate_percent = ( $line_tax / $line_total ) * 100;
			}

			/*
			|--------------------------------------------------------------------------
			| Discount Percentage
			|--------------------------------------------------------------------------
			*/

			$discount_percent = $line_subtotal > 0
			? round( ( $discount_total / $line_subtotal ) * 100, 2 )
			: 0;

			$total_quantity += $qty;

			$taxable_amount += $line_total;

			/*
			|--------------------------------------------------------------------------
			| Product Row
			|--------------------------------------------------------------------------
			*/

			$product_rows[] = array(

				'index'    => $index + 1,
				'name'     => $item->get_name(),
				'sku'      => $product ? $product->get_sku() : '',
				'hsn'      => self::get_hsn_code( $product ),
				'quantity' => self::format_quantity( $qty, true, self::get_quantity_unit( $product ) ),

				/*
				|--------------------------------------------------------------------------
				| Original Sale Price (Without Tax)
				|--------------------------------------------------------------------------
				*/

				'sale_price' => self::format_money(
					$line_subtotal / $qty,
					$currency
				),

				/*
				|--------------------------------------------------------------------------
				| MRP (Including Tax)
				|--------------------------------------------------------------------------
				*/

				'mrp' => self::format_money(
					$mrp_total / $qty,
					$currency
				),

				/*
				|--------------------------------------------------------------------------
				| Rate (After Discount / Excluding Tax)
				|--------------------------------------------------------------------------
				*/

				'rate' => self::format_money(
					$line_total / $qty,
					$currency
				),

				/*
				|--------------------------------------------------------------------------
				| Discount Amount
				|--------------------------------------------------------------------------
				*/

				'discount' => self::format_money(
					$discount_total,
					$currency
				),

				'discount_meta' => $discount_percent > 0
				? '(' . wc_format_decimal( $discount_percent, 2 ) . '%)'
				: '',

				/*
				|--------------------------------------------------------------------------
				| Tax
				|--------------------------------------------------------------------------
				*/

				'tax' => self::format_money(
					$line_tax,
					$currency
				),

				// 'tax_meta' => $tax_rate_percent > 0
				// ? '(' . wc_format_decimal( $tax_rate_percent, 2 ) . '%)'
				// : '',

				'tax_meta' => $tax_rate_percent > 0
				? '(' . wc_format_decimal( $tax_rate_percent, 2 ) . '%)'
				: '',

				/*
				|--------------------------------------------------------------------------
				| Final Amount Including Tax
				|--------------------------------------------------------------------------
				*/

				'amount' => self::format_money(
					$line_total_gross,
					$currency
				),
			);
		}

		$tax_rows = self::get_tax_rows( $order, $currency );
		$is_cod   = self::is_cash_on_delivery_order( $order );
		$received = self::get_received_amount( $order, $is_cod );
		$due      = self::get_due_amount( $order, $received, $is_cod );

		return array(
			'settings'         => $settings,
			'currency_code'    => $currency,
			'currency_symbol'  => html_entity_decode(
				get_woocommerce_currency_symbol( $currency ),
				ENT_QUOTES,
				'UTF-8'
			),
			'logo_url'         => $settings['logo_url'],
			'signature_url'    => $settings['signature_url'],
			'company_initials' => self::get_initials( $company_name ),
			'invoice_number'   => $settings['invoice_prefix'] . $order->get_meta( '_wcdi_invoice_number', true ),
			'order_number'     => $order->get_order_number(),
			'invoice_date'     => wc_format_datetime(
				wc_string_to_datetime(
					$order->get_meta( '_wcdi_invoice_date', true )
				),
				! empty( $settings['invoice_date_format'] )
					? $settings['invoice_date_format']
					: get_option( 'date_format' )
			),

			'billing_lines'    => self::get_billing_lines( $order ),
			'products'         => $product_rows,
			'taxable_amount'   => self::format_money(
				$taxable_amount,
				$currency
			),
			'tax_rows'         => $tax_rows,
			'shipping_amount'  => self::format_money(
				$shipping_amount,
				$currency
			),
			'total_payable'    => self::format_money(
				(float) $order->get_total(),
				$currency
			),
			'received_amount'  => self::format_money(
				$received,
				$currency
			),
			'due_amount'       => self::format_money(
				$due,
				$currency
			),
			'total_words'      => self::amount_in_words(
				(float) $order->get_total(),
				$currency
			),
			'total_quantity'   => self::format_quantity(
				$total_quantity,
				false
			),
			'bank_details'     => $bank_details,
			'notes'            => $notes,
			'terms'            => $terms,
			'payment_method'   => $order->get_payment_method_title(),
			'accent_color'     => $settings['accent_color'],
			'store_lines'      => $company_address,
			'company_name'     => $company_name,
			'company_phone'    => $settings['company_phone'],
			'company_email'    => $settings['company_email'],
			'company_gstin'       => $settings['company_gstin'],
			'company_gstin_label' => trim( (string) ( $settings['company_gstin_label'] ?? 'Tax ID' ) ) ?: 'Tax ID',
			'signature_label'  => $signature_label,
			'show_hsn_column'  => $show_hsn_column,
			'hsn_label'        => $hsn_label,
			'billing_phone'          => $order->get_billing_phone() ? $order->get_billing_phone() : $order->get_shipping_phone(),
			'billing_name'           => trim( $order->get_formatted_shipping_full_name() ),
			// Individual billing fields for custom templates.
			'billing_first_name'     => $order->get_billing_first_name(),
			'billing_last_name'      => $order->get_billing_last_name(),
			'billing_email'          => $order->get_billing_email(),
			'billing_address_1'      => $order->get_billing_address_1(),
			'billing_address_2'      => $order->get_billing_address_2(),
			'billing_city'           => $order->get_billing_city(),
			'billing_state'          => $order->get_billing_state(),
			'billing_postcode'       => $order->get_billing_postcode(),
			'billing_country'        => $order->get_billing_country(),
			'billing_company'        => $order->get_billing_company(),
			// Individual shipping fields.
			'shipping_first_name'    => $order->get_shipping_first_name(),
			'shipping_last_name'     => $order->get_shipping_last_name(),
			'shipping_address_1'     => $order->get_shipping_address_1(),
			'shipping_address_2'     => $order->get_shipping_address_2(),
			'shipping_city'          => $order->get_shipping_city(),
			'shipping_state'         => $order->get_shipping_state(),
			'shipping_postcode'      => $order->get_shipping_postcode(),
			'shipping_country'       => $order->get_shipping_country(),
			'shipping_company'       => $order->get_shipping_company(),
			// Order meta fields.
			'order_status'           => wc_get_order_status_name( $order->get_status() ),
			'order_currency'         => $order->get_currency(),
		);
	}

	public static function get_template_replacements( $invoice ) {
		$replacements = array(
			'{{invoice_title}}'           => esc_html( $invoice['settings']['invoice_title'] ?? '' ),
			'{{invoice_number}}'          => esc_html( $invoice['invoice_number'] ?? '' ),
			'{{order_number}}'            => esc_html( $invoice['order_number'] ?? '' ),
			'{{invoice_date}}'            => esc_html( $invoice['invoice_date'] ?? '' ),
			'{{payment_method}}'          => esc_html( $invoice['payment_method'] ?? '' ),
			'{{company_name}}'            => esc_html( $invoice['company_name'] ?? '' ),
			'{{company_phone}}'           => esc_html( $invoice['company_phone'] ?? '' ),
			'{{company_email}}'           => esc_html( $invoice['company_email'] ?? '' ),
			'{{company_gstin}}'           => esc_html( $invoice['company_gstin'] ?? '' ),
			'{{company_gstin_label}}'     => esc_html( $invoice['company_gstin_label'] ?? 'Tax ID' ),
			'{{hsn_label}}'               => esc_html( $invoice['hsn_label'] ?? '' ),
			'{{show_hsn_column}}'         => ! empty( $invoice['show_hsn_column'] ) ? '1' : '0',
			'{{signature_label}}'         => esc_html( $invoice['signature_label'] ?? '' ),
			'{{currency_code}}'           => esc_html( $invoice['currency_code'] ?? '' ),
			'{{currency_symbol}}'         => esc_html( $invoice['currency_symbol'] ?? '' ),
			'{{company_initials}}'        => esc_html( $invoice['company_initials'] ?? '' ),
			'{{accent_color}}'            => esc_html( $invoice['accent_color'] ?? '' ),
			'{{taxable_amount}}'          => self::sanitize_money_html( $invoice['taxable_amount'] ?? '' ),
			'{{shipping_amount}}'         => self::sanitize_money_html( $invoice['shipping_amount'] ?? '' ),
			'{{total_payable}}'           => self::sanitize_money_html( $invoice['total_payable'] ?? '' ),
			'{{received_amount}}'         => self::sanitize_money_html( $invoice['received_amount'] ?? '' ),
			'{{due_amount}}'              => self::sanitize_money_html( $invoice['due_amount'] ?? '' ),
			'{{total_words}}'             => esc_html( $invoice['total_words'] ?? '' ),
			'{{total_quantity}}'          => esc_html( $invoice['total_quantity'] ?? '' ),
			'{{notes}}'                   => esc_html( $invoice['notes'] ?? '' ),
			'{{terms}}'                   => esc_html( $invoice['terms'] ?? '' ),
			'{{logo_url}}'                => esc_url( $invoice['logo_url'] ?? '' ),
			'{{signature_url}}'           => esc_url( $invoice['signature_url'] ?? '' ),
			'{{company_address_html}}'    => self::render_lines_html( $invoice['store_lines'] ?? array(), 'wcdi-company-line' ),
			'{{billing_lines_html}}'      => self::render_lines_html( $invoice['billing_lines'] ?? array(), 'wcdi-billing-line' ),
			'{{products_rows_html}}'      => self::render_products_rows_html( $invoice['products'] ?? array(), ! empty( $invoice['show_hsn_column'] ) ),
			'{{products_table_html}}'     => self::render_products_table_html( $invoice['products'] ?? array(), ! empty( $invoice['show_hsn_column'] ), $invoice['hsn_label'] ?? 'HSN' ),
			'{{tax_rows_html}}'           => self::render_tax_rows_html( $invoice['tax_rows'] ?? array() ),
			'{{bank_details_rows_html}}'  => self::render_bank_rows_html( $invoice['bank_details'] ?? array() ),
			'{{bank_details_table_html}}' => self::render_bank_table_html( $invoice['bank_details'] ?? array() ),
			'{{notes_html}}'              => nl2br( esc_html( $invoice['notes'] ?? '' ) ),
			'{{terms_html}}'              => nl2br( esc_html( $invoice['terms'] ?? '' ) ),
			'{{logo_html}}'               => self::render_logo_html( $invoice ),
			'{{signature_html}}'          => self::render_signature_html( $invoice ),
			// Individual billing address placeholders.
			'{{billing_first_name}}'      => esc_html( $invoice['billing_first_name'] ?? '' ),
			'{{billing_last_name}}'       => esc_html( $invoice['billing_last_name'] ?? '' ),
			'{{billing_email}}'           => esc_html( $invoice['billing_email'] ?? '' ),
			'{{billing_address_1}}'       => esc_html( $invoice['billing_address_1'] ?? '' ),
			'{{billing_address_2}}'       => esc_html( $invoice['billing_address_2'] ?? '' ),
			'{{billing_city}}'            => esc_html( $invoice['billing_city'] ?? '' ),
			'{{billing_state}}'           => esc_html( $invoice['billing_state'] ?? '' ),
			'{{billing_postcode}}'        => esc_html( $invoice['billing_postcode'] ?? '' ),
			'{{billing_country}}'         => esc_html( $invoice['billing_country'] ?? '' ),
			'{{billing_company}}'         => esc_html( $invoice['billing_company'] ?? '' ),
			'{{billing_phone}}'           => esc_html( $invoice['billing_phone'] ?? '' ),
			// Individual shipping address placeholders.
			'{{shipping_first_name}}'     => esc_html( $invoice['shipping_first_name'] ?? '' ),
			'{{shipping_last_name}}'      => esc_html( $invoice['shipping_last_name'] ?? '' ),
			'{{shipping_address_1}}'      => esc_html( $invoice['shipping_address_1'] ?? '' ),
			'{{shipping_address_2}}'      => esc_html( $invoice['shipping_address_2'] ?? '' ),
			'{{shipping_city}}'           => esc_html( $invoice['shipping_city'] ?? '' ),
			'{{shipping_state}}'          => esc_html( $invoice['shipping_state'] ?? '' ),
			'{{shipping_postcode}}'       => esc_html( $invoice['shipping_postcode'] ?? '' ),
			'{{shipping_country}}'        => esc_html( $invoice['shipping_country'] ?? '' ),
			'{{shipping_company}}'        => esc_html( $invoice['shipping_company'] ?? '' ),
			// Order placeholders.
			'{{order_status}}'            => esc_html( $invoice['order_status'] ?? '' ),
			'{{order_currency}}'          => esc_html( $invoice['order_currency'] ?? '' ),
		);

return $replacements;
}

protected static function render_lines_html( $lines, $class_name ) {
	$html = '';

	foreach ( (array) $lines as $line ) {
		$html .= sprintf(
			'<p class="%1$s">%2$s</p>',
			esc_attr( $class_name ),
			esc_html( $line )
		);
	}

	return $html;
}

protected static function render_products_rows_html( $products, $show_hsn_column = true ) {
	$html = '';

	foreach ( (array) $products as $key => $product ) {
		$html .= '<tr>';
		$html .= '<td>' . esc_html( $key + 1 ?? '' ) . '</td>';
		$html .= '<td class="wcdi-left">' . esc_html( $product['name'] ?? '' ) . '</td>';

		if ( $show_hsn_column ) {
			$html .= '<td class="wcdi-right">' . esc_html( ! empty( $product['hsn'] ) ? $product['hsn'] : '-' ) . '</td>';
		}

		$html .= '<td class="wcdi-right">' . self::sanitize_money_html( $product['quantity'] ?? '' ) . '</td>';
		$html .= '<td class="wcdi-right">' . self::sanitize_money_html( $product['mrp'] ?? '' ) . '</td>';
		$html .= '<td class="wcdi-right">' . self::sanitize_money_html( $product['rate'] ?? '' ) . '</td>';
		$html .= '<td class="wcdi-right">' . self::sanitize_money_html( $product['discount'] ?? '' );

		if ( ! empty( $product['discount_meta'] ) ) {
			$html .= ' <small>' . esc_html( $product['discount_meta'] ) . '</small>';
		}

		$html .= '</td>';
		$html .= '<td class="wcdi-right">' . self::sanitize_money_html( $product['tax'] ?? '' );

		if ( ! empty( $product['tax_meta'] ) ) {
			$html .= ' <small>' . esc_html( $product['tax_meta'] ) . '</small>';
		}

		$html .= '</td>';
		$html .= '<td class="wcdi-right">' . self::sanitize_money_html( $product['amount'] ?? '' ) . '</td>';
		$html .= '</tr>';
	}

	return $html;
}

protected static function render_products_table_html( $products, $show_hsn_column = true, $hsn_label = 'HSN' ) {
	$columns = array(
		'<th>#</th>',
		'<th class="wcdi-left">' . esc_html__( 'Product/Service', 'rakeshdhiman-invoice-manager-woocommerce' ) . '</th>',
	);

	if ( $show_hsn_column ) {
		$columns[] = '<th class="wcdi-right">' . esc_html( $hsn_label ) . '</th>';
	}

	$columns = array_merge(
		$columns,
		array(
			'<th class="wcdi-right">' . esc_html__( 'Qty', 'rakeshdhiman-invoice-manager-woocommerce' ) . '</th>',
			'<th class="wcdi-right">' . esc_html__( 'MRP', 'rakeshdhiman-invoice-manager-woocommerce' ) . ' <small>(Incl. Tax)</small></th>',
			'<th class="wcdi-right">' . esc_html__( 'Rate', 'rakeshdhiman-invoice-manager-woocommerce' ) . ' <small>(Excl. Tax)</small></th>',
			'<th class="wcdi-right">' . esc_html__( 'Disc.', 'rakeshdhiman-invoice-manager-woocommerce' ) . '</th>',
			'<th class="wcdi-right">' . esc_html__( 'Tax', 'rakeshdhiman-invoice-manager-woocommerce' ) . '</th>',
			'<th class="wcdi-right">' . esc_html__( 'Amount', 'rakeshdhiman-invoice-manager-woocommerce' ) . ' <small>(Incl. Tax)</small></th>',
		)
	);

	return '<table class="wcdi-products-table"><thead><tr>' . implode( '', $columns ) . '</tr></thead><tbody>' . self::render_products_rows_html( $products, $show_hsn_column ) . '</tbody></table>';
}

protected static function render_tax_rows_html( $tax_rows ) {
	$html = '';

	foreach ( (array) $tax_rows as $tax_row ) {
		$html .= sprintf(
			'<tr class="wcdi-tax-row"><td>%1$s</td><td align="right">%2$s</td></tr>',
			esc_html( $tax_row['label'] ?? '' ),
			self::sanitize_money_html( $tax_row['amount'] ?? '' )
		);
	}

	return $html;
}

protected static function render_bank_rows_html( $bank_details ) {
	$html = '';

	foreach ( (array) $bank_details as $label => $value ) {
		if ( '' === trim( (string) $value ) ) {
			continue;
		}

		$html .= sprintf(
			'<tr><td>%1$s</td><td>%2$s</td></tr>',
			esc_html( $label ),
			esc_html( $value )
		);
	}

	return $html;
}

protected static function render_bank_table_html( $bank_details ) {
	$rows = self::render_bank_rows_html( $bank_details );

	if ( '' === $rows ) {
		return '';
	}

	return '<table class="wcdi-bank-table"><tbody>' . $rows . '</tbody></table>';
}

protected static function render_logo_html( $invoice ) {
	if ( ! empty( $invoice['logo_url'] ) ) {
		return sprintf(
			'<img class="wcdi-custom-logo" src="%1$s" alt="%2$s">',
			esc_url( $invoice['logo_url'] ),
			esc_attr( $invoice['company_name'] ?? '' )
		);
	}

	return sprintf(
		'<div class="wcdi-custom-logo-placeholder">%s</div>',
		esc_html( $invoice['company_initials'] ?? 'IN' )
	);
}

protected static function render_signature_html( $invoice ) {
	if ( ! empty( $invoice['signature_url'] ) ) {
		return sprintf(
			'<img class="wcdi-custom-signature" src="%1$s" alt="%2$s">',
			esc_url( $invoice['signature_url'] ),
			esc_attr__( 'Signature', 'rakeshdhiman-invoice-manager-woocommerce' )
		);
	}

	return '<div class="wcdi-custom-signature-line"></div>';
}

protected static function get_billing_lines( WC_Order $order ) {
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

	$name = trim( $order->get_formatted_billing_full_name() );

	$address = trim( str_replace( $name, '', $address ) );

	$lines = array_filter( array( $address ) );

	if ( empty( $lines ) ) {
		$lines[] = __( 'Billing details not available.', 'rakeshdhiman-invoice-manager-woocommerce' );
	}

	return $lines;
}

protected static function get_tax_rows( WC_Order $order, $currency ) {
	$rows         = array();
	$tax_items    = $order->get_items( 'tax' );

	$tax_item_count = count( $tax_items );

	foreach ( $tax_items as $tax_item ) {
		$label   = $tax_item->get_label();
		$amount  = (float) $tax_item->get_tax_total() + (float) $tax_item->get_shipping_tax_total();
		$percent = self::get_tax_item_percent( $tax_item, $order, $tax_item_count, $amount );
		if ( $percent && false === stripos( $label, $percent ) ) {
			$label .= '@' . $percent;
		}

		$rows[] = array(
			'label'  => $label ?: __( 'Tax', 'rakeshdhiman-invoice-manager-woocommerce' ),
			'amount' => self::format_money( $amount, $currency ),
		);
	}

	if ( empty( $rows ) && (float) $order->get_total_tax() > 0 ) {
		$rows[] = array(
			'label'  => __( 'Tax', 'rakeshdhiman-invoice-manager-woocommerce' ),
			'amount' => self::format_money( (float) $order->get_total_tax(), $currency ),
		);
	}

	return $rows;
}

protected static function get_tax_item_percent( $tax_item, WC_Order $order, $tax_item_count, $tax_amount ) {
	$percent = '';

	if ( is_object( $tax_item ) && is_callable( array( $tax_item, 'get_rate_percent' ) ) ) {
		$percent = (string) $tax_item->get_rate_percent();
	}

	if ( '' === trim( $percent ) && is_object( $tax_item ) && is_callable( array( $tax_item, 'get_meta' ) ) ) {
		$percent = (string) $tax_item->get_meta( 'rate_percent', true );
	}

	if ( '' === trim( $percent ) && is_object( $tax_item ) && is_callable( array( $tax_item, 'get_rate_id' ) ) ) {
		$rate_id = $tax_item->get_rate_id();

		if ( $rate_id ) {
			$percent = (string) WC_Tax::get_rate_percent( $rate_id );
		}
	}

	$percent = trim( $percent );

	if ( '' === $percent ) {
		return '';
	}

	$numeric_percent = (float) rtrim( $percent, '%' );

	if ( $numeric_percent <= 0 ) {
		$rate_id         = is_object( $tax_item ) && is_callable( array( $tax_item, 'get_rate_id' ) ) ? (int) $tax_item->get_rate_id() : 0;
		$taxable_base    = self::estimate_taxable_base_for_tax_rate( $order, $rate_id, $tax_item_count );
		$numeric_percent = $taxable_base > 0 ? ( (float) $tax_amount / $taxable_base ) * 100 : 0;
	}

	if ( $numeric_percent <= 0 ) {
		return '';
	}

	return wc_format_decimal( $numeric_percent, 2 ) . '%';
}

protected static function estimate_taxable_base_for_tax_rate( WC_Order $order, $rate_id, $tax_item_count ) {
	$base = 0.0;

	foreach ( $order->get_items( array( 'line_item', 'shipping' ) ) as $item ) {
		if ( ! is_callable( array( $item, 'get_taxes' ) ) || ! is_callable( array( $item, 'get_total' ) ) ) {
			continue;
		}

		$item_total = (float) $item->get_total();
		$taxes      = $item->get_taxes();
		$tax_totals = isset( $taxes['total'] ) && is_array( $taxes['total'] ) ? array_filter( $taxes['total'], 'strlen' ) : array();
		$item_tax   = array_sum( array_map( 'floatval', $tax_totals ) );

		if ( $item_total <= 0 || $item_tax <= 0 ) {
			continue;
		}

		if ( $rate_id > 0 && isset( $tax_totals[ $rate_id ] ) ) {
			$rate_tax = (float) $tax_totals[ $rate_id ];

			if ( $rate_tax > 0 ) {
				$base += $item_total * ( $rate_tax / $item_tax );
			}

			continue;
		}

		if ( 1 === (int) $tax_item_count ) {
			$base += $item_total;
		}
	}

	return $base;
}

protected static function get_hsn_code( $product ) {
	if ( ! $product instanceof WC_Product ) {
		return '-';
	}

	$meta_keys = array(
		'_wcdi_hsn_code',
		'_hsn_code',
		'hsn_code',
	);

	foreach ( $meta_keys as $key ) {
		$value = $product->get_meta( $key, true );
		if ( ! empty( $value ) ) {
			return $value;
		}
	}

	return '';
}

protected static function fallback_mrp_total( $product, $qty ) {
	if ( ! $product instanceof WC_Product ) {
		return 0.0;
	}

	$regular_price = $product->get_regular_price();
	$fallback      = '' !== $regular_price ? (float) $regular_price : (float) $product->get_price();

	return $fallback * $qty;
}

/**
	 * Format a money amount for invoice display/PDF.
	 *
	 * Returns HTML so the currency symbol can use Noto Sans (for glyphs
	 * missing from DejaVu Sans, e.g. Indian Rupee) without changing the
	 * document-wide default font.
	 *
	 * @param float  $amount   Amount.
	 * @param string $currency Currency code.
	 * @return string HTML safe to print via print_money().
	 */
	protected static function format_money( $amount, $currency ) {
		$text = html_entity_decode(
			wp_strip_all_tags( wc_price( (float) $amount, array( 'currency' => $currency ) ) ),
			ENT_QUOTES | ENT_HTML5,
			'UTF-8'
		);
		// Normalize non-breaking spaces from wc_price().
		$text = str_replace( "\xC2\xA0", ' ', $text );

		$symbol = html_entity_decode(
			(string) get_woocommerce_currency_symbol( $currency ),
			ENT_QUOTES | ENT_HTML5,
			'UTF-8'
		);

		if ( '' === $symbol || false === strpos( $text, $symbol ) ) {
			return esc_html( $text );
		}

		// font-weight:normal so totals (font-weight:700) do not fall back to
		// DejaVu Bold, which lacks ₹. Digits stay on the parent face/weight.
		$styled = '<span class="woocommerce-Price-currencySymbol" style="font-family:\'Noto Sans\', \'DejaVu Sans\', sans-serif;font-weight:normal;">'
			. esc_html( $symbol )
			. '</span>';

		// Replace only the first occurrence of the symbol.
		$pos = strpos( $text, $symbol );
		$out = substr( $text, 0, $pos ) . $styled . substr( $text, $pos + strlen( $symbol ) );

		return $out;
	}

	/**
	 * Echo a format_money() value with only the currency span allowed.
	 *
	 * @param string $html Money HTML from format_money().
	 */
	public static function print_money( $html ) {
		echo wp_kses(
			(string) $html,
			array(
				'span' => array(
					'class' => true,
					'style' => true,
				),
			)
		);
	}

	/**
	 * CSS @font-face rules for Noto Sans (PDF + print HTML).
	 *
	 * Uses the plugin URL so Dompdf can load TTFs via http(s) with
	 * isRemoteEnabled. Body/default font stays DejaVu Sans.
	 *
	 * @return string
	 */
	public static function get_noto_sans_font_face_css() {
		$regular = WCDI_PATH . 'assets/fonts/NotoSans-Regular.ttf';
		$bold    = WCDI_PATH . 'assets/fonts/NotoSans-Bold.ttf';

		if ( ! is_readable( $regular ) ) {
			return '';
		}

		$regular_url = WCDI_URL . 'assets/fonts/NotoSans-Regular.ttf';
		$css         = '@font-face{font-family:\'Noto Sans\';font-style:normal;font-weight:normal;src:url(\'' . esc_url( $regular_url ) . '\') format(\'truetype\');}';

		if ( is_readable( $bold ) ) {
			$bold_url = WCDI_URL . 'assets/fonts/NotoSans-Bold.ttf';
			$css     .= '@font-face{font-family:\'Noto Sans\';font-style:normal;font-weight:bold;src:url(\'' . esc_url( $bold_url ) . '\') format(\'truetype\');}';
		}

		// Force currency symbol onto Noto Regular even inside bold totals cells.
		$css .= '.woocommerce-Price-currencySymbol{font-family:\'Noto Sans\',\'DejaVu Sans\',sans-serif;font-weight:normal !important;}';

		return $css;
	}

public static function get_quantity_unit( $product ) {
	$settings = class_exists( 'WCDI_Settings' ) ? WCDI_Settings::get_settings() : array();
	$default  = trim( (string) ( $settings['quantity_unit'] ?? 'Pcs' ) );

	if ( '' === $default ) {
		$default = 'Pcs';
	}

	if ( ! $product instanceof WC_Product ) {
		return $default;
	}

	$unit = trim( (string) $product->get_meta( '_wcdi_qty_unit', true ) );

	if ( '' === $unit && $product->is_type( 'variation' ) ) {
		$parent = wc_get_product( $product->get_parent_id() );
		if ( $parent instanceof WC_Product ) {
			$unit = trim( (string) $parent->get_meta( '_wcdi_qty_unit', true ) );
		}
	}

	return '' !== $unit ? $unit : $default;
}

protected static function format_quantity( $qty, $with_unit = true, $unit = '' ) {
	$formatted = fmod( (float) $qty, 1 ) === 0.0 ? number_format_i18n( $qty, 0 ) : wc_format_decimal( $qty, 2 );

	if ( ! $with_unit ) {
		return $formatted;
	}

	$unit = trim( (string) $unit );

	if ( '' === $unit ) {
		return $formatted;
	}

	return sprintf(
		/* translators: 1: formatted quantity number, 2: unit label such as Pcs or Kg. */
		__( '%1$s %2$s', 'rakeshdhiman-invoice-manager-woocommerce' ),
		$formatted,
		$unit
	);
}

protected static function is_cash_on_delivery_order( WC_Order $order ) {
	$payment_method = (string) $order->get_payment_method();
	$payment_title  = trim( strtolower( (string) $order->get_payment_method_title() ) );

	return 'cod' === $payment_method || 'cash on delivery' === $payment_title;
}

protected static function get_received_amount( WC_Order $order, $is_cod ) {
	$total = (float) $order->get_total();

	if ( $order->is_paid() ) {
		return $total;
	}

	return $is_cod ? 0.0 : $total;
}

protected static function get_due_amount( WC_Order $order, $received, $is_cod ) {
	if ( ! $is_cod || $order->is_paid() ) {
		return 0.0;
	}

	return max( 0, (float) $order->get_total() - (float) $received );
}

protected static function normalize_multiline_text( $text ) {
	$lines = preg_split( "/\r\n|\n|\r/", (string) $text );
	return array_values( array_filter( array_map( 'trim', $lines ) ) );
}

protected static function filter_empty_details( $details ) {
	return array_filter(
		(array) $details,
		static function ( $value ) {
			return '' !== trim( (string) $value );
		}
	);
}

protected static function get_signature_label( $signature_label, $company_name ) {
	$signature_label = trim( (string) $signature_label );

	if ( '' === $signature_label ) {
		/* translators: %s: Company name */
		return $company_name ? sprintf( __( 'For %s', 'rakeshdhiman-invoice-manager-woocommerce' ), $company_name ) : __( 'Authorized Signature', 'rakeshdhiman-invoice-manager-woocommerce' );
	}

	return trim(
		str_replace(
			'{{company_name}}',
			$company_name,
			$signature_label
		)
	);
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
	 * Convert a monetary amount into words using the store currency.
	 *
	 * Uses the Indian numbering system (Lakh/Crore) for South-Asian currencies
	 * and the international system (Million/Billion) for everything else.
	 *
	 * @param float  $amount  Monetary amount.
	 * @param string $currency ISO 4217 currency code (default: store currency).
	 * @return string Amount in words.
	 */
	protected static function amount_in_words( $amount, $currency = '' ) {
		if ( '' === $currency ) {
			$currency = get_woocommerce_currency();
		}

		$currency_names = self::get_currency_word_map();

		$major_name     = isset( $currency_names[ $currency ]['major'] ) ? $currency_names[ $currency ]['major'] : $currency;
		$minor_name     = isset( $currency_names[ $currency ]['minor'] ) ? $currency_names[ $currency ]['minor'] : '';
		$use_indian     = in_array( $currency, array( 'INR', 'BDT', 'NPR', 'PKR', 'LKR' ), true );

		$major = (int) floor( $amount );
		$minor = (int) round( ( $amount - $major ) * 100 );

		if ( $use_indian ) {
			$words = self::number_to_words_indian( $major ) . ' ' . $major_name;
		} else {
			$words = self::number_to_words_international( $major ) . ' ' . $major_name;
		}

		if ( $minor > 0 && '' !== $minor_name ) {
			$minor_words = $use_indian
			? self::number_to_words_indian( $minor )
			: self::number_to_words_international( $minor );
			$words .= ' ' . __( 'and', 'rakeshdhiman-invoice-manager-woocommerce' ) . ' ' . $minor_words . ' ' . $minor_name;
		}

		/* translators: %s: amount in words (e.g. "Five Hundred Dollars") */
		return sprintf( __( '%s Only', 'rakeshdhiman-invoice-manager-woocommerce' ), $words );
	}

	/**
	 * Map of common currency codes to their major/minor unit names.
	 *
	 * @return array
	 */
	protected static function get_currency_word_map() {
		return array(
			'INR' => array( 'major' => 'Rupees', 'minor' => 'Paise' ),
			'USD' => array( 'major' => 'Dollars', 'minor' => 'Cents' ),
			'EUR' => array( 'major' => 'Euros', 'minor' => 'Cents' ),
			'GBP' => array( 'major' => 'Pounds', 'minor' => 'Pence' ),
			'CAD' => array( 'major' => 'Dollars', 'minor' => 'Cents' ),
			'AUD' => array( 'major' => 'Dollars', 'minor' => 'Cents' ),
			'JPY' => array( 'major' => 'Yen', 'minor' => '' ),
			'CNY' => array( 'major' => 'Yuan', 'minor' => 'Fen' ),
			'BDT' => array( 'major' => 'Taka', 'minor' => 'Paisa' ),
			'NPR' => array( 'major' => 'Rupees', 'minor' => 'Paisa' ),
			'PKR' => array( 'major' => 'Rupees', 'minor' => 'Paisa' ),
			'LKR' => array( 'major' => 'Rupees', 'minor' => 'Cents' ),
			'AED' => array( 'major' => 'Dirhams', 'minor' => 'Fils' ),
			'SAR' => array( 'major' => 'Riyals', 'minor' => 'Halalas' ),
			'SGD' => array( 'major' => 'Dollars', 'minor' => 'Cents' ),
			'MYR' => array( 'major' => 'Ringgit', 'minor' => 'Sen' ),
			'ZAR' => array( 'major' => 'Rand', 'minor' => 'Cents' ),
			'BRL' => array( 'major' => 'Reais', 'minor' => 'Centavos' ),
			'MXN' => array( 'major' => 'Pesos', 'minor' => 'Centavos' ),
			'CHF' => array( 'major' => 'Francs', 'minor' => 'Centimes' ),
			'SEK' => array( 'major' => 'Kronor', 'minor' => 'Öre' ),
			'NOK' => array( 'major' => 'Kroner', 'minor' => 'Øre' ),
			'DKK' => array( 'major' => 'Kroner', 'minor' => 'Øre' ),
			'NZD' => array( 'major' => 'Dollars', 'minor' => 'Cents' ),
			'THB' => array( 'major' => 'Baht', 'minor' => 'Satang' ),
			'KRW' => array( 'major' => 'Won', 'minor' => '' ),
			'RUB' => array( 'major' => 'Rubles', 'minor' => 'Kopecks' ),
			'TRY' => array( 'major' => 'Lira', 'minor' => 'Kuruş' ),
			'PLN' => array( 'major' => 'Zloty', 'minor' => 'Groszy' ),
			'HUF' => array( 'major' => 'Forint', 'minor' => '' ),
			'CZK' => array( 'major' => 'Koruna', 'minor' => 'Haléřů' ),
			'ILS' => array( 'major' => 'Shekels', 'minor' => 'Agorot' ),
			'PHP' => array( 'major' => 'Pesos', 'minor' => 'Centavos' ),
			'IDR' => array( 'major' => 'Rupiah', 'minor' => 'Sen' ),
			'TWD' => array( 'major' => 'Dollars', 'minor' => 'Cents' ),
			'HKD' => array( 'major' => 'Dollars', 'minor' => 'Cents' ),
			'NGN' => array( 'major' => 'Naira', 'minor' => 'Kobo' ),
			'KES' => array( 'major' => 'Shillings', 'minor' => 'Cents' ),
			'EGP' => array( 'major' => 'Pounds', 'minor' => 'Piastres' ),
			'GHS' => array( 'major' => 'Cedis', 'minor' => 'Pesewas' ),
		);
	}

	/**
	 * Convert number to words using the Indian numbering system (Lakh/Crore).
	 *
	 * @param int $number Non-negative integer.
	 * @return string
	 */
	protected static function number_to_words_indian( $number ) {
		$words_below_20 = self::get_words_below_twenty();
		$words_tens     = self::get_words_tens();

		if ( $number < 20 ) {
			return $words_below_20[ $number ];
		}

		if ( $number < 100 ) {
			$ten  = (int) floor( $number / 10 );
			$rest = $number % 10;
			return $words_tens[ $ten ] . ( $rest ? ' ' . $words_below_20[ $rest ] : '' );
		}

		if ( $number < 1000 ) {
			$hundreds = (int) floor( $number / 100 );
			$rest     = $number % 100;
			return $words_below_20[ $hundreds ] . ' Hundred' . ( $rest ? ' ' . self::number_to_words_indian( $rest ) : '' );
		}

		if ( $number < 100000 ) {
			$thousands = (int) floor( $number / 1000 );
			$rest      = $number % 1000;
			return self::number_to_words_indian( $thousands ) . ' Thousand' . ( $rest ? ' ' . self::number_to_words_indian( $rest ) : '' );
		}

		if ( $number < 10000000 ) {
			$lakhs = (int) floor( $number / 100000 );
			$rest  = $number % 100000;
			return self::number_to_words_indian( $lakhs ) . ' Lakh' . ( $rest ? ' ' . self::number_to_words_indian( $rest ) : '' );
		}

		$crores = (int) floor( $number / 10000000 );
		$rest   = $number % 10000000;

		return self::number_to_words_indian( $crores ) . ' Crore' . ( $rest ? ' ' . self::number_to_words_indian( $rest ) : '' );
	}

	/**
	 * Convert number to words using the international system (Million/Billion).
	 *
	 * @param int $number Non-negative integer.
	 * @return string
	 */
	protected static function number_to_words_international( $number ) {
		$words_below_20 = self::get_words_below_twenty();
		$words_tens     = self::get_words_tens();

		if ( $number < 20 ) {
			return $words_below_20[ $number ];
		}

		if ( $number < 100 ) {
			$ten  = (int) floor( $number / 10 );
			$rest = $number % 10;
			return $words_tens[ $ten ] . ( $rest ? ' ' . $words_below_20[ $rest ] : '' );
		}

		if ( $number < 1000 ) {
			$hundreds = (int) floor( $number / 100 );
			$rest     = $number % 100;
			return $words_below_20[ $hundreds ] . ' Hundred' . ( $rest ? ' ' . self::number_to_words_international( $rest ) : '' );
		}

		if ( $number < 1000000 ) {
			$thousands = (int) floor( $number / 1000 );
			$rest      = $number % 1000;
			return self::number_to_words_international( $thousands ) . ' Thousand' . ( $rest ? ' ' . self::number_to_words_international( $rest ) : '' );
		}

		if ( $number < 1000000000 ) {
			$millions = (int) floor( $number / 1000000 );
			$rest     = $number % 1000000;
			return self::number_to_words_international( $millions ) . ' Million' . ( $rest ? ' ' . self::number_to_words_international( $rest ) : '' );
		}

		$billions = (int) floor( $number / 1000000000 );
		$rest     = $number % 1000000000;

		return self::number_to_words_international( $billions ) . ' Billion' . ( $rest ? ' ' . self::number_to_words_international( $rest ) : '' );
	}

	/**
	 * Word representations for numbers 0–19.
	 *
	 * @return array
	 */
	protected static function get_words_below_twenty() {
		return array(
			0  => 'Zero',
			1  => 'One',
			2  => 'Two',
			3  => 'Three',
			4  => 'Four',
			5  => 'Five',
			6  => 'Six',
			7  => 'Seven',
			8  => 'Eight',
			9  => 'Nine',
			10 => 'Ten',
			11 => 'Eleven',
			12 => 'Twelve',
			13 => 'Thirteen',
			14 => 'Fourteen',
			15 => 'Fifteen',
			16 => 'Sixteen',
			17 => 'Seventeen',
			18 => 'Eighteen',
			19 => 'Nineteen',
		);
	}

	/**
	 * Word representations for tens (20, 30, … 90).
	 *
	 * @return array
	 */
	protected static function get_words_tens() {
		return array(
			2 => 'Twenty',
			3 => 'Thirty',
			4 => 'Forty',
			5 => 'Fifty',
			6 => 'Sixty',
			7 => 'Seventy',
			8 => 'Eighty',
			9 => 'Ninety',
		);
	}

	public static function ajax_preview_invoice() {
		if ( ! check_ajax_referer( 'wcdi-preview-nonce', 'nonce', false ) ) {
			wp_send_json_error( __( 'Invalid preview security token. Please refresh the page.', 'rakeshdhiman-invoice-manager-woocommerce' ), 403 );
		}

		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( __( 'Insufficient permissions.', 'rakeshdhiman-invoice-manager-woocommerce' ), 403 );
		}

		// Nonce verified above via check_ajax_referer(). Every scalar value is
		// deep-sanitized through sanitize_preview_input_array() before use, and the
		// result is re-sanitized by WCDI_Settings::sanitize_preview_settings() below.
		$raw_settings  = isset( $_POST[ WCDI_Settings::OPTION_KEY ] ) && is_array( $_POST[ WCDI_Settings::OPTION_KEY ] ) ? self::sanitize_preview_input_array( wp_unslash( $_POST[ WCDI_Settings::OPTION_KEY ] ) ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$raw_form_data = isset( $_POST['formData'] ) && is_array( $_POST['formData'] ) ? self::sanitize_preview_input_array( wp_unslash( $_POST['formData'] ) ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$preview_input = self::normalize_preview_form_data( $raw_settings, $raw_form_data );
		$settings      = WCDI_Settings::sanitize_preview_settings( $preview_input );

		$order = self::get_sample_order();

		if ( ! $order ) {
			wp_send_json_error( __( 'No orders found. Please create an order first to preview the invoice.', 'rakeshdhiman-invoice-manager-woocommerce' ), 404 );
		}

		$invoice = self::build_invoice_data( $order, $settings );

		$is_custom_template = self::is_custom_template_enabled( $settings );

		if ( $is_custom_template ) {
			$invoice_body = self::render_custom_template( $invoice );
			$custom_css   = self::get_custom_template_css( $settings );
		} else {
			ob_start();
			include WCDI_PATH . 'templates/default-invoice-layout.php';
			$invoice_body = ob_get_clean();
			$custom_css   = '';
		}

		// Build complete HTML document for iFrame
		$html = self::build_preview_html( $invoice_body, $invoice, $is_custom_template, $custom_css );

		wp_send_json_success(
			array(
				'html'               => $html,
				'template_mode'      => $settings['template_mode'] ?? 'default',
				'is_custom_template' => $is_custom_template,
			)
		);
	}

	/**
	 * Build a complete standalone HTML document for the live-preview iframe.
	 *
	 * This string is returned via AJAX/JSON and injected into an iframe by
	 * JavaScript (admin-invoice-preview.js) — it is never dispatched as a
	 * normal WordPress page load, so there is no wp_head()/wp_footer() to
	 * print the enqueued styles automatically. Styles are still registered
	 * through wp_enqueue_style()/wp_add_inline_style() as usual; this method
	 * just captures wp_print_styles()'s output via output buffering and
	 * inlines it into the generated document itself.
	 */
	protected static function build_preview_html( $invoice_body, $invoice, $is_custom_template, $custom_css, $for_pdf = false ) {
		$accent_color    = ! empty( $invoice['accent_color'] ) ? sanitize_hex_color( $invoice['accent_color'] ) : '';
		// $wcdi_text_color = ! empty( $invoice['accent_color'] ) ? '#fff' : '#000';
		$wcdi_text_color = ( ! empty( $accent_color ) && ! in_array( strtolower( $accent_color ), array( '#fff', '#ffffff' ), true ) )
		? '#fff'
		: '#000';

		$style_handles = array();

		// Default invoice.css, loaded through the real enqueue API rather than
		// reading the file and hardcoding a <style> tag around its contents.
		if ( ! $is_custom_template ) {
			wp_enqueue_style( 'wcdi-invoice', WCDI_URL . 'assets/css/invoice.css', array(), WCDI_VERSION );
			$style_handles[] = 'wcdi-invoice';
		}

		// Add DOMPDF-friendly base styles for custom templates
		$dompdf_base_styles = '';
		if ( $is_custom_template ) {
			$dompdf_base_styles = '
			/* DOMPDF-friendly base styles for custom templates */
			* { box-sizing: border-box; }
			img { max-width: 100%; height: auto; }
			/* Ensure proper spacing */
			p, h1, h2, h3, h4, h5, h6 { margin: 0.5em 0; }
			/* Better table rendering */
			table { border-collapse: collapse; width: 100%; }
			td, th { padding: 4px 8px; vertical-align: top; }
			/* Clearfix for floated elements */
			.clearfix::after { content: ""; display: table; clear: both; }
			/* Prevent page breaks inside elements */
			.no-break { page-break-inside: avoid; }
			';
		}

		// Preview chrome + dynamic accent-color variables. This has no
		// physical file (it depends on per-request values), so it's
		// registered with a false src and attached as inline CSS - the
		// documented WordPress pattern for dynamic, file-less styles.
		if ( ! wp_style_is( 'wcdi-preview-base', 'registered' ) ) {
			wp_register_style( 'wcdi-preview-base', false, array(), WCDI_VERSION );
		}

		// Escaped late, at the point of use, even though it was already
		// sanitized on save (class-wcdi-settings.php) - defense in depth.
		$safe_custom_css = $is_custom_template ? wp_strip_all_tags( (string) $custom_css ) : '';

		// Accent color is applied via direct selector overrides rather than
		// a CSS custom property (:root + var()). Dompdf's CSS support does
		// not reliably resolve custom properties, which silently drops the
		// accent color in Dompdf-generated PDFs even though it works fine
		// in a real browser. Direct values work identically in both.
		$accent_overrides = '
		.wcdi-logo-initials{background:' . esc_html( $accent_color ) . ';color:' . esc_html( $wcdi_text_color ) . ';}
		.wcdi-logo-placeholder{
			background:' . esc_attr(
				in_array(
					strtolower( $accent_color ),
					array( '#fff', '#ffffff' ),
					true
				) ? '#000' : $accent_color
				) . ';
		}
		.wcdi-title{
			color:' . esc_attr(
				( '#fff' === strtolower( $accent_color ) || '#ffffff' === strtolower( $accent_color ) )
				? '#000'
				: $accent_color
				) . ';
		}
		.wcdi-products thead tr{background:' . esc_html( $accent_color ) . ';color:' . esc_html( $wcdi_text_color ) . ';}
		.wcdi-total-payable td{background:' . esc_html( $accent_color ) . ';color:' . esc_html( $wcdi_text_color ) . ';}
		.wcdi-custom-logo-placeholder{background:' . esc_html( $accent_color ) . ';color:#fff;}
		.wcdi-logo, .wcdi-custom-logo{max-height:' . absint( $invoice['settings']['logo_max_height'] ?? 54 ) . 'px !important;}
		';


		$preview_css = '
		body{font-size: 13px;margin:0;color:#111827;font-family:"DejaVu Sans",Arial,sans-serif;background: #fff;}
		.wcdi-company-line, .wcdi-billing-line{margin: 0;}
		table{width:100%; border-collapse:collapse;}
		.wcdi-products-table td {text-align: center;}
		.wcdi-products-table .wcdi-right {text-align: right;}
		.wcdi-products-table .wcdi-left{text-align: left;}
		.main-wrapper {background: #fff !important;}
		.wcdi-custom-logo{width:auto;object-fit: contain;}
		.wcdi-custom-logo-placeholder{display:inline-block;text-align:center;line-height:72px;width:72px;height:72px;border-radius:50%;font-size:24px;font-weight:700;}
		.wcdi-custom-signature{max-width:220px;height:auto;display:block;}
		.wcdi-custom-signature-line{width:180px;border-top:1px solid #111827;height:10px;margin-top: 30px;}
		.wcdi-products-table th,.wcdi-products-table td,.wcdi-bank-table td{border:1px solid #d1d5db;padding:8px;vertical-align:top;}
		.wcdi-page{margin: 24px auto 0; max-width: 900px; padding: 36px 40px 32px;}
		.wcdi-custom-page{width:100%;max-width:900px;min-height:1123px;background:#fff;margin:20px auto 30px;padding:36px 40px 32px;}
		.wcdi-custom-template-wrapper {position: relative;}
		.wcdi-custom-template-wrapper .wcdi-watermark-wrap {position: absolute;top: 50%;left: 50%;transform: translate(-50%, -50%);}

		@media print{
			body{background:#fff;}
			.wcdi-toolbar{display:none;}
			.wcdi-custom-page{max-width:none;margin:0;padding:0;}
		}
		' . $accent_overrides . '
		' . $dompdf_base_styles . '
		' . $safe_custom_css;

		if ( $for_pdf ) {
			$preview_css .= '
			@page { margin: 0; }
			body { margin: 0; background: #fff; }
			.wcdi-toolbar { display: none; }
			.wcdi-page,
			.wcdi-custom-page {
				margin: 0;
				padding: 36px 40px 32px;
				box-shadow: none;
				max-width: none;
				min-height: 0;
			}
			';
		}

		wp_add_inline_style( 'wcdi-preview-base', $preview_css );
		wp_enqueue_style( 'wcdi-preview-base' );
		$style_handles[] = 'wcdi-preview-base';

		// Capture the actual <link>/<style> markup WordPress generates for
		// the enqueued handles above, instead of writing it out by hand.
		ob_start();
		wp_print_styles( $style_handles );
		$styles_markup = ob_get_clean();

		$html = '<!DOCTYPE html>
		<html ' . get_language_attributes() . '>
		<head>
		<meta charset="' . esc_attr( get_bloginfo( 'charset' ) ) . '">
		<base href="' . esc_url( home_url( '/' ) ) . '">
		<meta name="viewport" content="width=device-width, initial-scale=1.0">
		<title>' . esc_html( $invoice['settings']['invoice_title'] ?? 'Invoice' ) . ' ' . esc_html( $invoice['invoice_number'] ?? '' ) . '</title>
		' . $styles_markup . '
		</head>
		<body>
		' . $invoice_body . '
		</body>
		</html>';

		return $html;
	}

	/**
	 * Recursively sanitize a raw (already-unslashed) preview input array.
	 *
	 * Array keys are cleaned with sanitize_text_field() and every scalar value is
	 * passed through sanitize_textarea_field() so multi-line fields (company
	 * address, notes, terms) keep their newlines while unsafe content is stripped.
	 * This is a defense-in-depth pass; values are re-sanitized field-by-field in
	 * WCDI_Settings::sanitize_preview_settings() afterwards.
	 *
	 * @since 2.0.8
	 * @param mixed $data Raw, already-unslashed input value.
	 * @return array|string Sanitized value.
	 */
	protected static function sanitize_preview_input_array( $data ) {
		if ( is_array( $data ) ) {
			$clean = array();

			foreach ( $data as $key => $value ) {
				$clean_key           = is_string( $key ) ? sanitize_text_field( $key ) : $key;
				$clean[ $clean_key ] = self::sanitize_preview_input_array( $value );
			}

			return $clean;
		}

		if ( is_scalar( $data ) ) {
			return sanitize_textarea_field( (string) $data );
		}

		return '';
	}

	protected static function normalize_preview_form_data( $raw_settings, $legacy_form_data = array() ) {
		$settings = array(
			'show_hsn_column'          => 'no',
			'delete_data_on_uninstall' => 'no',
		);

		foreach ( (array) $raw_settings as $key => $value ) {
			if ( is_string( $key ) && '' !== $key ) {
				$settings[ $key ] = $value;
			}
		}

		foreach ( (array) $legacy_form_data as $original_key => $value ) {
			if ( ! is_string( $original_key ) ) {
				continue;
			}

			if ( preg_match( '/^wcdi_settings\[([^\]]+)\]$/', $original_key, $matches ) ) {
				$settings[ $matches[1] ] = $value;
			}
		}

		return $settings;
	}

	// protected static function get_sample_order() {
	// 	$orders = wc_get_orders(
	// 		array(
	// 			'limit'   => 1,
	// 			'return'  => 'objects',
	// 			'orderby' => 'date',
	// 			'order'   => 'DESC',
	// 		)
	// 	);

	// 	return ! empty( $orders ) ? $orders[0] : null;
	// }

	protected static function get_sample_order() {
    $orders = wc_get_orders(
        array(
            'limit'   => 1,
            'return'  => 'objects',
            'orderby' => 'date',
            'order'   => 'DESC',
            'type'    => 'shop_order',
        )
		);

		return ! empty( $orders ) && $orders[0] instanceof WC_Order
			? $orders[0]
			: null;
	}

	/**
	 * Allow only the currency-symbol span from format_money().
	 *
	 * @param string $html Money HTML from format_money().
	 * @return string
	 */
	public static function sanitize_money_html( $html ) {
		return wp_kses(
			(string) $html,
			array(
				'span' => array(
					'class' => true,
					'style' => true,
				),
			)
		);
	}

}
