<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$accent_color = ! empty( $label['accent_color'] ) ? sanitize_hex_color( $label['accent_color'] ) : '#5b2c8d';
if ( empty( $accent_color ) ) {
	$accent_color = '#5b2c8d';
}

$barcode_value = preg_replace( '/\s+/', '', (string) $label['order_number'] );
if ( '' === $barcode_value ) {
	$barcode_value = (string) $label['order_number'];
}
?>
<!doctype html>
<html <?php language_attributes(); ?>>
<head>
	<meta charset="<?php bloginfo( 'charset' ); ?>">
	<meta name="viewport" content="width=device-width, initial-scale=1">
	<?php /* translators: %s: Order number */ ?>
	<title><?php printf( esc_html__( 'Shipping Label - Order #%s', 'rakeshdhiman-invoice-manager-woocommerce' ), esc_html( $label['order_number'] ) ); ?></title>
	<?php
	wp_enqueue_style(
		'wcdi-shipping-label',
		WCDI_URL . 'assets/css/shipping-label.css',
		array(),
		WCDI_VERSION
	);

	if ( ! wp_style_is( 'wcdi-shipping-label-vars', 'registered' ) ) {
		wp_register_style( 'wcdi-shipping-label-vars', false, array( 'wcdi-shipping-label' ), WCDI_VERSION );
	}
	wp_add_inline_style(
		'wcdi-shipping-label-vars',
		':root{--wcdi-accent:' . esc_attr( $accent_color ) . ';}' .
		'.wcdi-sl-header,.wcdi-sl-zone-label-lg{background:' . esc_attr( $accent_color ) . ';}' .
		'.wcdi-sl-from,.wcdi-sl-ref,.wcdi-sl-to{border-color:' . esc_attr( $accent_color ) . ';}' .
		'.wcdi-sl-barcode{border-top-color:' . esc_attr( $accent_color ) . ';}'
	);
	wp_enqueue_style( 'wcdi-shipping-label-vars' );

	// Real Code128 barcode (browser print only — same pattern as packing slip scripts).
	wp_enqueue_script(
		'wcdi-jsbarcode',
		WCDI_URL . 'assets/js/JsBarcode.all.min.js',
		array(),
		'3.11.6',
		true
	);
	wp_add_inline_script(
		'wcdi-jsbarcode',
		'document.addEventListener("DOMContentLoaded",function(){var el=document.getElementById("wcdi-order-barcode");if(el&&window.JsBarcode){JsBarcode(el,' . wp_json_encode( $barcode_value ) . ',{format:"CODE128",width:1.6,height:48,displayValue:true,font:"DejaVu Sans",fontSize:13,textMargin:4,margin:0,background:"#ffffff",lineColor:"#111111"});}});'
	);

	wp_print_styles( array( 'wcdi-shipping-label', 'wcdi-shipping-label-vars' ) );
	wp_print_scripts( array( 'wcdi-jsbarcode' ) );
	?>
</head>
<body>
	<div class="wcdi-toolbar wcdi-label-toolbar">
		<button type="button" class="wcdi-btn" onclick="window.print()">
			<?php esc_html_e( 'Print Shipping Label', 'rakeshdhiman-invoice-manager-woocommerce' ); ?>
		</button>
	</div>
	<p class="wcdi-label-note">
		<?php
		esc_html_e(
			'Note: This plugin creates custom shipping address labels from order details only. It does not connect to courier services (USPS, FedEx, UPS, or similar) and does not generate carrier postage or tracking labels.',
			'rakeshdhiman-invoice-manager-woocommerce'
		);
		?>
	</p>

	<?php
	$barcode_id = 'wcdi-order-barcode';
	include WCDI_PATH . 'templates/shipping-label-body.php';
	?>
</body>
</html>
