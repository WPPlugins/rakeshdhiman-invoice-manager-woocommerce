<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Generates PDF documents from invoice and packing-slip HTML.
 *
 * @since 2.0.0
 */
class WCDI_PDF_Generator {

	/**
	 * Upload sub-directory used for cached invoice PDFs.
	 *
	 * @var string
	 */
	const UPLOAD_DIR = 'wcdi-invoices';

	const ENGINE_AUTO    = 'auto';
	const ENGINE_BROWSER = 'browser';
	const ENGINE_DOMPDF  = 'dompdf';

	/**
	 * Generate a PDF from an HTML string and return the raw bytes.
	 *
	 * @param string $html      Full HTML document.
	 * @param string $paper     Paper size accepted by Dompdf (default 'A4').
	 * @param string $orientation 'portrait' or 'landscape'.
	 * @return string|WP_Error Raw PDF binary or an error.
	 */
	public static function generate( $html, $paper = 'A4', $orientation = 'portrait', $engine = null ) {
		$engine = self::resolve_engine( $html, $engine );

		if ( self::ENGINE_BROWSER === $engine ) {
			/**
			 * Filter to let the Pro add-on render the PDF with the browser
			 * (headless Chrome/Edge) engine. Pro hooks this and returns raw
			 * PDF bytes or a WP_Error. resolve_engine() only ever returns
			 * ENGINE_BROWSER when Pro is active, so this filter is expected
			 * to be hooked whenever this branch runs; the Dompdf fallback
			 * below is a safety net in case it isn't.
			 *
			 * @param mixed  $result      Null by default.
			 * @param string $html        Full HTML document.
			 * @param string $paper       Paper size.
			 * @param string $orientation 'portrait' or 'landscape'.
			 */
			$result = apply_filters( 'wcdi_generate_pdf_with_browser', null, $html, $paper, $orientation );

			if ( null !== $result ) {
				return $result;
			}
		}

		return self::generate_with_dompdf( $html, $paper, $orientation );
	}

	protected static function generate_with_dompdf( $html, $paper = 'A4', $orientation = 'portrait' ) {
		self::load_dompdf();

		if ( ! class_exists( '\Dompdf\Dompdf' ) ) {
			return new WP_Error( 'wcdi_dompdf_missing', __( 'Dompdf is not available. Please install Composer dependencies.', 'rakeshdhiman-invoice-manager-woocommerce' ) );
		}

		$html = self::filter_pdf_resource_urls( $html );

		if ( self::is_custom_template_html( $html ) ) {
			$html = self::preprocess_html_for_dompdf( $html );
		}

		// Ensure Noto Sans @font-face is present for currency glyphs (e.g. ₹).
		$html = self::inject_noto_sans_font_face( $html );

		$dompdf = self::create_dompdf();
		$dompdf->loadHtml( $html, 'UTF-8' );
		$dompdf->setPaper( $paper, $orientation );

		try {
			$dompdf->render();
		} catch ( \Exception $e ) {
			return self::pdf_error_from_exception( $e );
		}

		return $dompdf->output();
	}

	/**
	 * Stream a PDF directly to the browser.
	 *
	 * @param string $html     Full HTML document.
	 * @param string $filename Suggested file name for the download.
	 * @param bool   $attachment True to force download, false for inline.
	 */
	public static function stream( $html, $filename = 'document.pdf', $attachment = true ) {
		$pdf_bytes = self::generate( $html );

		if ( is_wp_error( $pdf_bytes ) ) {
			self::render_pdf_error_page( $pdf_bytes->get_error_message() );
			exit;
		}

		if ( headers_sent() ) {
			self::render_pdf_error_page(
				__( 'Cannot stream PDF because output has already started. Please disable other plugins temporarily to identify the conflict.', 'rakeshdhiman-invoice-manager-woocommerce' )
			);
			exit;
		}

		header( 'Content-Type: application/pdf' );
		header( 'Content-Disposition: ' . ( $attachment ? 'attachment' : 'inline' ) . '; filename="' . sanitize_file_name( $filename ) . '"' );
		header( 'Content-Length: ' . strlen( $pdf_bytes ) );
		header( 'Cache-Control: private, max-age=0, must-revalidate' );
		header( 'Pragma: public' );

		echo $pdf_bytes; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}

	/**
	 * Save a PDF to the uploads directory and return the file path.
	 *
	 * @param string $html     Full HTML document.
	 * @param string $filename File name without directory.
	 * @return string|WP_Error Absolute file path on success, WP_Error on failure.
	 */
	public static function save( $html, $filename ) {
		$pdf_bytes = self::generate( $html );

		if ( is_wp_error( $pdf_bytes ) ) {
			return $pdf_bytes;
		}

		if ( empty( $pdf_bytes ) ) {
			return new WP_Error( 'wcdi_pdf_empty', __( 'PDF generation returned empty output.', 'rakeshdhiman-invoice-manager-woocommerce' ) );
		}

		$upload_dir = self::get_upload_dir();

		if ( is_wp_error( $upload_dir ) ) {
			return $upload_dir;
		}

		$filepath = trailingslashit( $upload_dir ) . sanitize_file_name( $filename );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		$written = file_put_contents( $filepath, $pdf_bytes );

		if ( false === $written ) {
			return new WP_Error( 'wcdi_pdf_write', __( 'Failed to write PDF file.', 'rakeshdhiman-invoice-manager-woocommerce' ) );
		}

		return $filepath;
	}

	/**
	 * Get or create the uploads sub-directory.
	 *
	 * @return string|WP_Error Directory path on success.
	 */
	public static function get_upload_dir() {
		$upload = wp_upload_dir();

		if ( ! empty( $upload['error'] ) ) {
			return new WP_Error( 'wcdi_upload_dir', $upload['error'] );
		}

		$dir = trailingslashit( $upload['basedir'] ) . self::UPLOAD_DIR;

		if ( ! file_exists( $dir ) ) {
			wp_mkdir_p( $dir );

			$htaccess = trailingslashit( $dir ) . '.htaccess';
			if ( ! file_exists( $htaccess ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
				file_put_contents( $htaccess, "deny from all\n" );
			}

			$index = trailingslashit( $dir ) . 'index.php';
			if ( ! file_exists( $index ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
				file_put_contents( $index, "<?php\n// Silence is golden.\n" );
			}
		}

		return $dir;
	}

	/**
	 * Get a cached invoice PDF path for a given order, or null.
	 *
	 * @param int $order_id WooCommerce order ID.
	 * @return string|null File path if cache exists, null otherwise.
	 */
	public static function get_cached_invoice_path( $order_id ) {
		$upload_dir = self::get_upload_dir();

		if ( is_wp_error( $upload_dir ) ) {
			return null;
		}

		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return null;
		}

		$filename = self::get_invoice_filename( $order );
		$filepath = trailingslashit( $upload_dir ) . $filename;

		return file_exists( $filepath ) ? $filepath : null;
	}

	/**
	 * Invalidate the cached PDF for an order.
	 *
	 * @param int $order_id WooCommerce order ID.
	 */
	public static function invalidate_cache( $order_id ) {
		$cached = self::get_cached_invoice_path( $order_id );

		if ( $cached && file_exists( $cached ) ) {
			wp_delete_file( $cached );
		}
	}

	public static function clear_cache() {
		$upload_dir = self::get_upload_dir();

		if ( is_wp_error( $upload_dir ) || ! is_dir( $upload_dir ) ) {
			return;
		}

		// Sentinel files written by get_upload_dir() are NOT cache and must be preserved.
		$preserved = array(
			'.htaccess',
			'index.php',
		);

		$entries = scandir( $upload_dir );

		if ( false === $entries ) {
			return;
		}

		foreach ( $entries as $entry ) {
			if ( '.' === $entry || '..' === $entry ) {
				continue;
			}

			if ( in_array( $entry, $preserved, true ) ) {
				continue;
			}

			$path = trailingslashit( $upload_dir ) . $entry;

			if ( is_dir( $path ) ) {
				// Recursively delete the entire runtime subdirectory (e.g. the browser
				// PDF temp dir and any orphaned profile-* dirs from killed processes).
				self::delete_directory( $path );
				continue;
			}

			// Delete cached PDFs and any leftover temporary HTML files.
			wp_delete_file( $path );
		}
	}

	/**
	 * Build a consistent filename for an invoice PDF.
	 *
	 * @param WC_Order $order WooCommerce order.
	 * @return string Sanitized file name.
	 */
	public static function get_invoice_filename( WC_Order $order ) {
		$settings       = WCDI_Settings::get_settings();
		$invoice_number = $settings['invoice_prefix'] . $order->get_meta( '_wcdi_invoice_number', true );
		$filename       = sanitize_file_name( 'invoice-' . $invoice_number . '.pdf' );

		return $filename;
	}

	/**
	 * Build a consistent filename for a packing slip PDF.
	 *
	 * @param WC_Order $order WooCommerce order.
	 * @return string Sanitized file name.
	 */
	public static function get_packing_slip_filename( WC_Order $order ) {
		return sanitize_file_name( 'packing-slip-' . $order->get_order_number() . '.pdf' );
	}

	/**
	 * Get temp directory for Dompdf.
	 *
	 * @return string
	 */
	public static function get_temp_dir() {
		$upload = wp_upload_dir();
		$tmp    = ! empty( $upload['basedir'] )
			? trailingslashit( $upload['basedir'] ) . self::UPLOAD_DIR . '/tmp'
			: trailingslashit( sys_get_temp_dir() ) . self::UPLOAD_DIR;

		if ( ! file_exists( $tmp ) ) {
			wp_mkdir_p( $tmp );
		}

		return $tmp;
	}

	/**
	 * Ensure Dompdf autoloader is loaded.
	 */
	protected static function load_dompdf() {
		if ( class_exists( '\Dompdf\Dompdf' ) ) {
			return;
		}

		$autoload = WCDI_PATH . 'vendor/autoload.php';

		if ( file_exists( $autoload ) ) {
			require_once $autoload;
		}
	}

	protected static function resolve_engine( $html, $engine = null ) {
		// The browser PDF engine is a Pro feature. If Pro is not active, always
		// fall back to Dompdf even if 'browser' or 'auto' was previously saved.
		if ( ! function_exists( 'wcdi_is_pro_active' ) || ! wcdi_is_pro_active() ) {
			return self::ENGINE_DOMPDF;
		}

		$settings = class_exists( 'WCDI_Settings' ) ? WCDI_Settings::get_settings() : array();
		$engine   = $engine ? $engine : ( $settings['pdf_engine'] ?? self::ENGINE_AUTO );
		$engine   = in_array( $engine, array( self::ENGINE_AUTO, self::ENGINE_BROWSER, self::ENGINE_DOMPDF ), true ) ? $engine : self::ENGINE_AUTO;

		if ( self::ENGINE_AUTO === $engine ) {
			return self::is_custom_template_html( $html ) ? self::ENGINE_BROWSER : self::ENGINE_DOMPDF;
		}

		return $engine;
	}

	public static function filter_pdf_resource_urls( $html ) {
		if ( self::remote_pdf_assets_allowed() ) {
			return $html;
		}

		$html = preg_replace_callback(
			'/\s(src|href)\s*=\s*(["\'])(.*?)\2/i',
			static function ( $matches ) {
				$url = html_entity_decode( $matches[3], ENT_QUOTES, 'UTF-8' );

				if ( self::is_allowed_pdf_resource_url( $url ) ) {
					return $matches[0];
				}

				return '';
			},
			$html
		);

		$html = preg_replace_callback(
			'/url\s*\(\s*(["\']?)(.*?)\1\s*\)/i',
			static function ( $matches ) {
				$url = html_entity_decode( $matches[2], ENT_QUOTES, 'UTF-8' );

				if ( self::is_allowed_pdf_resource_url( $url ) ) {
					return $matches[0];
				}

				return 'url("")';
			},
			$html
		);

		return $html;
	}

	protected static function remote_pdf_assets_allowed() {
		$settings = class_exists( 'WCDI_Settings' ) ? WCDI_Settings::get_settings() : array();

		return 'yes' === ( $settings['allow_remote_pdf_assets'] ?? 'no' );
	}

	protected static function is_allowed_pdf_resource_url( $url ) {
		$url = trim( (string) $url );

		if ( '' === $url || 0 === strpos( $url, '#' ) || 0 === strpos( $url, '/' ) ) {
			return true;
		}

		$scheme = wp_parse_url( $url, PHP_URL_SCHEME );

		if ( ! $scheme ) {
			return true;
		}

		if ( ! in_array( strtolower( $scheme ), array( 'http', 'https' ), true ) ) {
			return false;
		}

		$resource_host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );

		if ( '' === $resource_host ) {
			return false;
		}

		foreach ( self::get_local_asset_hosts() as $allowed_host ) {
			if ( $resource_host === $allowed_host ) {
				return true;
			}
		}

		return false;
	}

	protected static function get_local_asset_hosts() {
		$hosts = array_filter(
			array(
				wp_parse_url( home_url(), PHP_URL_HOST ),
				wp_parse_url( site_url(), PHP_URL_HOST ),
			)
		);
		$upload = wp_upload_dir();

		if ( empty( $upload['error'] ) && ! empty( $upload['baseurl'] ) ) {
			$hosts[] = wp_parse_url( $upload['baseurl'], PHP_URL_HOST );
		}

		return array_values( array_unique( array_map( 'strtolower', array_filter( $hosts ) ) ) );
	}

	public static function delete_directory( $path ) {
		if ( ! is_dir( $path ) ) {
			return;
		}

		$items = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator( $path, RecursiveDirectoryIterator::SKIP_DOTS ),
			RecursiveIteratorIterator::CHILD_FIRST
		);

		foreach ( $items as $item ) {
			if ( $item->isDir() ) {
				rmdir( $item->getPathname() ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
			} else {
				wp_delete_file( $item->getPathname() );
			}
		}

		rmdir( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
	}

	protected static function create_dompdf() {
		$options = new \Dompdf\Options();
		$options->set( 'isRemoteEnabled', true );
		if ( ! self::remote_pdf_assets_allowed() ) {
			$options->set( 'allowedRemoteHosts', self::get_local_asset_hosts() );
		}
		$options->set( 'isHtml5ParserEnabled', true );
		$options->set( 'defaultFont', 'DejaVu Sans' );
		$options->set( 'tempDir', self::get_temp_dir() );
		$options->set( 'isFontSubsettingEnabled', true );
		$options->set( 'dpi', 96 );
		$options->set( 'isPhpEnabled', false );

		// Allow Dompdf to read local Noto Sans TTFs under the plugin directory.
		$chroot = array( WCDI_PATH );
		if ( defined( 'ABSPATH' ) ) {
			$chroot[] = ABSPATH;
		}
		if ( defined( 'WP_CONTENT_DIR' ) ) {
			$chroot[] = WP_CONTENT_DIR;
		}
		$options->set( 'chroot', $chroot );

		// Writable font cache so registerFont() can store .ufm metrics.
		$font_cache = trailingslashit( self::get_temp_dir() ) . 'fonts';
		if ( ! is_dir( $font_cache ) ) {
			wp_mkdir_p( $font_cache );
		}
		if ( is_dir( $font_cache ) ) {
			$options->set( 'fontDir', $font_cache );
			$options->set( 'fontCache', $font_cache );
		}

		return new \Dompdf\Dompdf( $options );
	}

	/**
	 * Inject Noto Sans @font-face into PDF HTML when missing.
	 *
	 * @param string $html Full HTML document.
	 * @return string
	 */
	protected static function inject_noto_sans_font_face( $html ) {
		if ( ! is_string( $html ) || '' === $html ) {
			return $html;
		}
		if ( false !== stripos( $html, 'Noto Sans' ) && false !== stripos( $html, '@font-face' ) ) {
			return $html;
		}
		if ( ! class_exists( 'WCDI_Invoice_Manager' ) ) {
			return $html;
		}
		$css = WCDI_Invoice_Manager::get_noto_sans_font_face_css();
		if ( '' === $css ) {
			return $html;
		}
		$style = '<style type="text/css">' . $css . '</style>';
		if ( preg_match( '/<head[^>]*>/i', $html ) ) {
			return preg_replace( '/<head[^>]*>/i', '$0' . $style, $html, 1 );
		}
		return $style . $html;
	}

	/**
	 * Register Noto Sans with Dompdf FontMetrics so @font-face resolves in PDF.
	 *
	 * @param \Dompdf\Dompdf $dompdf Dompdf instance.
	 */
	protected static function register_noto_sans_fonts( $dompdf ) {
		if ( ! is_object( $dompdf ) || ! method_exists( $dompdf, 'getFontMetrics' ) ) {
			return;
		}

		$regular = WCDI_PATH . 'assets/fonts/NotoSans-Regular.ttf';
		$bold    = WCDI_PATH . 'assets/fonts/NotoSans-Bold.ttf';

		if ( ! is_readable( $regular ) ) {
			return;
		}

		$metrics = $dompdf->getFontMetrics();

		$to_file_url = static function ( $path ) {
			$real = realpath( $path );
			if ( false === $real ) {
				$real = $path;
			}
			$real = str_replace( '\\', '/', $real );
			// Windows: file:///C:/path
			if ( preg_match( '/^[A-Za-z]:\//', $real ) ) {
				return 'file:///' . $real;
			}
			if ( 0 !== strpos( $real, '/' ) ) {
				$real = '/' . $real;
			}
			return 'file://' . $real;
		};

		try {
			$metrics->registerFont(
				array(
					'family' => 'Noto Sans',
					'style'  => 'normal',
					'weight' => 'normal',
				),
				$to_file_url( $regular )
			);
			if ( is_readable( $bold ) ) {
				$metrics->registerFont(
					array(
						'family' => 'Noto Sans',
						'style'  => 'normal',
						'weight' => 'bold',
					),
					$to_file_url( $bold )
				);
			}
		} catch ( \Exception $e ) {
			if ( function_exists( 'wc_get_logger' ) ) {
				wc_get_logger()->warning(
					'Noto Sans font registration failed: ' . $e->getMessage(),
					array( 'source' => 'rakeshdhiman-invoice-manager-woocommerce' )
				);
			}
		}
	}

	
	protected static function pdf_error_from_exception( \Exception $exception ) {
		if ( function_exists( 'wc_get_logger' ) ) {
			wc_get_logger()->error(
				'PDF Generation Error: ' . $exception->getMessage(),
				array( 'source' => 'rakeshdhiman-invoice-manager-woocommerce' )
			);
		}

		if ( false !== strpos( $exception->getMessage(), 'Parent table not found for table cell' ) ) {
			return new WP_Error(
				'wcdi_pdf_table_error',
				__( 'PDF generation failed because the custom template has invalid table structure. Check table, tr, td, th, or CSS table display rules.', 'rakeshdhiman-invoice-manager-woocommerce' )
			);
		}

		return new WP_Error( 'wcdi_pdf_render_error', $exception->getMessage() );
	}

	/**
	 * Check if HTML is from a custom template.
	 *
	 * Custom templates have the wcdi-custom-page class, while default templates have wcdi-page class.
	 *
	 * @since 2.0.1
	 * @param string $html Full HTML document.
	 * @return bool True if custom template, false otherwise.
	 */
	protected static function is_custom_template_html( $html ) {
		return false !== stripos( $html, 'wcdi-custom-page' );
	}

	/**
	 * Preprocess HTML to fix common DOMPDF compatibility issues.
	 *
	 * This method addresses issues with custom HTML/CSS layouts that use
	 * div-based structures or CSS table properties that DOMPDF doesn't handle well.
	 *
	 * @since 2.0.0
	 * @param string $html Full HTML document.
	 * @return string Preprocessed HTML.
	 */
	protected static function preprocess_html_for_dompdf( $html ) {
		$html = self::normalize_css_for_dompdf( $html );

		$html = self::fix_html_structure( $html );

		return $html;
	}

	/**
	 * Normalize CSS to be DOMPDF-friendly.
	 *
	 * Removes or replaces CSS properties that cause issues with DOMPDF,
	 * particularly display: table-* properties without proper structure.
	 *
	 * @since 2.0.0
	 * @param string $html Full HTML document.
	 * @return string HTML with normalized CSS.
	 */
	protected static function normalize_css_for_dompdf( $html ) {
		$pattern = '/<style[^>]*>(.*?)<\/style>/is';

		$html = preg_replace_callback( $pattern, function ( $matches ) {
			$css = $matches[1];

			$problematic_properties = array(
				'/display\s*:\s*flex\s*;?/i'          => 'display: block;',
				'/display\s*:\s*inline-flex\s*;?/i'   => 'display: inline-block;',
				'/display\s*:\s*grid\s*;?/i'          => 'display: block;',
				'/display\s*:\s*inline-grid\s*;?/i'   => 'display: inline-block;',
				'/flex-direction\s*:[^;]+;?/i'        => '',
				'/flex-wrap\s*:[^;]+;?/i'             => '',
				'/flex-flow\s*:[^;]+;?/i'             => '',
				'/justify-content\s*:[^;]+;?/i'       => '',
				'/align-items\s*:[^;]+;?/i'           => '',
				'/align-content\s*:[^;]+;?/i'         => '',
				'/grid-template-columns\s*:[^;]+;?/i' => '',
				'/grid-template-rows\s*:[^;]+;?/i'    => '',
				'/grid-gap\s*:[^;]+;?/i'              => '',
				'/gap\s*:[^;]+;?/i'                   => '',
				'/transform\s*:[^;]+;?/i'             => '',
				'/position\s*:\s*sticky\s*;?/i'       => 'position: relative;',
			);

			foreach ( $problematic_properties as $pattern => $replacement ) {
				$css = preg_replace( $pattern, $replacement, $css );
			}

			$css = preg_replace_callback(
				'/([^{]+)\{([^}]*display\s*:\s*table(?:-row|-cell)?\s*;?[^}]*)\}/is',
				function ( $match ) {
					$selector = trim( $match[1] );
					$rules    = $match[2];

					if ( preg_match( '/\b(table|thead|tbody|tfoot|tr|td|th)\b/i', $selector ) ) {
						return $match[0];
					}

					if ( preg_match( '/\.(wcdi-products|wcdi-totals|wcdi-bank|wcdi-summary|wcdi-footer-grid|wcdi-terms)/i', $selector ) ) {
						return $match[0];
					}

					$rules = preg_replace( '/display\s*:\s*table\s*;?/i', 'display: block;', $rules );
					$rules = preg_replace( '/display\s*:\s*table-row\s*;?/i', 'display: block;', $rules );
					$rules = preg_replace( '/display\s*:\s*table-cell\s*;?/i', 'display: inline-block; vertical-align: top;', $rules );

					return $selector . '{' . $rules . '}';
				},
				$css
			);

			$css = preg_replace( '/;+/', ';', $css );
			$css = preg_replace( '/\{\s*;/', '{', $css );
			$css = preg_replace( '/;\s*\}/', '}', $css );

			return '<style>' . $css . '</style>'; // phpcs:ignore WordPress.WP.EnqueuedResources.NonEnqueuedStylesheet -- This HTML string is fed directly to Dompdf's server-side renderer to produce a PDF; it is never dispatched as a browser page, so there is no head/footer for wp_enqueue_style() to attach to.
		}, $html );

		return $html;
	}

	/**
	 * Fix common HTML structure issues for DOMPDF.
	 *
	 * @since 2.0.0
	 * @param string $html Full HTML document.
	 * @return string Fixed HTML.
	 */
	protected static function fix_html_structure( $html ) {
		if ( false === stripos( $html, '<!DOCTYPE' ) ) {
			$html = '<!DOCTYPE html>' . "\n" . $html;
		}

		$html = preg_replace( '/<script[^>]*>.*?<\/script>/is', '', $html );

		$html = preg_replace( '/<div([^>]*)\/>/i', '<div$1></div>', $html );

		$html = preg_replace_callback( '/<img([^>]*)>/i', function ( $match ) {
			$attrs = $match[1];
			if ( false === stripos( $attrs, 'width' ) && false === stripos( $attrs, 'style' ) ) {
				$attrs .= ' style="max-width: 100%; height: auto;"';
			}
			return '<img' . $attrs . '>';
		}, $html );

		return $html;
	}

	/**
	 * Render a friendly styled error page instead of a blank screen when PDF fails.
	 *
	 * @since 2.0.2
	 * @param string $message Human-readable error description.
	 */
	public static function render_pdf_error_page( $message ) {
		if ( ob_get_level() ) {
			ob_end_clean();
		}
		if ( ! headers_sent() ) {
			header( 'Content-Type: text/html; charset=utf-8' );
			header( 'HTTP/1.1 500 Internal Server Error' );
		}
		$message = esc_html( (string) $message );

		// Standalone document (no wp_head()), so the style is registered
		// with inline content attached, then printed directly.
		wp_register_style( 'wcdi-pdf-error', false, array(), WCDI_VERSION );
		wp_add_inline_style(
			'wcdi-pdf-error',
			'*{box-sizing:border-box;margin:0;padding:0}
			body{font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif;background:#f6f7f7;
				color:#1d2327;display:flex;align-items:center;justify-content:center;min-height:100vh;padding:24px}
			.box{background:#fff;border:1px solid #dcdcde;border-left:4px solid #d63638;border-radius:8px;
				padding:32px 36px;max-width:540px;width:100%;box-shadow:0 2px 8px rgba(0,0,0,.07)}
			.icon{font-size:32px;margin-bottom:16px}
			h1{font-size:18px;font-weight:600;color:#d63638;margin-bottom:12px}
			p{font-size:14px;line-height:1.6;color:#50575e;margin-bottom:20px}
			.detail{background:#f6f7f7;border:1px solid #dcdcde;border-radius:4px;padding:12px 14px;
				font-size:13px;font-family:monospace;color:#3c434a;margin-bottom:24px;word-break:break-word}
			a{display:inline-block;padding:8px 16px;background:#2271b1;color:#fff;border-radius:4px;
				text-decoration:none;font-size:13px;font-weight:500}'
		);
		wp_enqueue_style( 'wcdi-pdf-error' );
		?>
<!DOCTYPE html>
<html>
<head>
	<meta charset="utf-8">
	<title><?php esc_html_e( 'PDF Generation Failed', 'rakeshdhiman-invoice-manager-woocommerce' ); ?></title>
	<?php wp_print_styles( 'wcdi-pdf-error' ); ?>
</head>
<body>
	<div class="box">
		<div class="icon">&#9888;</div>
		<h1><?php esc_html_e( 'PDF Generation Failed', 'rakeshdhiman-invoice-manager-woocommerce' ); ?></h1>
		<p><?php esc_html_e( 'The invoice PDF could not be generated. Check your PDF settings or contact support if the problem persists.', 'rakeshdhiman-invoice-manager-woocommerce' ); ?></p>
		<div class="detail"><?php echo $message; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></div>
		<a href="javascript:history.back()"><?php esc_html_e( '&larr; Go back', 'rakeshdhiman-invoice-manager-woocommerce' ); ?></a>
	</div>
</body>
</html>
		<?php
		exit;
	}
}