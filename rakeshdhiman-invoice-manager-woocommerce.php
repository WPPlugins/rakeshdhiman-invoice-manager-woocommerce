<?php
/**
 * Plugin Name:       PDF Invoice Document Manager for WooCommerce
 * Description:       Generates WooCommerce invoices, packing slips, and printable shipping address labels, with automatic numbering, company branding, and PDF downloads. Supports HPOS and WordPress Multisite.
 * Version:           2.1.4
 * Author:            Rakesh Kumar
 * Author URI:        https://github.com/rakeshdhiman644
 * Requires at least: 6.5
 * Requires PHP:      8.0
 * Requires Plugins:  woocommerce
 * Text Domain:       rakeshdhiman-invoice-manager-woocommerce
 * Domain Path:       /languages
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 *
 * @package  PDF_Invoice_Document_Manager_for_WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'WCDI_FILE', __FILE__ );
define( 'WCDI_PATH', plugin_dir_path( __FILE__ ) );
define( 'WCDI_URL', plugin_dir_url( __FILE__ ) );
define( 'WCDI_VERSION', '2.1.4' );

// Load Composer autoloader for Dompdf.
$wcdi_autoload = WCDI_PATH . 'vendor/autoload.php';
if ( file_exists( $wcdi_autoload ) ) {
	require_once $wcdi_autoload;
}

require_once WCDI_PATH . 'includes/class-wcdi-settings.php';
require_once WCDI_PATH . 'includes/class-wcdi-invoice-manager.php';
require_once WCDI_PATH . 'includes/class-wcdi-pdf-generator.php';
require_once WCDI_PATH . 'includes/class-wcdi-packing-slip.php';
require_once WCDI_PATH . 'includes/class-wcdi-shipping-label.php';
require_once WCDI_PATH . 'includes/class-wcdi-email-attachments.php';

require_once WCDI_PATH . 'includes/class-wcdi-orders-list.php';

require_once WCDI_PATH . 'includes/class-wcdi-telemetry.php';
if ( class_exists( 'WCDI_Telemetry' ) ) {
	new WCDI_Telemetry();
}

// register_activation_hook( WCDI_FILE, array( 'WCDI_Settings', 'activate' ) );
// register_deactivation_hook( WCDI_FILE, 'wcdi_deactivate' );

register_activation_hook( WCDI_FILE, 'wcdi_activate' );
register_deactivation_hook( WCDI_FILE, 'wcdi_deactivate' );

/**
 * Returns true when the Pro add-on plugin is active.
 * Pro plugin hooks 'wcdi_is_pro' filter to return true.
 */
function wcdi_is_pro_active() {
	return (bool) apply_filters( 'wcdi_is_pro', false );
}

/**
 * Clean up transients and temporary data on deactivation.
 */
function wcdi_deactivate() {
   
    // Telemetry: mark install as deactivated (only if user had opted in).
	if ( class_exists( 'WCDI_Telemetry' ) ) {
		$telemetry = new WCDI_Telemetry();
		$telemetry->on_deactivate();
	}

	delete_option( 'wcdi_invoice_sequence_lock' );

	if ( class_exists( 'WCDI_PDF_Generator' ) ) {
		WCDI_PDF_Generator::clear_cache();
	}

	wp_clear_scheduled_hook( 'wcdi_telemetry_cron' );
}

function wcdi_activate() {
	if ( class_exists( 'WCDI_Settings' ) && method_exists( 'WCDI_Settings', 'activate' ) ) {
		WCDI_Settings::activate();
	}

	if ( class_exists( 'WCDI_Telemetry' ) ) {
		$telemetry = new WCDI_Telemetry();
		$telemetry->on_activate();
	}
}

add_action(
	'before_woocommerce_init',
	static function () {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', WCDI_FILE, true );
		}
	}
);

add_action(
	'plugins_loaded',
	static function () {
		// Allow Pro add-on to bootstrap after free plugin classes are loaded.
		do_action( 'wcdi_loaded' );

		if ( is_admin() ) {
			WCDI_Settings::init();
			add_action( 'wp_ajax_wcdi_get_preview_invoice', array( 'WCDI_Invoice_Manager', 'ajax_preview_invoice' ) );
		}

		if ( class_exists( 'WooCommerce' ) ) {
			// Allow Pro add-on to register WooCommerce-dependent hooks.
			do_action( 'wcdi_init' );

			WCDI_Invoice_Manager::init();
			WCDI_Orders_List::init();
			WCDI_Packing_Slip::init();
			WCDI_Shipping_Label::init();
			WCDI_Email_Attachments::init();

			// Allow guest customers to view/download invoices via order key.
			add_action( 'admin_post_nopriv_wcdi_invoice', array( 'WCDI_Invoice_Manager', 'render_invoice' ) );
			add_action( 'admin_post_nopriv_wcdi_invoice_pdf', array( 'WCDI_Invoice_Manager', 'download_invoice_pdf' ) );

			return;
		}

		add_action(
			'admin_notices',
			static function () {
				if ( ! current_user_can( 'activate_plugins' ) ) {
					return;
				}

				printf(
					'<div class="notice notice-warning"><p>%s</p></div>',
					esc_html__( 'PDF Invoice Document Manager for WooCommerce requires WooCommerce to be active.', 'rakeshdhiman-invoice-manager-woocommerce' )
				);
			}
		);
	}
);
