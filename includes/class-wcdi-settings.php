<?php
/**
 * Settings page, sanitization, and asset enqueue for the free plugin.
 *
 * @package WooCommerce_Dynamic_Invoice
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WCDI_Settings {
	const OPTION_KEY = 'wcdi_settings';
	const PAGE_SLUG  = 'wcdi-invoice-settings';

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'register_menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'register_settings' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_assets' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( WCDI_FILE ), array( __CLASS__, 'add_plugin_action_links' ) );

		// Export / Import handlers.
		add_action( 'admin_post_wcdi_export_settings', array( __CLASS__, 'handle_export_settings' ) );
		add_action( 'admin_post_wcdi_import_settings', array( __CLASS__, 'handle_import_settings' ) );
	}

	public static function activate() {
		$existing = get_option( self::OPTION_KEY, array() );
		$settings = wp_parse_args( $existing, self::get_defaults() );

		// Ensure next_invoice_number is always higher than the highest already stored.
		$settings['next_invoice_number'] = self::get_safe_next_invoice_number(
			absint( $settings['next_invoice_number'] )
		);

		update_option( self::OPTION_KEY, $settings );
	}

	/**
	 * Returns a safe next invoice number — at least 1 higher than the
	 * highest invoice sequence already stored across all orders.
	 *
	 * @since 2.0.2
	 * @param int $current Currently configured next invoice number.
	 * @return int
	 */
	public static function get_safe_next_invoice_number( $current = 1 ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$max_post = (int) $wpdb->get_var(
			"SELECT MAX(CAST(meta_value AS UNSIGNED)) FROM {$wpdb->postmeta}
			 WHERE meta_key = '_wcdi_invoice_sequence'"
		);

		$max_sequence = max( $current - 1, $max_post );

		$hpos_table = $wpdb->prefix . 'wc_orders_meta';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$table_exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $hpos_table ) );

		if ( $table_exists ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$max_hpos     = (int) $wpdb->get_var(
				"SELECT MAX(CAST(meta_value AS UNSIGNED)) FROM {$hpos_table}
				 WHERE meta_key = '_wcdi_invoice_sequence'"
			);
			$max_sequence = max( $max_sequence, $max_hpos );
		}

		return max( 1, $max_sequence + 1 );
	}

	public static function get_defaults() {
		$country_name  = '';
		$default_state = get_option( 'woocommerce_default_country', '' );

		if ( strpos( $default_state, ':' ) !== false ) {
			list( $default_state ) = explode( ':', $default_state, 2 );
		}

		if ( function_exists( 'WC' ) && WC() && isset( WC()->countries ) ) {
			$country_name = WC()->countries->countries[ $default_state ] ?? '';
		}

		$address_lines = array_filter(
			array(
				get_option( 'woocommerce_store_address', '' ),
				get_option( 'woocommerce_store_address_2', '' ),
				trim(
					implode(
						' ',
						array_filter(
							array(
								get_option( 'woocommerce_store_city', '' ),
								get_option( 'woocommerce_store_state', '' ),
								get_option( 'woocommerce_store_postcode', '' ),
							)
						)
					)
				),
				$country_name,
			)
		);

		return array(
			'invoice_title'             => 'INVOICE',
			'accent_color'              => '#5b2c8d',
			'company_name'              => get_bloginfo( 'name' ),
			'company_address'           => implode( "\n", $address_lines ),
			'company_phone'             => get_option( 'woocommerce_store_phone', '' ),
			'company_email'             => get_option( 'admin_email', '' ),
			'company_gstin'             => '',
			'company_gstin_label'       => 'Tax ID',
			'show_hsn_column'           => 'yes',
			'hsn_label'                 => 'HSN',
			'quantity_unit'             => 'Pcs',
			'logo_url'                  => '',
			'logo_id'                   => 0,
			'logo_max_height'           => 54,
			// --- New functionality: logo watermark defaults. ---
			'logo_watermark_enabled'    => 'no',
			'logo_watermark_opacity'    => 8,
			// --- End new functionality. ---
			'signature_url'             => '',
			'signature_label'           => 'For {{company_name}}',
			'notes'                     => 'Thank you for your business.',
			'terms'                     => 'This invoice is generated electronically and is valid without a physical signature. Please contact us for any billing-related queries.',
			'bank_account_name'         => get_bloginfo( 'name' ),
			'bank_account_number'       => '',
			'bank_ifsc'                 => '',
			'bank_name_branch'          => '',
			'delete_data_on_uninstall'  => 'no',
			'invoice_prefix'            => 'INV-',
			'next_invoice_number'       => 100001,
			'invoice_number_padding'    => 6,
			'invoice_date_format'       => '',
			'pdf_engine'                => 'auto',
			'browser_binary_path'       => '',
			'allow_remote_pdf_assets'   => 'no',
			'enable_packing_slip'       => 'yes',
			'enable_email_attachment'   => 'no',
			'email_attach_invoice_completed' => 'no',
			'email_attachment_types'    => array(),
			'email_attach_packing_slip' => 'no',
		);
	}

	public static function get_settings() {
		return wp_parse_args( get_option( self::OPTION_KEY, array() ), self::get_defaults() );
	}

	public static function update_settings( $settings ) {
		update_option( self::OPTION_KEY, wp_parse_args( $settings, self::get_defaults() ) );
	}

	public static function register_menu() {
		add_submenu_page(
			'woocommerce',
			__( 'Invoice Settings', 'rakeshdhiman-invoice-manager-woocommerce' ),
			__( 'Invoice Settings', 'rakeshdhiman-invoice-manager-woocommerce' ),
			'manage_woocommerce',
			self::PAGE_SLUG,
			array( __CLASS__, 'render_page' )
		);
	}

	public static function register_settings() {
		register_setting(
			'wcdi_settings_group',
			self::OPTION_KEY,
			array(
				'sanitize_callback' => array( __CLASS__, 'sanitize_settings' ),
				'default'           => self::get_defaults(),
			)
		);
	}

	public static function sanitize_settings( $input ) {
		$input = (array) $input;

		// When saving from the Tools tab only a few fields are present.
		// Skip hard "required" validation in that case so we don't show false errors.
		$is_tools_save = ! isset( $input['invoice_title'] ) && ! isset( $input['company_name'] );

		return self::sanitize_settings_data( $input, self::get_settings(), ! $is_tools_save );
	}

	public static function sanitize_preview_settings( $input ) {
		return self::sanitize_settings_data( $input, self::get_settings(), false );
	}

	protected static function sanitize_settings_data( $input, $current, $validate_required ) {
		$input  = (array) $input;
		$output = array();

		$output['invoice_title']       = sanitize_text_field( $input['invoice_title'] ?? $current['invoice_title'] );
		$sanitized_color                = sanitize_hex_color( $input['accent_color'] ?? '' );
		$output['accent_color']         = $sanitized_color ? $sanitized_color : $current['accent_color'];
		$output['company_name']        = sanitize_text_field( $input['company_name'] ?? $current['company_name'] );
		$output['company_address']     = sanitize_textarea_field( $input['company_address'] ?? $current['company_address'] );
		$output['company_phone']       = sanitize_text_field( $input['company_phone'] ?? $current['company_phone'] );
		$output['company_email']       = sanitize_email( $input['company_email'] ?? $current['company_email'] );
		$output['company_gstin']       = sanitize_text_field( $input['company_gstin'] ?? $current['company_gstin'] );
		$output['company_gstin_label'] = sanitize_text_field( $input['company_gstin_label'] ?? $current['company_gstin_label'] ?? 'Tax ID' );
		$output['company_gstin_label'] = '' !== trim( $output['company_gstin_label'] ) ? $output['company_gstin_label'] : 'Tax ID';
		// Helper for yes/no checkboxes: if the key is completely absent (Tools tab save), keep current value.
		$yes_no = static function ( $key, $default = 'no' ) use ( $input, $current ) {
			if ( ! array_key_exists( $key, $input ) ) {
				return $current[ $key ] ?? $default;
			}
			return 'yes' === wp_unslash( $input[ $key ] ) ? 'yes' : 'no';
		};

		$output['show_hsn_column']     = $yes_no( 'show_hsn_column', 'yes' );
		$output['hsn_label']           = sanitize_text_field( $input['hsn_label'] ?? $current['hsn_label'] );
		$output['hsn_label']           = '' !== $output['hsn_label'] ? $output['hsn_label'] : 'HSN';
		$output['quantity_unit'] = sanitize_text_field( $input['quantity_unit'] ?? $current['quantity_unit'] ?? 'Pcs' );
		$output['quantity_unit'] = '' !== trim( $output['quantity_unit'] ) ? $output['quantity_unit'] : 'Pcs';
		$output['logo_url']            = esc_url_raw( $input['logo_url'] ?? $current['logo_url'] );
		$output['logo_id']             = absint( $input['logo_id'] ?? $current['logo_id'] ?? 0 );
		if ( ! empty( $output['logo_id'] ) ) {
			$resolved = wp_get_attachment_url( $output['logo_id'] );
			if ( $resolved ) {
				$output['logo_url'] = esc_url_raw( $resolved );
			}
		}
		$output['logo_max_height']     = max( 10, min( 300, absint( $input['logo_max_height'] ?? $current['logo_max_height'] ?? 54 ) ) );
		// --- New functionality: logo watermark sanitization. ---
		$output['logo_watermark_enabled'] = $yes_no( 'logo_watermark_enabled', 'no' );
		$output['logo_watermark_opacity'] = max( 1, min( 50, absint( $input['logo_watermark_opacity'] ?? $current['logo_watermark_opacity'] ?? 8 ) ) );
		// --- End new functionality. ---
		$output['signature_url']            = esc_url_raw( $input['signature_url'] ?? $current['signature_url'] );
		$output['signature_label']          = sanitize_text_field( $input['signature_label'] ?? $current['signature_label'] );
		$output['notes']                    = sanitize_textarea_field( $input['notes'] ?? $current['notes'] );
		$output['terms']                    = sanitize_textarea_field( $input['terms'] ?? $current['terms'] );
		$output['bank_account_name']        = sanitize_text_field( $input['bank_account_name'] ?? $current['bank_account_name'] );
		$output['bank_account_number']      = sanitize_text_field( $input['bank_account_number'] ?? $current['bank_account_number'] );
		$output['bank_ifsc']                = sanitize_text_field( $input['bank_ifsc'] ?? $current['bank_ifsc'] );
		$output['bank_name_branch']         = sanitize_text_field( $input['bank_name_branch'] ?? $current['bank_name_branch'] );
		$output['delete_data_on_uninstall'] = $yes_no( 'delete_data_on_uninstall', 'no' );
		$output['invoice_prefix']           = sanitize_text_field( $input['invoice_prefix'] ?? $current['invoice_prefix'] );
		$output['next_invoice_number']      = max( 1, absint( $input['next_invoice_number'] ?? $current['next_invoice_number'] ) );
		$output['invoice_number_padding']   = max( 1, absint( $input['invoice_number_padding'] ?? $current['invoice_number_padding'] ) );
		$output['pdf_engine']               = in_array( $input['pdf_engine'] ?? '', array( 'auto', 'browser', 'dompdf' ), true ) ? $input['pdf_engine'] : $current['pdf_engine'];
		$output['invoice_date_format']      = sanitize_text_field( $input['invoice_date_format'] ?? $current['invoice_date_format'] ?? '' );
		$output['browser_binary_path']      = sanitize_text_field( $input['browser_binary_path'] ?? $current['browser_binary_path'] );
		$output['allow_remote_pdf_assets']  = $yes_no( 'allow_remote_pdf_assets', 'no' );
		$output['enable_packing_slip']      = $yes_no( 'enable_packing_slip', 'yes' );
		$output['enable_email_attachment']  = $yes_no( 'enable_email_attachment', 'no' );
		$output['email_attach_invoice_completed'] = $yes_no( 'email_attach_invoice_completed', 'no' );
		$output['email_attach_packing_slip'] = $yes_no( 'email_attach_packing_slip', 'no' );

		// email_attachment_types is validated against the Pro add-on's email type list when active.
		if ( class_exists( 'WCDI_Email_Handler' ) ) {
			$allowed_emails = array_keys( WCDI_Email_Handler::get_email_type_labels() );
			$raw_types      = isset( $input['email_attachment_types'] ) && is_array( $input['email_attachment_types'] ) ? $input['email_attachment_types'] : array();
			$raw_types      = array_map( 'sanitize_text_field', array_map( 'strval', $raw_types ) );
			$output['email_attachment_types'] = array_values( array_intersect( $raw_types, $allowed_emails ) );
		} else {
			$raw_types                        = isset( $input['email_attachment_types'] ) && is_array( $input['email_attachment_types'] ) ? $input['email_attachment_types'] : ( $current['email_attachment_types'] ?? array() );
			$output['email_attachment_types'] = array_values( array_map( 'sanitize_text_field', array_map( 'strval', (array) $raw_types ) ) );
		}

		// if ( $validate_required ) {
		// 	self::validate_required_settings( $output, $current, $input );

		// 	if ( class_exists( 'WCDI_PDF_Generator' ) ) {
		// 		WCDI_PDF_Generator::clear_cache();
		// 	}
		// }

		// return $output;
        if ( $validate_required ) {
			self::validate_required_settings( $output, $current, $input );

			if ( class_exists( 'WCDI_PDF_Generator' ) ) {
				WCDI_PDF_Generator::clear_cache();
			}

			// Show success notice only when no errors were added.
			$errors = get_settings_errors( self::OPTION_KEY );
			if ( empty( $errors ) ) {
				add_settings_error(
					self::OPTION_KEY,
					'settings_updated',
					__( 'Settings saved.', 'rakeshdhiman-invoice-manager-woocommerce' ),
					'success'
				);
			}
		}

		return $output;

	}

	protected static function validate_required_settings( &$output, $current, $input ) {
		$required_fields   = self::get_required_fields();
		$raw_email         = isset( $input['company_email'] ) ? trim( (string) wp_unslash( $input['company_email'] ) ) : '';
		$raw_logo_url      = isset( $input['logo_url'] ) ? trim( (string) wp_unslash( $input['logo_url'] ) ) : '';
		$raw_signature_url = isset( $input['signature_url'] ) ? trim( (string) wp_unslash( $input['signature_url'] ) ) : '';
		$invalid_fields    = array();

		if ( '' !== $raw_email && ! is_email( $raw_email ) ) {
			$invalid_fields[] = 'company_email';
			add_settings_error(
				self::OPTION_KEY,
				'company_email_invalid',
				__( 'Company Email must be a valid email address.', 'rakeshdhiman-invoice-manager-woocommerce' ),
				'error'
			);

			$output['company_email'] = $current['company_email'] ?? '';
		}

		if ( '' !== $raw_logo_url && ! wp_http_validate_url( $raw_logo_url ) ) {
			$invalid_fields[] = 'logo_url';
			add_settings_error(
				self::OPTION_KEY,
				'logo_url_invalid',
				__( 'Logo URL must be a valid URL.', 'rakeshdhiman-invoice-manager-woocommerce' ),
				'error'
			);

			$output['logo_url'] = $current['logo_url'] ?? '';
		}

		if ( '' !== $raw_signature_url && ! wp_http_validate_url( $raw_signature_url ) ) {
			$invalid_fields[] = 'signature_url';
			add_settings_error(
				self::OPTION_KEY,
				'signature_url_invalid',
				__( 'Signature URL must be a valid URL.', 'rakeshdhiman-invoice-manager-woocommerce' ),
				'error'
			);

			$output['signature_url'] = $current['signature_url'] ?? '';
		}

		foreach ( $required_fields as $field_key => $field_label ) {
			if ( in_array( $field_key, $invalid_fields, true ) ) {
				continue;
			}

			if ( '' !== trim( (string) $output[ $field_key ] ) ) {
				continue;
			}

			add_settings_error(
				self::OPTION_KEY,
				$field_key . '_required',
				sprintf(
					/* translators: %s: field label */
					__( '%s is required.', 'rakeshdhiman-invoice-manager-woocommerce' ),
					$field_label
				),
				'error'
			);

			$output[ $field_key ] = $current[ $field_key ] ?? '';
		}
	}

	public static function get_allowed_template_html() {
		$allowed      = wp_kses_allowed_html( 'post' );
		$global_attrs = array(
			'class'       => true,
			'id'          => true,
			'style'       => true,
			'title'       => true,
			'role'        => true,
			'width'       => true,
			'height'      => true,
			'align'       => true,
			'valign'      => true,
			'colspan'     => true,
			'rowspan'     => true,
			'cellpadding' => true,
			'cellspacing' => true,
			'scope'       => true,
			'href'        => true,
			'target'      => true,
			'rel'         => true,
			'src'         => true,
			'alt'         => true,
		);
		$tags         = array(
			'div',
			'section',
			'article',
			'header',
			'footer',
			'main',
			'aside',
			'span',
			'p',
			'strong',
			'em',
			'b',
			'i',
			'u',
			'small',
			'br',
			'hr',
			'h1',
			'h2',
			'h3',
			'h4',
			'h5',
			'h6',
			'table',
			'thead',
			'tbody',
			'tfoot',
			'tr',
			'th',
			'td',
			'ul',
			'ol',
			'li',
			'img',
			'a',
		);

		foreach ( $tags as $tag ) {
			$allowed[ $tag ] = isset( $allowed[ $tag ] ) ? array_merge( $allowed[ $tag ], $global_attrs ) : $global_attrs;
		}

		return $allowed;
	}

	public static function enqueue_assets( $hook ) {
		if ( 'woocommerce_page_' . self::PAGE_SLUG !== $hook ) {
			return;
		}

		wp_enqueue_media();

		$suffix = defined( 'SCRIPT_DEBUG' ) && SCRIPT_DEBUG ? '' : '.min';

		// Preview CSS.
		wp_enqueue_style(
			'wcdi-admin-preview',
			WCDI_URL . 'assets/css/admin-invoice-preview' . $suffix . '.css',
			array( 'dashicons' ),
			WCDI_VERSION
		);

		wp_add_inline_style(
			'wcdi-admin-preview',
			':root {--wcdi-border: #c3c4c7;--wcdi-radius: 8px;}
			.wcdi-pro-compare { margin: 30px 0;}
			.wcdi-pro-compare h2 { text-align: center; font-size: 20px; font-weight: 600; margin: 0 0 4px; }
			.wcdi-pro-compare .wcdi-pro-compare-sub { text-align: center; font-size: 13px; color: #646970; margin: 0 0 20px; }
			.wcdi-pro-compare-plans { display: grid; grid-template-columns: 1fr 1fr; gap: 16px; margin-bottom: 24px; }
			.wcdi-pro-compare-plan { background: #fff; border: 1px solid var(--wcdi-border); border-radius: var(--wcdi-radius); padding: 18px; text-align: center; }
			.wcdi-pro-compare-plan.is-pro { border: 2px solid var(--wp-admin-theme-color); position: relative; }
			.wcdi-pro-compare-badge { position: absolute; top: -11px; left: 50%; transform: translateX(-50%); background: var(--wp-admin-theme-color); color: #fff; font-size: 11px; font-weight: 600; padding: 3px 12px; border-radius: 4px; white-space: nowrap; }
			.wcdi-pro-compare-plan-label { font-size: 12px; color: #646970; margin: 0 0 4px; text-transform: uppercase; letter-spacing: .04em; }
			.wcdi-pro-compare-plan-name { font-size: 18px; font-weight: 600; margin: 0; }
			.wcdi-pro-compare-plan-price { font-size: 22px; font-weight: 700; margin: 8px 0 4px; }
			.wcdi-pro-compare-plan-note { font-size: 12px; color: #646970; margin: 0 0 16px; }
			.wcdi-pro-compare-btn { display: inline-block; width: 100%; box-sizing: border-box; padding: 10px 0; border-radius: 4px; font-size: 13px; font-weight: 600; text-decoration: none; text-align: center; }
			.wcdi-pro-compare-btn-outline { border: 1px solid #8c8f94; color: #1d2327; background: #fff; }
			.wcdi-pro-compare-btn-fill { border: 1px solid var(--wp-admin-theme-color); background: var(--wp-admin-theme-color); color: #fff; }
			.wcdi-pro-compare-table { background: #fff; border: 1px solid var(--wcdi-border); border-radius: var(--wcdi-radius); overflow: hidden; }
			.wcdi-pro-compare-row-head { display: grid; grid-template-columns: 2fr 1fr 1fr; background: #f6f7f7; border-bottom: 1px solid var(--wcdi-border); padding: 10px 16px; font-size: 12px; font-weight: 600; text-transform: uppercase; letter-spacing: .04em; color: #646970; }
			.wcdi-pro-compare-row-head span:nth-child(2), .wcdi-pro-compare-row-head span:nth-child(3) { text-align: center; }
			.wcdi-pro-compare-row-head span:nth-child(3) { color: var(--wp-admin-theme-color); }
			.wcdi-pro-compare-section { display: grid; grid-template-columns: 2fr 1fr 1fr; background: #f6f7f7; border-bottom: 1px solid var(--wcdi-border); padding: 8px 16px 4px; font-size: 11px; font-weight: 600; color: #646970; text-transform: uppercase; letter-spacing: .03em; }
			.wcdi-pro-compare-row { display: grid; grid-template-columns: 2fr 1fr 1fr; padding: 10px 16px; border-bottom: 1px solid var(--wcdi-border); align-items: center; }
			.wcdi-pro-compare-row:last-child { border-bottom: none; }
			.wcdi-pro-compare-feat { font-size: 13px; color: #1d2327; }
			.wcdi-pro-compare-feat small { display: block; font-size: 11px; color: #646970; margin-top: 1px; }
			.wcdi-pro-compare-yes { text-align: center; color: #00a32a; font-size: 16px; }
			.wcdi-pro-compare-no { text-align: center; color: #a7aaad; font-size: 16px; }
			.wcdi-pro-compare-cta { margin-top: 16px; text-align: center; }
			.wcdi-pro-compare-cta a { display: inline-block; padding: 11px 28px; background: var(--wp-admin-theme-color); border-radius: 4px; font-size: 14px; font-weight: 600; color: #fff; text-decoration: none; }
			.wcdi-pro-compare-cta p { font-size: 12px; color: #646970; margin: 10px 0 0; }'
		);

		// Preview JavaScript.
		wp_enqueue_script(
			'wcdi-admin-preview',
			WCDI_URL . 'assets/js/admin-invoice-preview' . $suffix . '.js',
			array(),
			WCDI_VERSION,
			true
		);

		wp_localize_script(
			'wcdi-admin-preview',
			'wcdiAdminPreview',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( 'wcdi-preview-nonce' ),
				'i18n'    => array(
					'nonceMissing'   => __( 'Security nonce not found. Please refresh the page.', 'rakeshdhiman-invoice-manager-woocommerce' ),
					'networkError'   => __( 'Network response was not OK.', 'rakeshdhiman-invoice-manager-woocommerce' ),
					'invalidJson'    => __( 'Invalid server response. Please try again.', 'rakeshdhiman-invoice-manager-woocommerce' ),
					'previewFailed'  => __( 'Failed to generate preview.', 'rakeshdhiman-invoice-manager-woocommerce' ),
					'previewErrored' => __( 'An error occurred while updating the preview.', 'rakeshdhiman-invoice-manager-woocommerce' ),
				),
			)
		);

		// Admin Script.
		wp_enqueue_script(
			'wcdi-admin',
			WCDI_URL . 'assets/js/admin' . $suffix . '.js',
			array( 'jquery' ),
			WCDI_VERSION,
			true
		);

		wp_localize_script(
			'wcdi-admin',
			'wcdiAdminMedia',
			array(
				'selectTitle' => __( 'Select image', 'rakeshdhiman-invoice-manager-woocommerce' ),
				'useImage'    => __( 'Use image', 'rakeshdhiman-invoice-manager-woocommerce' ),
			)
		);
	}

	public static function add_plugin_action_links( $links ) {
		$url = admin_url( 'admin.php?page=' . self::PAGE_SLUG );

		array_unshift(
			$links,
			sprintf(
				'<a href="%s">%s</a>',
				esc_url( $url ),
				esc_html__( 'Settings', 'rakeshdhiman-invoice-manager-woocommerce' )
			)
		);

		return $links;
	}

	/**
	 * Export current settings as a JSON file download.
	 */
	public static function handle_export_settings() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You do not have permission to export settings.', 'rakeshdhiman-invoice-manager-woocommerce' ) );
		}

		check_admin_referer( 'wcdi_export_settings' );

		$settings = self::get_settings();

		// Remove transient / runtime-only keys if any appear in future.
		unset( $settings['next_invoice_number'] ); // Optional: keep sequence local to site. Comment out if you want to export it.

		$filename = 'wcdi-settings-' . gmdate( 'Y-m-d' ) . '.json';
		$json     = wp_json_encode( $settings, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE );

		nocache_headers();
		header( 'Content-Type: application/json; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . $filename . '"' );
		header( 'Content-Length: ' . strlen( $json ) );

		echo $json; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		exit;
	}

	/**
	 * Import settings from an uploaded JSON file.
	 */
	public static function handle_import_settings() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You do not have permission to import settings.', 'rakeshdhiman-invoice-manager-woocommerce' ) );
		}

		check_admin_referer( 'wcdi_import_settings' );

		$redirect = admin_url( 'admin.php?page=' . self::PAGE_SLUG . '&tab=tools' );

		if ( empty( $_FILES['wcdi_import_file']['tmp_name'] ) || ! is_uploaded_file( $_FILES['wcdi_import_file']['tmp_name'] ) ) {
			wp_safe_redirect( add_query_arg( 'wcdi_import', 'error_no_file', $redirect ) );
			exit;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$raw = file_get_contents( $_FILES['wcdi_import_file']['tmp_name'] );

		if ( false === $raw ) {
			wp_safe_redirect( add_query_arg( 'wcdi_import', 'error_read', $redirect ) );
			exit;
		}

		$data = json_decode( $raw, true );

		if ( ! is_array( $data ) ) {
			wp_safe_redirect( add_query_arg( 'wcdi_import', 'error_invalid', $redirect ) );
			exit;
		}

		// Sanitize using the same logic as normal settings save (without required-field hard validation).
		$sanitized = self::sanitize_settings_data( $data, self::get_settings(), false );

		// Preserve the current next_invoice_number so import doesn't reset numbering.
		$current = self::get_settings();
		if ( isset( $current['next_invoice_number'] ) ) {
			$sanitized['next_invoice_number'] = $current['next_invoice_number'];
		}

		update_option( self::OPTION_KEY, $sanitized );

		wp_safe_redirect( add_query_arg( 'wcdi_import', 'success', $redirect ) );
		exit;
	}

	public static function render_page() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}

		$settings      = self::get_settings();
		$preview_nonce = wp_create_nonce( 'wcdi-preview-nonce' );

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$current_tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'general';
		if ( ! in_array( $current_tab, array( 'general', 'tools' ), true ) ) {
			$current_tab = 'general';
		}

		$base_url = admin_url( 'admin.php?page=' . self::PAGE_SLUG );
		?>
		<div class="wrap wcdi-admin-wrap">

			<div class="wcdi-page-header">
				<div class="wcdi-page-header-icon" aria-hidden="true">
					<span class="dashicons dashicons-media-spreadsheet"></span>
				</div>
				<div class="wcdi-page-header-text">
					<div class="wcdi-page-title"><?php esc_html_e( 'Invoice Settings', 'rakeshdhiman-invoice-manager-woocommerce' ); ?></div>
					<p><?php esc_html_e( 'Control the business details and invoice layout used on every generated WooCommerce invoice.', 'rakeshdhiman-invoice-manager-woocommerce' ); ?></p>
				</div>
				<?php if ( wcdi_is_pro_active() ) : ?>
					<span class="wcdi-pro-pill"><?php esc_html_e( 'Pro Active', 'rakeshdhiman-invoice-manager-woocommerce' ); ?></span>
				<?php endif; ?>
			</div>

			<h1 class="screen-reader-text"><?php esc_html_e( 'Invoice Settings', 'rakeshdhiman-invoice-manager-woocommerce' ); ?></h1>

			<?php settings_errors( self::OPTION_KEY ); ?>

			<?php
			// Import status notices.
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			if ( isset( $_GET['wcdi_import'] ) ) {
				// phpcs:ignore WordPress.Security.NonceVerification.Recommended
				$import_status = sanitize_key( wp_unslash( $_GET['wcdi_import'] ) );
				$messages      = array(
					'success'       => array( 'success', __( 'Settings imported successfully.', 'rakeshdhiman-invoice-manager-woocommerce' ) ),
					'error_no_file' => array( 'error', __( 'Please choose a JSON file to import.', 'rakeshdhiman-invoice-manager-woocommerce' ) ),
					'error_read'    => array( 'error', __( 'Could not read the uploaded file.', 'rakeshdhiman-invoice-manager-woocommerce' ) ),
					'error_invalid' => array( 'error', __( 'The uploaded file is not valid JSON.', 'rakeshdhiman-invoice-manager-woocommerce' ) ),
				);
				if ( isset( $messages[ $import_status ] ) ) {
					list( $type, $msg ) = $messages[ $import_status ];
					printf(
						'<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>',
						esc_attr( $type ),
						esc_html( $msg )
					);
				}
			}
			?>

			<nav class="nav-tab-wrapper wcdi-nav-tabs" style="margin-bottom: 20px;">
				<a href="<?php echo esc_url( $base_url . '&tab=general' ); ?>" class="nav-tab <?php echo 'general' === $current_tab ? 'nav-tab-active' : ''; ?>">
					<?php esc_html_e( 'General', 'rakeshdhiman-invoice-manager-woocommerce' ); ?>
				</a>
				<a href="<?php echo esc_url( $base_url . '&tab=tools' ); ?>" class="nav-tab <?php echo 'tools' === $current_tab ? 'nav-tab-active' : ''; ?>">
					<?php esc_html_e( 'Tools', 'rakeshdhiman-invoice-manager-woocommerce' ); ?>
				</a>
			</nav>

			<?php if ( 'general' === $current_tab ) : ?>
				<p class="wcdi-required-note"><?php esc_html_e( 'Fields marked Required must be filled before saving. Optional fields can be left blank and will be hidden on the invoice.', 'rakeshdhiman-invoice-manager-woocommerce' ); ?></p>
			<?php endif; ?>

			<div class="wcdi-settings-container">
				<div class="wcdi-settings-form">
					<form method="post" action="options.php" id="wcdi-settings-form">
						<?php settings_fields( 'wcdi_settings_group' ); ?>

						<?php if ( 'general' === $current_tab ) : ?>

						<div class="wcdi-card">
							<h2 class="wcdi-card-title"><span class="dashicons dashicons-art"></span><?php esc_html_e( 'Branding', 'rakeshdhiman-invoice-manager-woocommerce' ); ?></h2>
							<table class="form-table" role="presentation">
								<tbody>
									<tr>
										<th scope="row"><label for="wcdi_invoice_title"><?php esc_html_e( 'Invoice Title', 'rakeshdhiman-invoice-manager-woocommerce' ); ?> <?php self::render_required_badge(); ?></label></th>
										<td><input name="<?php echo esc_attr( self::OPTION_KEY ); ?>[invoice_title]" id="wcdi_invoice_title" type="text" class="regular-text wcdi-preview-input" value="<?php echo esc_attr( $settings['invoice_title'] ); ?>" required aria-required="true"></td>
									</tr>
									<tr>
										<th scope="row"><label for="wcdi_accent_color"><?php esc_html_e( 'Accent Color', 'rakeshdhiman-invoice-manager-woocommerce' ); ?></label></th>
										<td><input name="<?php echo esc_attr( self::OPTION_KEY ); ?>[accent_color]" id="wcdi_accent_color" type="color" class="regular-text wcdi-preview-input" value="<?php echo esc_attr( $settings['accent_color'] ); ?>"></td>
									</tr>
									<tr>
										<th scope="row"><label for="wcdi_logo_url"><?php esc_html_e( 'Logo URL', 'rakeshdhiman-invoice-manager-woocommerce' ); ?> <?php self::render_required_badge(); ?></label></th>
										<td>
											<div class="wcdi-input-with-button">
												<input name="<?php echo esc_attr( self::OPTION_KEY ); ?>[logo_url]" id="wcdi_logo_url" type="url" class="regular-text wcdi-media-target wcdi-preview-input" value="<?php echo esc_attr( $settings['logo_url'] ); ?>" required aria-required="true">
												<input type="hidden" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[logo_id]" id="wcdi_logo_id" class="wcdi-media-id" value="<?php echo esc_attr( $settings['logo_id'] ?? 0 ); ?>">
												<button type="button" class="button wcdi-media-button" data-target="#wcdi_logo_url" data-id-target="#wcdi_logo_id"><?php esc_html_e( 'Choose Image', 'rakeshdhiman-invoice-manager-woocommerce' ); ?></button>
											</div>
										</td>
									</tr>
									<tr>
										<th scope="row"><label for="wcdi_logo_max_height"><?php esc_html_e( 'Logo Max Height (px)', 'rakeshdhiman-invoice-manager-woocommerce' ); ?></label></th>
										<td>
											<input name="<?php echo esc_attr( self::OPTION_KEY ); ?>[logo_max_height]" id="wcdi_logo_max_height" type="number" min="54" max="300" step="1" class="small-text wcdi-preview-input" value="<?php echo esc_attr( $settings['logo_max_height'] ?? 54 ); ?>">
											<p class="description"><?php esc_html_e( 'Maximum height the logo is scaled to on the invoice, in pixels. Default is 54.', 'rakeshdhiman-invoice-manager-woocommerce' ); ?></p>
										</td>
									</tr>
									<?php // --- New functionality: logo watermark fields. --- ?>
									<tr>
										<th scope="row"><label for="wcdi_logo_watermark_enabled"><?php esc_html_e( 'Logo Watermark', 'rakeshdhiman-invoice-manager-woocommerce' ); ?></label></th>
										<td>
											<label class="wcdi-toggle-label" for="wcdi_logo_watermark_enabled">
												<input name="<?php echo esc_attr( self::OPTION_KEY ); ?>[logo_watermark_enabled]" id="wcdi_logo_watermark_enabled" type="checkbox" class="wcdi-preview-input" value="yes" <?php checked( $settings['logo_watermark_enabled'] ?? 'no', 'yes' ); ?>>
												<?php esc_html_e( 'Show the logo as a faded watermark behind the invoice content.', 'rakeshdhiman-invoice-manager-woocommerce' ); ?>
											</label>
											<p class="description"><?php esc_html_e( 'Reuses the logo uploaded above. Has no effect if no logo is set.', 'rakeshdhiman-invoice-manager-woocommerce' ); ?></p>
										</td>
									</tr>
									<tr>
										<th scope="row"><label for="wcdi_logo_watermark_opacity"><?php esc_html_e( 'Watermark Opacity (%)', 'rakeshdhiman-invoice-manager-woocommerce' ); ?></label></th>
										<td>
											<input name="<?php echo esc_attr( self::OPTION_KEY ); ?>[logo_watermark_opacity]" id="wcdi_logo_watermark_opacity" type="number" min="1" max="50" step="1" class="small-text wcdi-preview-input" value="<?php echo esc_attr( $settings['logo_watermark_opacity'] ?? 8 ); ?>">
											<p class="description"><?php esc_html_e( 'How faint the watermark appears. Lower is fainter. Default is 8.', 'rakeshdhiman-invoice-manager-woocommerce' ); ?></p>
										</td>
									</tr>
									<?php // --- End new functionality. --- ?>
									<tr>
										<th scope="row"><label for="wcdi_signature_url"><?php esc_html_e( 'Signature URL', 'rakeshdhiman-invoice-manager-woocommerce' ); ?></label></th>
										<td>
											<div class="wcdi-input-with-button">
												<input name="<?php echo esc_attr( self::OPTION_KEY ); ?>[signature_url]" id="wcdi_signature_url" type="url" class="regular-text wcdi-media-target wcdi-preview-input" value="<?php echo esc_attr( $settings['signature_url'] ); ?>">
												<button type="button" class="button wcdi-media-button" data-target="#wcdi_signature_url"><?php esc_html_e( 'Choose Image', 'rakeshdhiman-invoice-manager-woocommerce' ); ?></button>
											</div>
										</td>
									</tr>
									<tr>
										<th scope="row"><label for="wcdi_signature_label"><?php esc_html_e( 'Signature Label', 'rakeshdhiman-invoice-manager-woocommerce' ); ?></label></th>
										<td>
											<input name="<?php echo esc_attr( self::OPTION_KEY ); ?>[signature_label]" id="wcdi_signature_label" type="text" class="regular-text wcdi-preview-input" value="<?php echo esc_attr( $settings['signature_label'] ); ?>">
											<p class="description"><?php esc_html_e( 'Shown below the signature. You can use {{company_name}} in this text.', 'rakeshdhiman-invoice-manager-woocommerce' ); ?></p>
										</td>
									</tr>
								</tbody>
							</table>
						</div>

						<div class="wcdi-card">
							<h2 class="wcdi-card-title"><span class="dashicons dashicons-building"></span><?php esc_html_e( 'Company Details', 'rakeshdhiman-invoice-manager-woocommerce' ); ?></h2>
							<table class="form-table" role="presentation">
								<tbody>
									<tr>
										<th scope="row"><label for="wcdi_company_name"><?php esc_html_e( 'Company Name', 'rakeshdhiman-invoice-manager-woocommerce' ); ?> <?php self::render_required_badge(); ?></label></th>
										<td><input name="<?php echo esc_attr( self::OPTION_KEY ); ?>[company_name]" id="wcdi_company_name" type="text" class="regular-text wcdi-preview-input" value="<?php echo esc_attr( $settings['company_name'] ); ?>" required aria-required="true"></td>
									</tr>
									<tr>
										<th scope="row"><label for="wcdi_company_address"><?php esc_html_e( 'Company Address', 'rakeshdhiman-invoice-manager-woocommerce' ); ?> <?php self::render_required_badge(); ?></label></th>
										<td><textarea name="<?php echo esc_attr( self::OPTION_KEY ); ?>[company_address]" id="wcdi_company_address" rows="5" class="large-text wcdi-preview-input" required aria-required="true"><?php echo esc_textarea( $settings['company_address'] ); ?></textarea></td>
									</tr>
									<tr>
										<th scope="row"><label for="wcdi_company_phone"><?php esc_html_e( 'Company Phone', 'rakeshdhiman-invoice-manager-woocommerce' ); ?> <?php self::render_required_badge(); ?></label></th>
										<td><input name="<?php echo esc_attr( self::OPTION_KEY ); ?>[company_phone]" id="wcdi_company_phone" type="text" class="regular-text wcdi-preview-input" value="<?php echo esc_attr( $settings['company_phone'] ); ?>" required aria-required="true"></td>
									</tr>
									<tr>
										<th scope="row"><label for="wcdi_company_email"><?php esc_html_e( 'Company Email', 'rakeshdhiman-invoice-manager-woocommerce' ); ?> <?php self::render_required_badge(); ?></label></th>
										<td><input name="<?php echo esc_attr( self::OPTION_KEY ); ?>[company_email]" id="wcdi_company_email" type="email" class="regular-text wcdi-preview-input" value="<?php echo esc_attr( $settings['company_email'] ); ?>" required aria-required="true"></td>
									</tr>
									<tr>
										<th scope="row"><label for="wcdi_company_gstin_label"><?php esc_html_e( 'Tax ID Label', 'rakeshdhiman-invoice-manager-woocommerce' ); ?></label></th>
										<td>
											<input name="<?php echo esc_attr( self::OPTION_KEY ); ?>[company_gstin_label]" id="wcdi_company_gstin_label" type="text" class="regular-text wcdi-preview-input" value="<?php echo esc_attr( $settings['company_gstin_label'] ?? 'Tax ID' ); ?>">
											<p class="description"><?php esc_html_e( 'Label printed before the Tax ID on the invoice. Examples: GSTIN, VAT Number, ABN, EIN, CRN.', 'rakeshdhiman-invoice-manager-woocommerce' ); ?></p>
										</td>
									</tr>
									<tr>
										<th scope="row"><label for="wcdi_company_gstin"><?php esc_html_e( 'Tax ID / VAT Number', 'rakeshdhiman-invoice-manager-woocommerce' ); ?></label></th>
										<td><input name="<?php echo esc_attr( self::OPTION_KEY ); ?>[company_gstin]" id="wcdi_company_gstin" type="text" class="regular-text wcdi-preview-input" value="<?php echo esc_attr( $settings['company_gstin'] ); ?>"></td>
									</tr>
								</tbody>
							</table>
						</div>

						<div class="wcdi-card">
							<h2 class="wcdi-card-title"><span class="dashicons dashicons-list-view"></span><?php esc_html_e( 'Product Table &amp; HSN', 'rakeshdhiman-invoice-manager-woocommerce' ); ?></h2>
							<table class="form-table" role="presentation">
								<tbody>
									<tr>
										<th scope="row"><label for="wcdi_show_hsn_column"><?php esc_html_e( 'Show HSN Column', 'rakeshdhiman-invoice-manager-woocommerce' ); ?></label></th>
										<td>
											<label class="wcdi-toggle-label" for="wcdi_show_hsn_column">
												<input name="<?php echo esc_attr( self::OPTION_KEY ); ?>[show_hsn_column]" id="wcdi_show_hsn_column" type="checkbox" class="wcdi-preview-input" value="yes" <?php checked( $settings['show_hsn_column'], 'yes' ); ?>>
												<?php esc_html_e( 'Display the HSN column on invoices.', 'rakeshdhiman-invoice-manager-woocommerce' ); ?>
											</label>
										</td>
									</tr>
									<tr>
										<th scope="row"><label for="wcdi_hsn_label"><?php esc_html_e( 'HSN Label', 'rakeshdhiman-invoice-manager-woocommerce' ); ?></label></th>
										<td>
											<input name="<?php echo esc_attr( self::OPTION_KEY ); ?>[hsn_label]" id="wcdi_hsn_label" type="text" class="regular-text wcdi-preview-input" value="<?php echo esc_attr( $settings['hsn_label'] ); ?>">
											<p class="description"><?php esc_html_e( 'Change the HSN column text, for example HSN, SAC or any custom label.', 'rakeshdhiman-invoice-manager-woocommerce' ); ?></p>
										</td>
									</tr>
									<tr>
									<th scope="row"><label for="wcdi_quantity_unit"><?php esc_html_e( 'Quantity unit', 'rakeshdhiman-invoice-manager-woocommerce' ); ?></label></th>
									<td>
										<input name="<?php echo esc_attr( self::OPTION_KEY ); ?>[quantity_unit]" id="wcdi_quantity_unit" type="text" class="regular-text wcdi-preview-input" value="<?php echo esc_attr( $settings['quantity_unit'] ?? 'Pcs' ); ?>">
										<p class="description"><?php esc_html_e( 'Default unit on the invoice, for example Pcs, Kg, or Box. A product can override this.', 'rakeshdhiman-invoice-manager-woocommerce' ); ?></p>
									</td>
								</tr>
								</tbody>
							</table>
						</div>

						<div class="wcdi-card">
							<h2 class="wcdi-card-title"><span class="dashicons dashicons-money-alt"></span><?php esc_html_e( 'Bank Details', 'rakeshdhiman-invoice-manager-woocommerce' ); ?></h2>
							<table class="form-table" role="presentation">
								<tbody>
									<tr>
										<th scope="row"><label for="wcdi_bank_account_name"><?php esc_html_e( 'Bank Account Name', 'rakeshdhiman-invoice-manager-woocommerce' ); ?></label></th>
										<td><input name="<?php echo esc_attr( self::OPTION_KEY ); ?>[bank_account_name]" id="wcdi_bank_account_name" type="text" class="regular-text wcdi-preview-input" value="<?php echo esc_attr( $settings['bank_account_name'] ); ?>"></td>
									</tr>
									<tr>
										<th scope="row"><label for="wcdi_bank_account_number"><?php esc_html_e( 'Bank Account Number', 'rakeshdhiman-invoice-manager-woocommerce' ); ?></label></th>
										<td><input name="<?php echo esc_attr( self::OPTION_KEY ); ?>[bank_account_number]" id="wcdi_bank_account_number" type="text" class="regular-text wcdi-preview-input" value="<?php echo esc_attr( $settings['bank_account_number'] ); ?>"></td>
									</tr>
									<tr>
										<th scope="row"><label for="wcdi_bank_ifsc"><?php esc_html_e( 'IFSC / SWIFT / BIC', 'rakeshdhiman-invoice-manager-woocommerce' ); ?></label></th>
										<td><input name="<?php echo esc_attr( self::OPTION_KEY ); ?>[bank_ifsc]" id="wcdi_bank_ifsc" type="text" class="regular-text wcdi-preview-input" value="<?php echo esc_attr( $settings['bank_ifsc'] ); ?>"></td>
									</tr>
									<tr>
										<th scope="row"><label for="wcdi_bank_name_branch"><?php esc_html_e( 'Bank &amp; Branch / Name', 'rakeshdhiman-invoice-manager-woocommerce' ); ?></label></th>
										<td><input name="<?php echo esc_attr( self::OPTION_KEY ); ?>[bank_name_branch]" id="wcdi_bank_name_branch" type="text" class="regular-text wcdi-preview-input" value="<?php echo esc_attr( $settings['bank_name_branch'] ); ?>"></td>
									</tr>
								</tbody>
							</table>
						</div>

						<div class="wcdi-card">
							<h2 class="wcdi-card-title"><span class="dashicons dashicons-text-page"></span><?php esc_html_e( 'Notes &amp; Terms', 'rakeshdhiman-invoice-manager-woocommerce' ); ?></h2>
							<table class="form-table" role="presentation">
								<tbody>
									<tr>
										<th scope="row"><label for="wcdi_notes"><?php esc_html_e( 'Notes', 'rakeshdhiman-invoice-manager-woocommerce' ); ?></label></th>
										<td><textarea name="<?php echo esc_attr( self::OPTION_KEY ); ?>[notes]" id="wcdi_notes" rows="3" class="large-text wcdi-preview-input"><?php echo esc_textarea( $settings['notes'] ); ?></textarea></td>
									</tr>
									<tr>
										<th scope="row"><label for="wcdi_terms"><?php esc_html_e( 'Terms and Conditions', 'rakeshdhiman-invoice-manager-woocommerce' ); ?></label></th>
										<td><textarea name="<?php echo esc_attr( self::OPTION_KEY ); ?>[terms]" id="wcdi_terms" rows="4" class="large-text wcdi-preview-input"><?php echo esc_textarea( $settings['terms'] ); ?></textarea></td>
									</tr>
								</tbody>
							</table>
						</div>

						<div class="wcdi-card">
							<h2 class="wcdi-card-title"><span class="dashicons dashicons-tag"></span><?php esc_html_e( 'Invoice Numbering', 'rakeshdhiman-invoice-manager-woocommerce' ); ?></h2>
							<table class="form-table" role="presentation">
								<tbody>
									<tr>
										<th scope="row"><label for="wcdi_invoice_prefix"><?php esc_html_e( 'Invoice Prefix', 'rakeshdhiman-invoice-manager-woocommerce' ); ?></label></th>
										<td><input name="<?php echo esc_attr( self::OPTION_KEY ); ?>[invoice_prefix]" id="wcdi_invoice_prefix" type="text" class="regular-text wcdi-preview-input" value="<?php echo esc_attr( $settings['invoice_prefix'] ); ?>"></td>
									</tr>
									<tr>
										<th scope="row"><label for="wcdi_next_invoice_number"><?php esc_html_e( 'Next Invoice Number', 'rakeshdhiman-invoice-manager-woocommerce' ); ?></label></th>
										<td><input name="<?php echo esc_attr( self::OPTION_KEY ); ?>[next_invoice_number]" id="wcdi_next_invoice_number" type="number" min="1" class="small-text" value="<?php echo esc_attr( $settings['next_invoice_number'] ); ?>"></td>
									</tr>
									<tr>
										<th scope="row"><label for="wcdi_invoice_number_padding"><?php esc_html_e( 'Number Padding', 'rakeshdhiman-invoice-manager-woocommerce' ); ?></label></th>
										<td><input name="<?php echo esc_attr( self::OPTION_KEY ); ?>[invoice_number_padding]" id="wcdi_invoice_number_padding" type="number" min="1" class="small-text" value="<?php echo esc_attr( $settings['invoice_number_padding'] ); ?>"></td>
									</tr>

									<tr>
									<th scope="row"><label for="wcdi_invoice_date_format"><?php esc_html_e( 'Invoice Date Format', 'rakeshdhiman-invoice-manager-woocommerce' ); ?></label></th>
									<td>
										<?php
										$current_date_format = $settings['invoice_date_format'] ?? '';
										$today = current_time( 'timestamp' );

										$date_formats = array(
											'F j, Y',
											'j F Y',
											'Y-m-d',
											'd/m/Y',
											'm/d/Y',
											'd-m-Y',
											'd.m.Y',
											'j M Y',
											'M j, Y',
										);
										?>

										<select
											name="<?php echo esc_attr( self::OPTION_KEY ); ?>[invoice_date_format]"
											id="wcdi_invoice_date_format"
											class="wcdi-preview-input"
										>
											<option value="" <?php selected( $current_date_format, '' ); ?>>
												<?php esc_html_e( 'WordPress default (Settings → General)', 'rakeshdhiman-invoice-manager-woocommerce' ); ?>
											</option>

											<?php foreach ( $date_formats as $format ) : ?>
												<?php $preview_date = wp_date( $format, $today ); ?>

												<option
													value="<?php echo esc_attr( $format ); ?>"
													<?php selected( $current_date_format, $format ); ?>
												>
													<?php echo esc_html( $preview_date . ' (' . $format . ')' ); ?>
												</option>
											<?php endforeach; ?>
										</select>
										<p class="description"><?php esc_html_e( 'How the invoice date appears on invoices and PDFs. Choose “WordPress default” to follow your site’s date format.', 'rakeshdhiman-invoice-manager-woocommerce' ); ?></p>
									</td>
								</tr> 

								</tbody>
							</table>
						</div>

						<div class="wcdi-card">
							<h2 class="wcdi-card-title"><span class="dashicons dashicons-clipboard"></span><?php esc_html_e( 'Packing Slip', 'rakeshdhiman-invoice-manager-woocommerce' ); ?></h2>
							<table class="form-table" role="presentation">
								<tbody>
									<tr>
										<th scope="row"><label for="wcdi_enable_packing_slip"><?php esc_html_e( 'Enable Packing Slips', 'rakeshdhiman-invoice-manager-woocommerce' ); ?></label></th>
										<td>
											<label class="wcdi-toggle-label" for="wcdi_enable_packing_slip">
												<input name="<?php echo esc_attr( self::OPTION_KEY ); ?>[enable_packing_slip]" id="wcdi_enable_packing_slip" type="checkbox" value="yes" <?php checked( $settings['enable_packing_slip'] ?? 'yes', 'yes' ); ?>>
												<?php esc_html_e( 'Show packing slip buttons on admin order screens.', 'rakeshdhiman-invoice-manager-woocommerce' ); ?>
											</label>
										</td>
									</tr>
								</tbody>
							</table>
						</div>

						<div class="wcdi-card">
							<h2 class="wcdi-card-title"><span class="dashicons dashicons-email-alt"></span><?php esc_html_e( 'Email Attachment', 'rakeshdhiman-invoice-manager-woocommerce' ); ?></h2>
							<table class="form-table" role="presentation">
								<tbody>
									<tr>
										<th scope="row"><label for="wcdi_email_attach_invoice_completed"><?php esc_html_e( 'Attach Invoice to Completed Email', 'rakeshdhiman-invoice-manager-woocommerce' ); ?></label></th>
										<td>
											<label class="wcdi-toggle-label" for="wcdi_email_attach_invoice_completed">
												<input name="<?php echo esc_attr( self::OPTION_KEY ); ?>[email_attach_invoice_completed]" id="wcdi_email_attach_invoice_completed" type="checkbox" value="yes" <?php checked( $settings['email_attach_invoice_completed'] ?? 'no', 'yes' ); ?>>
												<?php esc_html_e( 'Automatically attach the invoice PDF to the customer Completed Order email.', 'rakeshdhiman-invoice-manager-woocommerce' ); ?>
											</label>
											<p class="description"><?php esc_html_e( 'Other email types and packing slip attachments are available in the Pro add-on.', 'rakeshdhiman-invoice-manager-woocommerce' ); ?></p>
										</td>
									</tr>
								</tbody>
							</table>
						</div>

						<?php
						/**
						 * Fires between the free plugin's cards so the Pro add-on can render
						 * its own full <div class="wcdi-card">...</div> sections.
						 *
						 * @since 2.0.2
						 * @param array $settings Current settings array.
						 */
						do_action( 'wcdi_settings_pro_rows', $settings );
						?>

						<?php if ( ! wcdi_is_pro_active() ) : ?>
							<?php self::render_pro_comparison_table(); ?>
						<?php endif; ?>

						<div class="wcdi-submit-bar">
							<?php submit_button( null, 'primary', 'submit', false ); ?>
						</div>

						<?php endif; // End General tab. ?>

						<?php if ( 'tools' === $current_tab ) : ?>

						<!-- Data Management (inside main settings form so it can be saved) -->
						<div class="wcdi-card wcdi-card-danger">
							<h2 class="wcdi-card-title"><span class="dashicons dashicons-trash"></span><?php esc_html_e( 'Data Management', 'rakeshdhiman-invoice-manager-woocommerce' ); ?></h2>
							<table class="form-table" role="presentation">
								<tbody>
									<tr>
										<th scope="row"><label for="wcdi_delete_data_on_uninstall"><?php esc_html_e( 'Delete Data on Uninstall', 'rakeshdhiman-invoice-manager-woocommerce' ); ?></label></th>
										<td>
											<label class="wcdi-toggle-label" for="wcdi_delete_data_on_uninstall">
												<input name="<?php echo esc_attr( self::OPTION_KEY ); ?>[delete_data_on_uninstall]" id="wcdi_delete_data_on_uninstall" type="checkbox" value="yes" <?php checked( $settings['delete_data_on_uninstall'], 'yes' ); ?>>
												<?php esc_html_e( 'Remove plugin settings, invoice meta, and HSN meta when the plugin is uninstalled.', 'rakeshdhiman-invoice-manager-woocommerce' ); ?>
											</label>
										</td>
									</tr>
								</tbody>
							</table>
						</div>

						<?php
						if ( class_exists( 'WCDI_Telemetry' ) ) {
							$telemetry = new WCDI_Telemetry();
							$telemetry->show_settings_field();
						}
						?>

						<div class="wcdi-submit-bar">
							<?php submit_button( __( 'Save Changes', 'rakeshdhiman-invoice-manager-woocommerce' ), 'primary', 'submit', false ); ?>
						</div>

						<?php endif; // End Tools tab (settings form part). ?>

					</form>

					<?php if ( 'tools' === $current_tab ) : ?>
						<!-- Import / Export (separate forms – cannot nest inside options.php form) -->
						<div class="wcdi-card" style="margin-top: 20px;">
							<h2 class="wcdi-card-title"><span class="dashicons dashicons-database-export"></span><?php esc_html_e( 'Import / Export Settings', 'rakeshdhiman-invoice-manager-woocommerce' ); ?></h2>
							<table class="form-table" role="presentation">
								<tbody>
									<tr>
										<th scope="row"><?php esc_html_e( 'Export Settings', 'rakeshdhiman-invoice-manager-woocommerce' ); ?></th>
										<td>
											<p class="description" style="margin-bottom: 10px;">
												<?php esc_html_e( 'Download your current plugin settings as a JSON file. Useful for backup or moving settings to another site.', 'rakeshdhiman-invoice-manager-woocommerce' ); ?>
											</p>
											<a href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=wcdi_export_settings' ), 'wcdi_export_settings' ) ); ?>" class="button button-secondary">
												<span class="dashicons dashicons-download" style="vertical-align: middle; margin-top: -2px;"></span>
												<?php esc_html_e( 'Export Settings', 'rakeshdhiman-invoice-manager-woocommerce' ); ?>
											</a>
										</td>
									</tr>
									<tr>
										<th scope="row"><?php esc_html_e( 'Import Settings', 'rakeshdhiman-invoice-manager-woocommerce' ); ?></th>
										<td>
											<p class="description" style="margin-bottom: 10px;">
												<?php esc_html_e( 'Upload a previously exported JSON file to restore settings. Invoice numbering sequence will not be overwritten.', 'rakeshdhiman-invoice-manager-woocommerce' ); ?>
											</p>
											<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" enctype="multipart/form-data" id="wcdi-import-form" style="display: flex; flex-wrap: wrap; gap: 10px; align-items: center;">
												<input type="hidden" name="action" value="wcdi_import_settings" />
												<?php wp_nonce_field( 'wcdi_import_settings' ); ?>
												<input type="file" name="wcdi_import_file" id="wcdi_import_file" accept=".json,application/json" required />
												<button type="submit" class="button button-secondary">
													<span class="dashicons dashicons-upload" style="vertical-align: middle; margin-top: -2px;"></span>
													<?php esc_html_e( 'Import Settings', 'rakeshdhiman-invoice-manager-woocommerce' ); ?>
												</button>
											</form>
										</td>
									</tr>
								</tbody>
							</table>
						</div>
					<?php endif; ?>
				</div>

				<?php if ( 'general' === $current_tab ) : ?>
				<div class="wcdi-preview-sidebar">
					<div class="wcdi-preview-header">
						<h3><span class="dashicons dashicons-visibility"></span><?php esc_html_e( 'Invoice Preview', 'rakeshdhiman-invoice-manager-woocommerce' ); ?></h3>
						<p class="wcdi-preview-note"><?php esc_html_e( 'Updates as you edit, including unsaved changes. Click Save Changes to apply them to real invoices.', 'rakeshdhiman-invoice-manager-woocommerce' ); ?></p>
					</div>

					<div class="wcdi-preview-loading" style="display: none;">
						<div class="wcdi-skeleton"></div>
						<div class="wcdi-skeleton wcdi-skeleton-short"></div>
					</div>

					<div class="wcdi-preview-content">
						<iframe id="wcdi-preview-iframe" class="wcdi-preview-iframe" sandbox="allow-same-origin" title="<?php esc_attr_e( 'Invoice Preview', 'rakeshdhiman-invoice-manager-woocommerce' ); ?>"></iframe>
					</div>

					<div class="wcdi-preview-error" style="display: none;">
						<p class="wcdi-preview-error-message"></p>
					</div>
				</div>
				<?php endif; // End preview sidebar (General tab only). ?>
			</div>
		</div>

		<input type="hidden" id="wcdi-preview-nonce" value="<?php echo esc_attr( $preview_nonce ); ?>">
		<?php
	}

	/**
	 * Render the Free vs Pro feature comparison table with upgrade/download buttons.
	 * Shown on the settings page only when Pro is not active.
	 */
	protected static function render_pro_comparison_table() {
		/**
		 * Filter the URL used by the "Upgrade to Pro" buttons.
		 *
		 * @since 2.0.2
		 * @param string $url Default Pro purchase/info URL.
		 */
		$pro_url = apply_filters( 'wcdi_pro_upgrade_url', 'https://payhip.com/b/xkn6B' );

		/**
		 * Filter the URL used by the "Download free" button.
		 *
		 * @since 2.0.2
		 * @param string $url Default WordPress.org plugin page URL.
		 */
		$free_url = apply_filters( 'wcdi_free_download_url', 'https://wordpress.org/plugins/rakeshdhiman-invoice-manager-woocommerce' );

		$sections = array(
			__( 'Invoice basics', 'rakeshdhiman-invoice-manager-woocommerce' ) => array(
				array( __( 'Default invoice layout', 'rakeshdhiman-invoice-manager-woocommerce' ), '', true, true ),
				array( __( 'Invoice numbers, prefix &amp; padding', 'rakeshdhiman-invoice-manager-woocommerce' ), '', true, true ),
				array( __( 'Company details', 'rakeshdhiman-invoice-manager-woocommerce' ), __( 'name, address, phone, email, GSTIN', 'rakeshdhiman-invoice-manager-woocommerce' ), true, true ),
				array( __( 'Logo &amp; signature', 'rakeshdhiman-invoice-manager-woocommerce' ), '', true, true ),
				array( __( 'Accent color', 'rakeshdhiman-invoice-manager-woocommerce' ), '', true, true ),
				array( __( 'HSN column toggle &amp; custom label', 'rakeshdhiman-invoice-manager-woocommerce' ), '', true, true ),
				array( __( 'Notes &amp; terms', 'rakeshdhiman-invoice-manager-woocommerce' ), '', true, true ),
				array( __( 'Bank details on invoice', 'rakeshdhiman-invoice-manager-woocommerce' ), '', true, true ),
			),
			__( 'Invoice access', 'rakeshdhiman-invoice-manager-woocommerce' ) => array(
				array( __( 'Invoice view &amp; print', 'rakeshdhiman-invoice-manager-woocommerce' ), __( 'admin + My Account', 'rakeshdhiman-invoice-manager-woocommerce' ), true, true ),
				array( __( 'PDF download', 'rakeshdhiman-invoice-manager-woocommerce' ), __( 'powered by Dompdf', 'rakeshdhiman-invoice-manager-woocommerce' ), true, true ),
				array( __( 'Guest invoice access via order key', 'rakeshdhiman-invoice-manager-woocommerce' ), '', true, true ),
				array( __( 'Live invoice preview in settings', 'rakeshdhiman-invoice-manager-woocommerce' ), '', true, true ),
			),
			__( 'Product fields', 'rakeshdhiman-invoice-manager-woocommerce' ) => array(
				array( __( 'HSN code product field', 'rakeshdhiman-invoice-manager-woocommerce' ), '', true, true ),
				array( __( 'HPOS compatibility', 'rakeshdhiman-invoice-manager-woocommerce' ), '', true, true ),
				array( __( 'Delete data on uninstall', 'rakeshdhiman-invoice-manager-woocommerce' ), '', true, true ),
			),
			__( 'Pro — templates &amp; PDF', 'rakeshdhiman-invoice-manager-woocommerce' ) => array(
				array( __( 'Custom HTML/CSS templates', 'rakeshdhiman-invoice-manager-woocommerce' ), __( 'full control over invoice design', 'rakeshdhiman-invoice-manager-woocommerce' ), false, true ),
				array( __( 'Pre-designed templates', 'rakeshdhiman-invoice-manager-woocommerce' ), __( 'ready-made professional layouts', 'rakeshdhiman-invoice-manager-woocommerce' ), false, true ),
				array( __( 'Browser PDF engine', 'rakeshdhiman-invoice-manager-woocommerce' ), __( 'Chrome/Edge headless, pixel-perfect', 'rakeshdhiman-invoice-manager-woocommerce' ), false, true ),
			),
			__( 'Packing slips', 'rakeshdhiman-invoice-manager-woocommerce' ) => array(
				array( __( 'Packing slip view &amp; print', 'rakeshdhiman-invoice-manager-woocommerce' ), '', true, true ),
				array( __( 'Packing slip PDF download', 'rakeshdhiman-invoice-manager-woocommerce' ), '', true, true ),
			),
			__( 'Shipping labels', 'rakeshdhiman-invoice-manager-woocommerce' ) => array(
				array(
					__( 'Print shipping address label', 'rakeshdhiman-invoice-manager-woocommerce' ),
					__( '4×6 from order details', 'rakeshdhiman-invoice-manager-woocommerce' ),
					true,
					true,
				),
			),
			__( 'Email', 'rakeshdhiman-invoice-manager-woocommerce' ) => array(
				array( __( 'Attach invoice to Completed Order email', 'rakeshdhiman-invoice-manager-woocommerce' ), '', true, true ),
				array( __( 'Attach invoice to any selected emails', 'rakeshdhiman-invoice-manager-woocommerce' ), '', false, true ),
				array( __( 'Attach packing slip to admin emails', 'rakeshdhiman-invoice-manager-woocommerce' ), '', false, true ),
			),
			__( 'Pro — email &amp; bulk', 'rakeshdhiman-invoice-manager-woocommerce' ) => array(
				array( __( 'Email PDF attachments (all types)', 'rakeshdhiman-invoice-manager-woocommerce' ), __( 'choose any admin/customer emails', 'rakeshdhiman-invoice-manager-woocommerce' ), false, true ),
				array( __( 'Bulk print invoices', 'rakeshdhiman-invoice-manager-woocommerce' ), '', false, true ),
				array( __( 'Bulk download invoice PDFs as ZIP', 'rakeshdhiman-invoice-manager-woocommerce' ), '', false, true ),
				array( __( 'Bulk print packing slips', 'rakeshdhiman-invoice-manager-woocommerce' ), '', false, true ),
				array( __( 'Bulk print shipping labels', 'rakeshdhiman-invoice-manager-woocommerce' ), '', false, true ),
			),
			__('GST Summary', 'rakeshdhiman-invoice-manager-woocommerce') => array(
				array( __( 'Generate and download GST summary CSV', 'rakeshdhiman-invoice-manager-woocommerce' ), '', false, true ),
			),
		);
		?>
		<div class="wcdi-pro-compare">
			<h2><?php esc_html_e( 'Free vs Pro', 'rakeshdhiman-invoice-manager-woocommerce' ); ?></h2>
			<p class="wcdi-pro-compare-sub"><?php esc_html_e( 'PDF Invoice Document Manager for WooCommerce', 'rakeshdhiman-invoice-manager-woocommerce' ); ?></p>

			<div class="wcdi-pro-compare-plans">
				<div class="wcdi-pro-compare-plan">
					<p class="wcdi-pro-compare-plan-label"><?php esc_html_e( 'Free', 'rakeshdhiman-invoice-manager-woocommerce' ); ?></p>
					<p class="wcdi-pro-compare-plan-name"><?php esc_html_e( 'Invoice Document Manager', 'rakeshdhiman-invoice-manager-woocommerce' ); ?></p>
					<p class="wcdi-pro-compare-plan-price">$0</p>
					<p class="wcdi-pro-compare-plan-note"><?php esc_html_e( 'forever free · WordPress.org', 'rakeshdhiman-invoice-manager-woocommerce' ); ?></p>
					<a class="wcdi-pro-compare-btn wcdi-pro-compare-btn-outline" href="<?php echo esc_url( $free_url ); ?>" target="_blank" rel="noopener noreferrer">
						<?php esc_html_e( 'You have this', 'rakeshdhiman-invoice-manager-woocommerce' ); ?>
					</a>
				</div>
				<div class="wcdi-pro-compare-plan is-pro">
					<span class="wcdi-pro-compare-badge"><?php esc_html_e( 'Most popular', 'rakeshdhiman-invoice-manager-woocommerce' ); ?></span>
					<p class="wcdi-pro-compare-plan-label"><?php esc_html_e( 'Pro', 'rakeshdhiman-invoice-manager-woocommerce' ); ?></p>
					<p class="wcdi-pro-compare-plan-name"><?php esc_html_e( 'Invoice Document Manager Pro', 'rakeshdhiman-invoice-manager-woocommerce' ); ?></p>
					<p class="wcdi-pro-compare-plan-price"><?php esc_html_e( 'Upgrade', 'rakeshdhiman-invoice-manager-woocommerce' ); ?></p>
					<p class="wcdi-pro-compare-plan-note"><?php esc_html_e( 'one-time · instant download', 'rakeshdhiman-invoice-manager-woocommerce' ); ?></p>
					<a class="wcdi-pro-compare-btn wcdi-pro-compare-btn-fill" href="<?php echo esc_url( $pro_url ); ?>" target="_blank" rel="noopener noreferrer">
						<?php esc_html_e( 'Upgrade to Pro', 'rakeshdhiman-invoice-manager-woocommerce' ); ?>
					</a>
				</div>
			</div>

			<div class="wcdi-pro-compare-table">
				<div class="wcdi-pro-compare-row-head">
					<span><?php esc_html_e( 'Feature', 'rakeshdhiman-invoice-manager-woocommerce' ); ?></span>
					<span><?php esc_html_e( 'Free', 'rakeshdhiman-invoice-manager-woocommerce' ); ?></span>
					<span><?php esc_html_e( 'Pro', 'rakeshdhiman-invoice-manager-woocommerce' ); ?></span>
				</div>
				<?php foreach ( $sections as $section_label => $rows ) : ?>
					<div class="wcdi-pro-compare-section"><span><?php echo wp_kses_post( $section_label ); ?></span><span></span><span></span></div>
					<?php foreach ( $rows as $row ) :
						list( $label, $note, $in_free, $in_pro ) = $row;
						?>
						<div class="wcdi-pro-compare-row">
							<span class="wcdi-pro-compare-feat">
								<?php echo wp_kses_post( $label ); ?>
								<?php if ( $note ) : ?><small><?php echo wp_kses_post( $note ); ?></small><?php endif; ?>
							</span>
							<span class="<?php echo $in_free ? 'wcdi-pro-compare-yes' : 'wcdi-pro-compare-no'; ?>"><?php echo $in_free ? '&#10003;' : '&#8212;'; ?></span>
							<span class="<?php echo $in_pro ? 'wcdi-pro-compare-yes' : 'wcdi-pro-compare-no'; ?>"><?php echo $in_pro ? '&#10003;' : '&#8212;'; ?></span>
						</div>
					<?php endforeach; ?>
				<?php endforeach; ?>
			</div>

			<div class="wcdi-pro-compare-cta">
				<a href="<?php echo esc_url( $pro_url ); ?>" target="_blank" rel="noopener noreferrer">
					<?php esc_html_e( 'Upgrade to Pro', 'rakeshdhiman-invoice-manager-woocommerce' ); ?>
				</a>
				<p><?php esc_html_e( 'One-time payment · no subscription · instant ZIP download', 'rakeshdhiman-invoice-manager-woocommerce' ); ?></p>
			</div>
		</div>
		<?php
	}

	protected static function get_required_fields() {
		return array(
			'invoice_title'   => __( 'Invoice Title', 'rakeshdhiman-invoice-manager-woocommerce' ),
			'company_name'    => __( 'Company Name', 'rakeshdhiman-invoice-manager-woocommerce' ),
			'company_address' => __( 'Company Address', 'rakeshdhiman-invoice-manager-woocommerce' ),
			'company_phone'   => __( 'Company Phone', 'rakeshdhiman-invoice-manager-woocommerce' ),
			'company_email'   => __( 'Company Email', 'rakeshdhiman-invoice-manager-woocommerce' ),
			'logo_url'        => __( 'Logo URL', 'rakeshdhiman-invoice-manager-woocommerce' ),
		);
	}

	protected static function render_required_badge() {
		printf(
			'<span class="description" style="color:#b32d2e;font-weight:600;">%s</span>',
			esc_html__( '(Required)', 'rakeshdhiman-invoice-manager-woocommerce' )
		);
	}
}
