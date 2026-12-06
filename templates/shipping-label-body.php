<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$barcode_id = isset( $barcode_id ) ? $barcode_id : 'wcdi-order-barcode';
?>
<main class="wcdi-shipping-label wcdi-print-page">
	<header class="wcdi-sl-header">
		<span><?php esc_html_e( 'SHIPPING LABEL', 'rakeshdhiman-invoice-manager-woocommerce' ); ?></span>
		<span class="wcdi-sl-order-chip">#<?php echo esc_html( $label['order_number'] ); ?></span>
	</header>

	<div class="wcdi-sl-top">
		<section class="wcdi-sl-from">
			<div class="wcdi-sl-zone-label"><?php esc_html_e( 'FROM', 'rakeshdhiman-invoice-manager-woocommerce' ); ?></div>
			<strong><?php echo esc_html( $label['company_name'] ); ?></strong>
			<?php foreach ( (array) $label['company_address'] as $line ) : ?>
				<p><?php echo esc_html( $line ); ?></p>
			<?php endforeach; ?>
		</section>

		<section class="wcdi-sl-ref">
			<div class="wcdi-sl-zone-label"><?php esc_html_e( 'ORDER', 'rakeshdhiman-invoice-manager-woocommerce' ); ?></div>
			<div class="wcdi-sl-ref-num">#<?php echo esc_html( $label['order_number'] ); ?></div>
			<?php if ( ! empty( $label['shipping_method'] ) ) : ?>
				<p class="wcdi-sl-method"><?php echo esc_html( $label['shipping_method'] ); ?></p>
			<?php endif; ?>
		</section>
	</div>

	<section class="wcdi-sl-to">
		<div class="wcdi-sl-zone-label wcdi-sl-zone-label-lg"><?php esc_html_e( 'SHIP TO', 'rakeshdhiman-invoice-manager-woocommerce' ); ?></div>
		<div class="wcdi-sl-to-body">
			<?php if ( '' !== $label['recipient_name'] ) : ?>
				<p class="wcdi-sl-name"><?php echo esc_html( $label['recipient_name'] ); ?></p>
			<?php endif; ?>

			<?php if ( ! empty( $label['shipping_company'] ) ) : ?>
				<p class="wcdi-sl-company"><?php echo esc_html( $label['shipping_company'] ); ?></p>
			<?php endif; ?>

			<div class="wcdi-sl-address">
				<?php foreach ( (array) $label['shipping_address_lines'] as $line ) : ?>
					<p><?php echo esc_html( $line ); ?></p>
				<?php endforeach; ?>
			</div>

			<?php if ( '' !== $label['shipping_phone'] ) : ?>
				<p class="wcdi-sl-phone"><?php echo esc_html__( 'Phone: ', 'rakeshdhiman-invoice-manager-woocommerce' ) . esc_html( $label['shipping_phone'] ); ?></p>
			<?php endif; ?>
		</div>
	</section>

	<footer class="wcdi-sl-barcode">
		<svg id="<?php echo esc_attr( $barcode_id ); ?>" class="wcdi-barcode-svg"></svg>
	</footer>
</main>