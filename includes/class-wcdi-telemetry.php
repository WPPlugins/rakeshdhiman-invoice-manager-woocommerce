<?php
/**
 * Opt-in telemetry for PDF Invoice Document Manager for WooCommerce.
 *
 * Sends limited technical data only after explicit admin opt-in.
 * Includes site URL when opted in. Does not collect customer, order,
 * invoice, or account data.
 *
 * @package PDF_Invoice_Document_Manager_for_WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WCDI_Telemetry {

	/**
	 * Reporting endpoint (Google Apps Script or your own HTTPS API).
	 *
	 * @var string
	 */
	private $api_url = 'https://script.google.com/macros/s/AKfycbwoY0cTksaj9_rBgV0Dn7fQ0eVY6xslnlERcMtE3y6t7Lm2oDMN_qxbuECxa9pBAOCD/exec';

	/**
	 * Option: opted_in | opted_out | not set.
	 *
	 * @var string
	 */
	private $option_key = 'wcdi_telemetry_status';

	/**
	 * Anonymous install ID (stable per site).
	 *
	 * @var string
	 */
	private $uuid_key = 'wcdi_telemetry_uuid';

	/**
	 * Cron hook.
	 *
	 * @var string
	 */
	private $cron_hook = 'wcdi_telemetry_cron';

	public function __construct() {
		add_action( 'admin_notices', array( $this, 'render_opt_in_notice' ) );
		add_action( 'admin_post_wcdi_telemetry', array( $this, 'handle_opt_in_action' ) );
		add_action( 'admin_init', array( $this, 'handle_settings_form_save' ) );
		add_action( $this->cron_hook, array( $this, 'send_telemetry_payload' ) );
		add_action( 'admin_init', array( $this, 'register_privacy_policy_content' ) );
	}

	/**
	 * @return bool
	 */
	private function is_opted_in() {
		return 'opted_in' === get_option( $this->option_key );
	}

	/**
	 * One-time notice until admin chooses Allow or No thanks.
	 */
	public function render_opt_in_notice() {
		if ( false !== get_option( $this->option_key ) ) {
			return;
		}

		if ( ! current_user_can( 'manage_woocommerce' ) && ! current_user_can( 'activate_plugins' ) ) {
			return;
		}

		$opt_in_url  = wp_nonce_url(
			admin_url( 'admin-post.php?action=wcdi_telemetry&choice=opt_in' ),
			'wcdi_telemetry_nonce'
		);
		$opt_out_url = wp_nonce_url(
			admin_url( 'admin-post.php?action=wcdi_telemetry&choice=opt_out' ),
			'wcdi_telemetry_nonce'
		);
		?>
		<div class="notice notice-info">
			<p>
				<strong><?php esc_html_e( 'Help improve PDF Invoice Document Manager for WooCommerce', 'rakeshdhiman-invoice-manager-woocommerce' ); ?></strong>
			</p>
			<p>
				<?php
				esc_html_e(
					'With your permission, this plugin can periodically send limited technical data so we can understand real-world usage and improve compatibility. Data includes: your site URL, an anonymous install ID, plugin version, WordPress version, WooCommerce version (if present), PHP version, site locale, active status, and a timestamp. We do not collect customer names, emails, orders, invoices, or account passwords. Data is sent to a reporting endpoint used for this plugin (Google Apps Script / Google Sheets). This is optional and does not affect any plugin features.',
					'rakeshdhiman-invoice-manager-woocommerce'
				);
				?>
			</p>
			<p>
				<a href="<?php echo esc_url( $opt_in_url ); ?>" class="button button-primary">
					<?php esc_html_e( 'Allow', 'rakeshdhiman-invoice-manager-woocommerce' ); ?>
				</a>
				<a href="<?php echo esc_url( $opt_out_url ); ?>" class="button button-secondary">
					<?php esc_html_e( 'No thanks', 'rakeshdhiman-invoice-manager-woocommerce' ); ?>
				</a>
			</p>
		</div>
		<?php
	}

	/**
	 * Handle Allow / No thanks.
	 */
	public function handle_opt_in_action() {
		if ( ! isset( $_GET['_wpnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ), 'wcdi_telemetry_nonce' ) ) {
			wp_die( esc_html__( 'Security check failed.', 'rakeshdhiman-invoice-manager-woocommerce' ) );
		}

		if ( ! current_user_can( 'manage_woocommerce' ) && ! current_user_can( 'activate_plugins' ) ) {
			wp_die( esc_html__( 'Unauthorized access.', 'rakeshdhiman-invoice-manager-woocommerce' ) );
		}

		$choice = isset( $_GET['choice'] ) ? sanitize_text_field( wp_unslash( $_GET['choice'] ) ) : 'opt_out';

		if ( 'opt_in' === $choice ) {
			update_option( $this->option_key, 'opted_in', false );
			$this->schedule_cron();
			$this->send_telemetry_payload();
		} else {
			update_option( $this->option_key, 'opted_out', false );
			$this->clear_cron();
		}

		$redirect = wp_get_referer();
		if ( ! $redirect ) {
			$redirect = admin_url( 'plugins.php' );
		}

		wp_safe_redirect( $redirect );
		exit;
	}

	/**
	 * Save settings checkbox.
	 */
	public function handle_settings_form_save() {
		if ( ! isset( $_POST['wcdi_telemetry_settings_nonce'] ) ) {
			return;
		}

		if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['wcdi_telemetry_settings_nonce'] ) ), 'wcdi_save_telemetry_setting' ) ) {
			return;
		}

		if ( ! current_user_can( 'manage_woocommerce' ) && ! current_user_can( 'activate_plugins' ) ) {
			return;
		}

		$previous        = get_option( $this->option_key );
		$wants_telemetry = isset( $_POST['wcdi_allow_telemetry'] ) && '1' === sanitize_text_field( wp_unslash( $_POST['wcdi_allow_telemetry'] ) );

		if ( $wants_telemetry ) {
			update_option( $this->option_key, 'opted_in', false );
			$this->schedule_cron();

			if ( 'opted_in' !== $previous ) {
				$this->send_telemetry_payload();
			}
		} else {
			update_option( $this->option_key, 'opted_out', false );
			$this->clear_cron();
		}
	}

	private function schedule_cron() {
		if ( ! wp_next_scheduled( $this->cron_hook ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'weekly', $this->cron_hook );
		}
	}

	private function clear_cron() {
		wp_clear_scheduled_hook( $this->cron_hook );
	}

	/**
	 * Stable anonymous ID (not derived from email).
	 *
	 * @return string
	 */
	private function get_site_uuid() {
		$site_uuid = get_option( $this->uuid_key );

		if ( ! is_string( $site_uuid ) || '' === $site_uuid ) {
			$site_uuid = wp_generate_uuid4();
			update_option( $this->uuid_key, $site_uuid, false );
		}

		return $site_uuid;
	}

	/**
     * Send payload only when opted in (or forced for deactivation ping).
     *
     * @param string $status active|deactivated
     * @param bool   $force  Allow send on deactivation path.
     */
    public function send_telemetry_payload( $status = 'active', $force = false ) {
        if ( ! $force && ! $this->is_opted_in() ) {
            return;
        }

        if ( $force && 'deactivated' === $status && ! $this->is_opted_in() ) {
            return;
        }

        $payload = array(
            'site_uuid'           => $this->get_site_uuid(),
            'site_url'            => site_url(),
            'plugin_version'      => defined( 'WCDI_VERSION' ) ? WCDI_VERSION : '',
            'wordpress_version'   => get_bloginfo( 'version' ),
            'woocommerce_version' => defined( 'WC_VERSION' ) ? WC_VERSION : 'not_installed',
            'php_version'         => PHP_VERSION,
            'locale'              => get_locale(),
            'status'              => sanitize_key( $status ),
            'timestamp'           => gmdate( 'Y-m-d H:i:s' ),
        );

        $payload = apply_filters( 'wcdi_telemetry_payload', $payload );

        wp_remote_post(
            $this->api_url,
            array(
                'method'      => 'POST',
                'timeout'     => 8,
                'redirection' => 3,
                'blocking'    => ( 'deactivated' === $status ),
                'sslverify'   => true,
                'body'        => $payload,
                'headers'     => array(
                    'Content-Type' => 'application/x-www-form-urlencoded; charset=UTF-8',
                ),
            )
        );
    }

    /**
     * On plugin deactivation: send status=deactivated if opted in, then clear cron.
     */
    public function on_deactivate() {
        if ( $this->is_opted_in() ) {
            $this->send_telemetry_payload( 'deactivated', true );
        }

        $this->clear_cron();
    }

	/**
	 * Checkbox on Invoice Settings.
	 */
	public function show_settings_field() {
		if ( ! current_user_can( 'manage_woocommerce' ) && ! current_user_can( 'activate_plugins' ) ) {
			return;
		}

		$is_checked = $this->is_opted_in() ? 'checked="checked"' : '';
		?>
		<div class="wcdi-card" style="margin-top: 20px;">
			<h2 class="wcdi-card-title">
				<span class="dashicons dashicons-chart-area"></span>
				<?php esc_html_e( 'Usage sharing (optional)', 'rakeshdhiman-invoice-manager-woocommerce' ); ?>
			</h2>
			<?php wp_nonce_field( 'wcdi_save_telemetry_setting', 'wcdi_telemetry_settings_nonce' ); ?>
			<table class="form-table" role="presentation">
				<tbody>
					<tr>
						<th scope="row">
							<?php esc_html_e( 'Share technical data', 'rakeshdhiman-invoice-manager-woocommerce' ); ?>
						</th>
						<td>
							<label for="wcdi_allow_telemetry">
								<input
									name="wcdi_allow_telemetry"
									id="wcdi_allow_telemetry"
									type="checkbox"
									value="1"
									<?php echo $is_checked; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
								/>
								<?php esc_html_e( 'Allow limited technical data (including site URL) to help improve this plugin', 'rakeshdhiman-invoice-manager-woocommerce' ); ?>
							</label>
							<p class="description">
								<?php
								esc_html_e(
									'When enabled, the plugin may periodically send: site URL, anonymous install ID, plugin version, WordPress version, WooCommerce version, PHP version, site locale, status, and timestamp. Customer, order, invoice, and account data are not sent. Data goes to the plugin’s reporting endpoint (Google Apps Script / Google Sheets). Uncheck to stop sharing immediately. Optional — does not affect invoice features.',
									'rakeshdhiman-invoice-manager-woocommerce'
								);
								?>
							</p>
						</td>
					</tr>
				</tbody>
			</table>
		</div>
		<?php
	}

	/**
	 * Privacy policy suggested text.
	 */
	public function register_privacy_policy_content() {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}

		$content = sprintf(
			'<p>%s</p><p>%s</p><p>%s</p>',
			esc_html__( 'PDF Invoice Document Manager for WooCommerce can optionally share limited technical data with the plugin author after an administrator opts in.', 'rakeshdhiman-invoice-manager-woocommerce' ),
			esc_html__( 'Data may include: the site URL, an anonymous install identifier, plugin version, WordPress version, WooCommerce version, PHP version, site locale, an active status flag, and a timestamp. Customer, order, invoice, and account data are not included.', 'rakeshdhiman-invoice-manager-woocommerce' ),
			esc_html__( 'When enabled, this data is sent to a reporting endpoint used for this plugin (Google Apps Script / Google Sheets) to understand adoption and improve compatibility. Administrators can opt out at any time under WooCommerce → Invoice Settings.', 'rakeshdhiman-invoice-manager-woocommerce' )
		);

		wp_add_privacy_policy_content(
			__( 'PDF Invoice Document Manager for WooCommerce', 'rakeshdhiman-invoice-manager-woocommerce' ),
			wp_kses_post( $content )
		);
	}
}