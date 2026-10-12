<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>

<div class="wcdi-slip-page wcdi-print-page">
	<table class="wcdi-slip-header">
		<tbody>
			<tr>
				<td class="wcdi-slip-company">
					<?php if ( ! empty( $slip['logo_url'] ) ) : ?>
						<img class="wcdi-slip-logo" src="<?php echo esc_url( $slip['logo_url'] ); ?>" alt="<?php echo esc_attr( $slip['company_name'] ); ?>">
					<?php else : ?>
						<div class="wcdi-logo-placeholder"><?php echo esc_html( $slip['company_initials'] ); ?></div>
					<?php endif; ?>
					<div class="wcdi-slip-company-info">
						<?php if ( ! empty( $slip['company_name'] ) ) : ?>
								<h1><?php echo esc_html( $slip['company_name'] ); ?></h1>
							<?php endif; ?>
							<?php foreach ( $slip['store_lines'] as $line ) : ?>
								<p><?php echo esc_html( $line ); ?></p>
							<?php endforeach; ?>
							<?php if ( ! empty( $slip['company_phone'] ) ) : ?>
								<p><?php echo esc_html__( 'Phone: ', 'rakeshdhiman-invoice-manager-woocommerce' ) . esc_html( $slip['company_phone'] ); ?></p>
							<?php endif; ?>
							<?php if ( ! empty( $slip['company_email'] ) ) : ?>
								<p><?php echo esc_html__( 'Email: ', 'rakeshdhiman-invoice-manager-woocommerce' ) . esc_html( $slip['company_email'] ); ?></p>
							<?php endif; ?>
							<?php if ( ! empty( $slip['company_gstin'] ) ) : ?>
								<p><?php echo esc_html__( 'GSTIN: ', 'rakeshdhiman-invoice-manager-woocommerce' ) . esc_html( $slip['company_gstin'] ); ?></p>
							<?php endif; ?>
					</div>
				</td>
				<td class="wcdi-slip-meta">
					<div class="wcdi-slip-title"><?php esc_html_e( 'Packing Slip', 'rakeshdhiman-invoice-manager-woocommerce' ); ?></div>
					<table>
						<tbody>
							<tr>
								<td><?php esc_html_e( 'Order No.', 'rakeshdhiman-invoice-manager-woocommerce' ); ?></td>
								<td>#<?php echo esc_html( $slip['order_number'] ); ?></td>
							</tr>
							<tr>
								<td><?php esc_html_e( 'Order Date', 'rakeshdhiman-invoice-manager-woocommerce' ); ?></td>
								<td><?php echo esc_html( $slip['order_date'] ); ?></td>
							</tr>
							<?php if ( ! empty( $slip['shipping_method'] ) ) : ?>
								<tr>
									<td><?php esc_html_e( 'Shipping Method', 'rakeshdhiman-invoice-manager-woocommerce' ); ?></td>
									<td><?php echo esc_html( $slip['shipping_method'] ); ?></td>
								</tr>
							<?php endif; ?>
						</tbody>
					</table>
				</td>
			</tr>
		</tbody>
	</table>

	<hr class="wcdi-slip-divider">

	<section class="wcdi-slip-ship-to">
		<h3><?php esc_html_e( 'Ship To', 'rakeshdhiman-invoice-manager-woocommerce' ); ?></h3>
		<?php if ( ! empty( $slip['shipping_name'] ) ) : ?>
			<p><strong><?php echo esc_html( $slip['shipping_name'] ); ?></strong></p>
		<?php endif; ?>
		<?php if ( ! empty( $slip['shipping_phone'] ) ) : ?>
			<p><?php echo esc_html__( 'Phone: ', 'rakeshdhiman-invoice-manager-woocommerce' ) . esc_html( $slip['shipping_phone'] ); ?></p>
		<?php endif; ?>
		<?php $address = ''; ?>
		<?php foreach ( $slip['shipping_address'] as $line ) : ?>
			<?php $address .= $line . "\n"; ?>
		<?php endforeach; ?>
		<p><?php echo esc_html( $address ); ?></p>
	</section>

	<table class="wcdi-slip-products">
		<thead>
			<tr>
				<th>#</th>
				<th class="wcdi-left"><?php esc_html_e( 'Product', 'rakeshdhiman-invoice-manager-woocommerce' ); ?></th>
				<th><?php esc_html_e( 'SKU', 'rakeshdhiman-invoice-manager-woocommerce' ); ?></th>
				<th><?php esc_html_e( 'Quantity', 'rakeshdhiman-invoice-manager-woocommerce' ); ?></th>
				<th class="wcdi-left"><?php esc_html_e( 'Packed', 'rakeshdhiman-invoice-manager-woocommerce' ); ?></th>
			</tr>
		</thead>
		<tbody>
			<?php foreach ( $slip['products'] as $idx => $product ) : ?>
				<tr>
					<td><?php echo esc_html( $idx + 1 ); ?></td>
					<td class="wcdi-left"><?php echo esc_html( $product['name'] ); ?></td>
					<td><?php echo esc_html( ! empty( $product['sku'] ) ? $product['sku'] : '-' ); ?></td>
					<td><?php echo esc_html( $product['quantity'] ); ?></td>
					<td class="wcdi-packed-cell"><span class="wcdi-checkbox"></span></td>
				</tr>
			<?php endforeach; ?>
		</tbody>
		<tfoot>
			<tr>
				<td colspan="3" class="wcdi-right"><strong><?php esc_html_e( 'Total Items', 'rakeshdhiman-invoice-manager-woocommerce' ); ?></strong></td>
				<td><strong><?php echo esc_html( $slip['total_quantity'] ); ?></strong></td>
				<td></td>
			</tr>
		</tfoot>
	</table>

	<?php if ( ! empty( $slip['order_notes'] ) ) : ?>
		<section class="wcdi-slip-notes">
			<h4><?php esc_html_e( 'Customer Note', 'rakeshdhiman-invoice-manager-woocommerce' ); ?></h4>
			<p><?php echo nl2br( esc_html( $slip['order_notes'] ) ); ?></p>
		</section>
	<?php endif; ?>

	<table class="wcdi-slip-footer">
		<tbody>
			<tr>
				<td><?php esc_html_e( 'Packed by: ______________________', 'rakeshdhiman-invoice-manager-woocommerce' ); ?></td>
				<td><?php esc_html_e( 'Checked by: ______________________', 'rakeshdhiman-invoice-manager-woocommerce' ); ?></td>
				<td><?php esc_html_e( 'Date: ______________________', 'rakeshdhiman-invoice-manager-woocommerce' ); ?></td>
			</tr>
		</tbody>
	</table>
</div>
