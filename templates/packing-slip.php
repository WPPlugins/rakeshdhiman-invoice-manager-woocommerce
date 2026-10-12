<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$accent_color = ! empty( $slip['accent_color'] ) ? sanitize_hex_color( $slip['accent_color'] ) : '#5b2c8d';
$wcdi_text_color = ( ! empty( $accent_color ) && ! in_array( strtolower( $accent_color ), array( '#fff', '#ffffff' ), true ) )
	? '#fff'
	: '#000';
?>
<!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
	<meta charset="<?php bloginfo( 'charset' ); ?>">
	<meta name="viewport" content="width=device-width, initial-scale=1.0">
	<?php /* translators: %s: Order number */ ?>
	<title><?php printf( esc_html__( 'Packing Slip - Order #%s', 'rakeshdhiman-invoice-manager-woocommerce' ), esc_html( $slip['order_number'] ) ); ?></title>
	<?php
	// Standalone document (no wp_head()), so handles are enqueued and printed directly.
	wp_enqueue_style( 'wcdi-packing-slip', WCDI_URL . 'assets/css/packing-slip.css', array(), WCDI_VERSION );

	// Accent color is applied via direct selector overrides rather than a
	// CSS custom property - packing-slip.css's own selectors are static
	// defaults (see class-wcdi-packing-slip.php docblock for why: Dompdf
	// does not reliably resolve var()), so nothing there reads a variable.
	if ( ! wp_style_is( 'wcdi-packing-slip-vars', 'registered' ) ) {
		wp_register_style( 'wcdi-packing-slip-vars', false, array(), WCDI_VERSION );
	}
	wp_add_inline_style(
		'wcdi-packing-slip-vars',
		'.wcdi-slip-title{color:' . esc_attr(
				( '#fff' === strtolower( $accent_color ) || '#ffffff' === strtolower( $accent_color ) )
					? '#000'
					: $accent_color
			) . ';
		}
		.wcdi-logo-placeholder{background:' . esc_html( $accent_color ) . ';}
		.wcdi-slip-logo{max-height:' . absint( $slip['settings']['logo_max_height'] ?? 54 ) . 'px;}
		.wcdi-slip-products thead tr{background:' . esc_html( $accent_color ) . ';color:' . esc_html( $wcdi_text_color ) . ';}
		:root {--wcdi-accent: ' . esc_html( $accent_color ) . ';
		--wcdi-text-color: ' . esc_html( $wcdi_text_color ) . ';
		}' 
	);
	wp_enqueue_style( 'wcdi-packing-slip-vars' );

	wp_print_styles( array( 'wcdi-packing-slip', 'wcdi-packing-slip-vars' ) );
	?>
</head>
<body>
	<div class="wcdi-toolbar">
		<?php if ( class_exists( 'WCDI_PDF_Generator' ) ) : ?>
			<?php
			$order = wc_get_order( isset( $_GET['order_id'] ) ? absint( $_GET['order_id'] ) : 0 ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			if ( $order ) :
				?>
				<a class="wcdi-btn wcdi-btn-outline" href="<?php echo esc_url( WCDI_Packing_Slip::get_packing_slip_url( $order, 'pdf' ) ); ?>">
					<?php esc_html_e( 'Download PDF', 'rakeshdhiman-invoice-manager-woocommerce' ); ?>
				</a>
			<?php endif; ?>
		<?php endif; ?>
		<button type="button" class="wcdi-btn" onclick="window.print()"><?php esc_html_e( 'Print Packing Slip', 'rakeshdhiman-invoice-manager-woocommerce' ); ?></button>
	</div>

	<?php include WCDI_PATH . 'templates/packing-slip-body.php'; ?>
</body>
</html>
