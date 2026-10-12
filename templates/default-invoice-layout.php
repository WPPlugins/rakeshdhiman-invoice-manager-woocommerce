<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>
<div class="wcdi-page">
	<?php
	if ( method_exists( 'WCDI_Invoice_Manager', 'wcdi_render_logo_watermark' ) ) {
		WCDI_Invoice_Manager::wcdi_render_logo_watermark( $invoice );
	}
	?>
	<?php // --- End new functionality. --- ?>
	<table style="width: 100%; border-collapse: collapse;">
		<tbody>
			<tr>
				<td style="width: 60%; vertical-align: top;">
					<div class="wcdi-company">
						<div class="wcdi-logo-wrap">
							<?php if ( ! empty( $invoice['logo_url'] ) ) : ?>
								<img class="wcdi-logo" src="<?php echo esc_url( $invoice['logo_url'] ); ?>" alt="<?php echo esc_attr( $invoice['company_name'] ); ?>">
							<?php else : ?>
								<div class="wcdi-logo-placeholder"><?php echo esc_html( $invoice['company_initials'] ); ?></div>
							<?php endif; ?>
						</div>
						<div class="wcdi-company-copy">
							<?php if ( ! empty( $invoice['company_name'] ) ) : ?>
								<h1><?php echo esc_html( $invoice['company_name'] ); ?></h1>
							<?php endif; ?>
							<?php foreach ( $invoice['store_lines'] as $line ) : ?>
								<p><?php echo esc_html( $line ); ?></p>
							<?php endforeach; ?>
							<?php if ( ! empty( $invoice['company_phone'] ) ) : ?>
								<p><?php echo esc_html__( 'Phone: ', 'rakeshdhiman-invoice-manager-woocommerce' ) . esc_html( $invoice['company_phone'] ); ?></p>
							<?php endif; ?>
							<?php if ( ! empty( $invoice['company_email'] ) ) : ?>
								<p><?php echo esc_html__( 'Email: ', 'rakeshdhiman-invoice-manager-woocommerce' ) . esc_html( $invoice['company_email'] ); ?></p>
							<?php endif; ?>
							<?php if ( ! empty( $invoice['company_gstin'] ) ) : ?>
								<p><?php echo esc_html( ( $invoice['company_gstin_label'] ?? 'Tax ID' ) . ': ' ) . esc_html( $invoice['company_gstin'] ); ?></p>
							<?php endif; ?>
						</div>
					</div>
				</td>
				<td style="width: 40%; vertical-align: top; text-align: right;">
					<div class="wcdi-meta">
						<div class="wcdi-title"><?php echo esc_html( $invoice['settings']['invoice_title'] ); ?></div>
						<table style="width: auto; margin-left: auto; border-collapse: collapse;">
							<tbody>
								<tr>
									<td><?php esc_html_e( 'Invoice No.', 'rakeshdhiman-invoice-manager-woocommerce' ); ?></td>
									<td><?php echo esc_html( $invoice['invoice_number'] ); ?></td>
								</tr>
								<tr>
									<td><?php esc_html_e( 'Order No.', 'rakeshdhiman-invoice-manager-woocommerce' ); ?></td>
									<td>#<?php echo esc_html( $invoice['order_number'] ); ?></td>
								</tr>
								<tr>
									<td><?php esc_html_e( 'Invoice Date', 'rakeshdhiman-invoice-manager-woocommerce' ); ?></td>
									<td><?php echo esc_html( $invoice['invoice_date'] ); ?></td>
								</tr>
								<?php if ( ! empty( $invoice['payment_method'] ) ) : ?>
									<tr>
										<td><?php esc_html_e( 'Payment Method', 'rakeshdhiman-invoice-manager-woocommerce' ); ?></td>
										<td><?php echo esc_html( $invoice['payment_method'] ); ?></td>
									</tr>
								<?php endif; ?>
							</tbody>
						</table>
					</div>
				</td>
			</tr>
		</tbody>
	</table>

	<hr class="wcdi-divider">

	<section class="wcdi-billto">

	<?php if ( ! empty( $invoice['billing_name'] ) ) : ?>
		<h3><?php esc_html_e( 'Bill To', 'rakeshdhiman-invoice-manager-woocommerce' ); ?></h3>
		<p><strong><?php echo esc_html( $invoice['billing_name'] ); ?></strong></p>
		<?php endif; ?>
		<?php if ( ! empty( $invoice['billing_phone'] ) ) : ?>
			<p><?php echo esc_html__( 'Phone: ', 'rakeshdhiman-invoice-manager-woocommerce' ) . esc_html( $invoice['billing_phone'] ); ?></p>
		<?php endif; ?>
		<?php $address = ''; ?>
		<?php foreach ( $invoice['billing_lines'] as $line ) : ?>
			<?php $address .= $line . "\n"; ?>
		<?php endforeach; ?>
		<p><?php echo esc_html( $address ); ?></p>

    </section>

	<table class="wcdi-products">
		<thead>
			<tr>
				<th>#</th>
				<th class="wcdi-left"><?php esc_html_e( 'Product/Service', 'rakeshdhiman-invoice-manager-woocommerce' ); ?></th>
				<?php if ( ! empty( $invoice['show_hsn_column'] ) ) : ?>
					<th class="wcdi-right"><?php echo esc_html( $invoice['hsn_label'] ); ?></th>
				<?php endif; ?>
				<th class="wcdi-right"><?php esc_html_e( 'Qty', 'rakeshdhiman-invoice-manager-woocommerce' ); ?></th>
				<th class="wcdi-right"><?php esc_html_e( 'MRP', 'rakeshdhiman-invoice-manager-woocommerce' ); ?> <small>(Incl. Tax)</small></th>
				<th class="wcdi-right"><?php esc_html_e( 'Rate', 'rakeshdhiman-invoice-manager-woocommerce' ); ?> <small>(Excl. Tax)</small></th>
				<th class="wcdi-right"><?php esc_html_e( 'Disc.', 'rakeshdhiman-invoice-manager-woocommerce' ); ?></th>
				<th class="wcdi-right"><?php esc_html_e( 'Tax', 'rakeshdhiman-invoice-manager-woocommerce' ); ?></th>
				<th class="wcdi-right"><?php esc_html_e( 'Amount', 'rakeshdhiman-invoice-manager-woocommerce' ); ?> <small>(Incl. Tax)</small></th>
			</tr>
		</thead>
		<tbody>
			<?php foreach ( $invoice['products'] as $key => $product ) : ?>
				<tr>
					<td><?php echo esc_html( $key + 1 ); ?></td>
					<td class="wcdi-left"><?php echo esc_html( $product['name'] ); ?></td>
					<?php if ( ! empty( $invoice['show_hsn_column'] ) ) : ?>
						<td class="wcdi-right">
							<?php echo esc_html( ! empty( $product['hsn'] ) ? $product['hsn'] : '-' ); ?>
						</td>
					<?php endif; ?>
					<td class="wcdi-right"><?php echo esc_html( $product['quantity'] ); ?></td>
					<td class="wcdi-right"><?php WCDI_Invoice_Manager::print_money( $product['mrp'] ); ?></td>
					<td class="wcdi-right"><?php WCDI_Invoice_Manager::print_money( $product['rate'] ); ?></td>
					<td class="wcdi-right">
						<?php WCDI_Invoice_Manager::print_money( $product['discount'] ); ?>
						<?php if ( ! empty( $product['discount_meta'] ) ) : ?>
							<small><?php echo esc_html( $product['discount_meta'] ); ?></small>
						<?php endif; ?>
					</td>
					<td class="wcdi-right">
						<?php WCDI_Invoice_Manager::print_money( $product['tax'] ); ?>
						<?php if ( ! empty( $product['tax_meta'] ) ) : ?>
							<small><?php echo esc_html( $product['tax_meta'] ); ?></small>
						<?php endif; ?>
					</td>
					<td class="wcdi-right"><?php WCDI_Invoice_Manager::print_money( $product['amount'] ); ?></td>
				</tr>
			<?php endforeach; ?>
		</tbody>
	</table>

	<table class="wcdi-summary">
		<tbody>
			<tr>
				<td class="wcdi-summary-left">
					<p><?php esc_html_e( 'Total Amount (In Words):', 'rakeshdhiman-invoice-manager-woocommerce' ); ?> <strong><?php echo esc_html( $invoice['total_words'] ); ?></strong></p>
					<p><?php esc_html_e( 'Total Quantity:', 'rakeshdhiman-invoice-manager-woocommerce' ); ?> <?php echo esc_html( $invoice['total_quantity'] ); ?></p>
				</td>
				<td class="wcdi-summary-right">
					<table class="wcdi-totals">
						<tbody>
							<tr>
								<td><?php esc_html_e( 'Taxable Amount', 'rakeshdhiman-invoice-manager-woocommerce' ); ?></td>
								<td><?php WCDI_Invoice_Manager::print_money( $invoice['taxable_amount'] ); ?></td>
							</tr>
							<?php foreach ( $invoice['tax_rows'] as $tax_row ) : ?>
								<tr>
									<td><?php echo esc_html( $tax_row['label'] ); ?></td>
									<td><?php WCDI_Invoice_Manager::print_money( $tax_row['amount'] ); ?></td>
								</tr>
							<?php endforeach; ?>
							<tr>
								<td><?php esc_html_e( 'Delivery Charge', 'rakeshdhiman-invoice-manager-woocommerce' ); ?></td>
								<td><?php WCDI_Invoice_Manager::print_money( $invoice['shipping_amount'] ); ?></td>
							</tr>
							<tr class="wcdi-total-payable">
								<td><?php esc_html_e( 'Total Payable', 'rakeshdhiman-invoice-manager-woocommerce' ); ?></td>
								<td><?php WCDI_Invoice_Manager::print_money( $invoice['total_payable'] ); ?></td>
							</tr>
							<tr>
								<td><?php esc_html_e( 'Received', 'rakeshdhiman-invoice-manager-woocommerce' ); ?></td>
								<td><?php WCDI_Invoice_Manager::print_money( $invoice['received_amount'] ); ?></td>
							</tr>
						</tbody>
					</table>
				</td>
			</tr>
		</tbody>
	</table>

	<table class="wcdi-footer-grid">
		<tbody>
			<tr>
				<?php if ( ! empty( $invoice['notes'] ) ) : ?>
				<td class="wcdi-footer-cell">
						<h4><?php esc_html_e( 'Notes', 'rakeshdhiman-invoice-manager-woocommerce' ); ?></h4>
						<p><?php echo nl2br( esc_html( $invoice['notes'] ) ); ?></p>
				</td>
				<?php endif; ?>

                <?php if ( ! empty( $invoice['bank_details'] ) ) : ?>
				<td class="wcdi-footer-cell">
						<h4><?php esc_html_e( 'Bank Details', 'rakeshdhiman-invoice-manager-woocommerce' ); ?></h4>
						<table class="wcdi-bank">
							<tbody>
								<?php foreach ( $invoice['bank_details'] as $label => $value ) : ?>
									<tr>
										<td><?php echo esc_html( $label ); ?></td>
										<td><?php echo esc_html( $value ); ?></td>
									</tr>
								<?php endforeach; ?>
							</tbody>
						</table>
				</td>
				<?php endif; ?>

				<td class="wcdi-footer-cell wcdi-due">
					<div class="wcdi-due-label"><?php esc_html_e( 'Due Amount', 'rakeshdhiman-invoice-manager-woocommerce' ); ?></div>
					<div class="wcdi-due-amount"><?php WCDI_Invoice_Manager::print_money( $invoice['due_amount'] ); ?></div>
				</td>
			</tr>
		</tbody>
	</table>

	<table class="wcdi-terms">
		<tbody>
			<tr>
				<?php if ( ! empty( $invoice['terms'] ) ) : ?>
				<td class="wcdi-terms-copy">
						<h4><?php esc_html_e( 'Terms And Conditions', 'rakeshdhiman-invoice-manager-woocommerce' ); ?></h4>
						<p><?php echo nl2br( esc_html( $invoice['terms'] ) ); ?></p>
				</td>
				<?php endif; ?>

				<td class="wcdi-signature">
					<?php if ( ! empty( $invoice['signature_url'] ) ) : ?>
						<img src="<?php echo esc_url( $invoice['signature_url'] ); ?>" alt="<?php esc_attr_e( 'Signature', 'rakeshdhiman-invoice-manager-woocommerce' ); ?>">
					<?php else : ?>
						<div class="wcdi-signature-line"></div>
					<?php endif; ?>
					<p>
						<?php echo esc_html( $invoice['signature_label'] ); ?>
					</p>
				</td>
			</tr>
		</tbody>
	</table>
</div>
