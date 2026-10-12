<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Free plugin: attach invoice PDF to the customer Completed Order email only.
 *
 * Full email-type selection and packing-slip attachment remain in the Pro add-on.
 *
 * @since 2.1.1
 */
class WCDI_Email_Attachments {

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_filter( 'woocommerce_email_attachments', array( __CLASS__, 'attach_completed_invoice' ), 20, 4 );
	}

	/**
	 * Attach invoice PDF to customer_completed_order when enabled.
	 *
	 * Skips when Pro is actively managing email attachments to avoid duplicates.
	 *
	 * @param array    $attachments Existing attachments.
	 * @param string   $email_id    WooCommerce email ID.
	 * @param WC_Order $order       Order object.
	 * @param object   $email       Email object (optional).
	 * @return array
	 */
	public static function attach_completed_invoice( $attachments, $email_id, $order, $email = null ) {
		if ( ! $order instanceof WC_Order ) {
			return $attachments;
		}

		if ( 'customer_completed_order' !== $email_id ) {
			return $attachments;
		}

		$settings = WCDI_Settings::get_settings();

		// Pro owns multi-email attachments when its master switch is on.
		if ( function_exists( 'wcdi_is_pro_active' ) && wcdi_is_pro_active() && 'yes' === ( $settings['enable_email_attachment'] ?? 'no' ) ) {
			return $attachments;
		}

		if ( 'yes' !== ( $settings['email_attach_invoice_completed'] ?? 'no' ) ) {
			return $attachments;
		}

		$pdf_path = self::get_or_generate_invoice_pdf( $order );

		if ( $pdf_path && file_exists( $pdf_path ) && ! in_array( $pdf_path, $attachments, true ) ) {
			$attachments[] = $pdf_path;
		}

		return $attachments;
	}

	/**
	 * Generate or reuse a cached invoice PDF path for the order.
	 *
	 * @param WC_Order $order Order object.
	 * @return string|null Absolute file path or null on failure.
	 */
	protected static function get_or_generate_invoice_pdf( WC_Order $order ) {
		if ( ! class_exists( 'WCDI_Invoice_Manager' ) || ! class_exists( 'WCDI_PDF_Generator' ) ) {
			return null;
		}

		WCDI_Invoice_Manager::ensure_invoice_created( $order );

		$cached = WCDI_PDF_Generator::get_cached_invoice_path( $order->get_id() );

		if ( $cached ) {
			return $cached;
		}

		$html     = WCDI_Invoice_Manager::render_invoice_to_html( $order );
		$filename = WCDI_PDF_Generator::get_invoice_filename( $order );
		$result   = WCDI_PDF_Generator::save( $html, $filename );

		return is_wp_error( $result ) ? null : $result;
	}
}
