<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$is_custom_template = WCDI_Invoice_Manager::is_custom_template_enabled( $invoice['settings'] );
$custom_css         = $is_custom_template ? WCDI_Invoice_Manager::get_custom_template_css( $invoice['settings'] ) : '';
$accent_color       = ! empty( $invoice['accent_color'] ) ? sanitize_hex_color( $invoice['accent_color'] ) : '';
?>
<!DOCTYPE html>
<html <?php language_attributes(); ?>>

<head>
	<meta charset="<?php bloginfo( 'charset' ); ?>">
	<meta name="viewport" content="width=device-width, initial-scale=1.0">
	<title><?php echo esc_html( $invoice['settings']['invoice_title'] . ' ' . $invoice['invoice_number'] ); ?></title>
	<?php
	if ( ! $is_custom_template ) :
		// Standalone document (no wp_head()), so the handle is enqueued and then printed directly.
		wp_enqueue_style( 'wcdi-invoice', WCDI_URL . 'assets/css/invoice.css', array(), WCDI_VERSION );
		wp_print_styles( 'wcdi-invoice' );
	endif;
	?>
	<?php
	// Standalone document (no wp_head()), so styles are registered/enqueued
	// then printed directly rather than relying on wp_head() to do it.
	wp_enqueue_style( 'wcdi-invoice-viewer', WCDI_URL . 'assets/css/invoice-viewer.css', array(), WCDI_VERSION );

	//$wcdi_text_color = ! empty( $accent_color ) ? '#fff' : '#000';
	$wcdi_text_color = ( ! empty( $accent_color ) && ! in_array( strtolower( $accent_color ), array( '#fff', '#ffffff' ), true ) )
	? '#fff'
	: '#000';

	// Accent color is applied via direct selector overrides rather than a
	// CSS custom property, matching invoice.css and build_preview_html() -
	// see the docblock there for why (Dompdf does not reliably resolve
	// var()). Kept consistent here even though this page is browser-only,
	// since invoice.css's own selectors no longer read any CSS variable.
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
	:root {--wcdi-accent: ' . esc_html( $accent_color ) . ';
	--wcdi-text-color: ' . esc_html( $wcdi_text_color ) . ';
}
';

	// Custom CSS is a Pro feature: sanitized on save (class-wcdi-settings.php)
	// and gated behind the unfiltered_html capability there. Stripped of any
	// tags again here, at the point of use, as a second, late-escaping layer.
$safe_custom_css = $is_custom_template ? wp_strip_all_tags( (string) $custom_css ) : '';
$noto_css = WCDI_Invoice_Manager::get_noto_sans_font_face_css();
	wp_add_inline_style( 'wcdi-invoice-viewer', $noto_css . $accent_overrides . $safe_custom_css );
wp_print_styles( 'wcdi-invoice-viewer' );
?>
</head>

<body>
	<div class="wcdi-toolbar">
		<?php
		$toolbar_order_id = isset( $_GET['order_id'] ) ? absint( $_GET['order_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$toolbar_order    = $toolbar_order_id ? wc_get_order( $toolbar_order_id ) : null;

		if ( $toolbar_order && class_exists( 'WCDI_PDF_Generator' ) ) :
			$pdf_context = current_user_can( 'manage_woocommerce' ) ? 'admin' : 'customer';
			?>
			<a class="wcdi-btn wcdi-btn-outline" href="<?php echo esc_url( WCDI_Invoice_Manager::get_invoice_pdf_url( $toolbar_order, $pdf_context ) ); ?>">
				<?php esc_html_e( 'Download PDF', 'rakeshdhiman-invoice-manager-woocommerce' ); ?>
			</a>
		<?php endif; ?>
		<button type="button" class="wcdi-btn" onclick="window.print()"><?php esc_html_e( 'Print Invoice', 'rakeshdhiman-invoice-manager-woocommerce' ); ?></button>
	</div>
	<?php if ( $is_custom_template ) : ?>
		<div class="wcdi-custom-page">
			<?php echo wp_kses( WCDI_Invoice_Manager::render_custom_template( $invoice ), WCDI_Settings::get_allowed_template_html() ); ?>
		</div>
	<?php else : ?>
		<?php include WCDI_PATH . 'templates/default-invoice-layout.php'; ?>
	<?php endif; ?>
</body>

</html>
