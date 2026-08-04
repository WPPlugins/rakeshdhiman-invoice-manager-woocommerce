(function () {
	'use strict';

	const DEBOUNCE_DELAY = 1000;

	const PREVIEW_SELECTOR = '.wcdi-admin-wrap';
	const INPUT_SELECTOR = '.wcdi-preview-input';
	const TEMPLATE_MODE_SELECTOR =
		'select[name="wcdi_pro_settings[template_mode]"]';

	const IFRAME_SELECTOR = '#wcdi-preview-iframe';

	const LOADING_SELECTOR = '.wcdi-preview-loading';
	const CONTENT_SELECTOR = '.wcdi-preview-content';

	const ERROR_SELECTOR = '.wcdi-preview-error';
	const ERROR_MESSAGE_SELECTOR =
		'.wcdi-preview-error-message';

	let debounceTimer = null;
	let isLoading = false;
	let hasPreview = false;
	let activeRequest = null;
	let requestId = 0;

	const config = window.wcdiAdminPreview || {};
	const messages = config.i18n || {};

	/**
	 * Get nonce
	 */
	function getPreviewNonce() {

		const nonceInput =
			document.getElementById(
				'wcdi-preview-nonce'
			);

		return nonceInput
			? nonceInput.value
			: config.nonce || '';
	}

	/**
	 * Show loading
	 */
	function showLoading() {

		const loading =
			document.querySelector(
				LOADING_SELECTOR
			);

		const content =
			document.querySelector(
				CONTENT_SELECTOR
			);

		const error =
			document.querySelector(
				ERROR_SELECTOR
			);

		if (loading) {
			loading.style.display = 'block';
		}

		if (content && !hasPreview) {
			content.style.display = 'none';
		}

		if (error) {
			error.style.display = 'none';
		}

		isLoading = true;
	}

	/**
	 * Hide loading
	 */
	function hideLoading() {

		const loading =
			document.querySelector(
				LOADING_SELECTOR
			);

		if (loading) {
			loading.style.display = 'none';
		}

		isLoading = false;
	}

	/**
	 * Show error
	 */
	function showError(message) {

		const error =
			document.querySelector(
				ERROR_SELECTOR
			);

		const errorMessage =
			document.querySelector(
				ERROR_MESSAGE_SELECTOR
			);

		const content =
			document.querySelector(
				CONTENT_SELECTOR
			);

		if (error && errorMessage) {

			errorMessage.textContent = message;

			error.style.display = 'block';
		}

		if (content) {
			content.style.display = 'none';
		}

		hideLoading();
	}

	/**
	 * Hide error
	 */
	function hideError() {

		const error =
			document.querySelector(
				ERROR_SELECTOR
			);

		if (error) {
			error.style.display = 'none';
		}
	}

	/**
	 * Toggle custom template rows
	 */
	function toggleCustomTemplateRows(value) {

		document
			.querySelectorAll(
				'.wcdi_custom_template_html_row'
			)
			.forEach((row) => {

				row.style.display =
					value === 'custom'
						? 'table-row'
						: 'none';
			});

		const textarea = document.querySelector('#wcdi_custom_template_html');

		if (value === 'custom') {
			if (textarea) {
				textarea.setAttribute('required', true);
			}
		} else {
			if (textarea) {
				textarea.removeAttribute('required');
			}
		}
	}

	/**
	 * Update preview
	 */
	function updatePreview() {
		showLoading();
		hideError();

		requestId += 1;
		const currentRequestId = requestId;

		if (activeRequest) {
			activeRequest.abort();
		}

		activeRequest = new AbortController();

		const nonce = getPreviewNonce();

		if (!nonce) {

			showError(
				messages.nonceMissing ||
					'Security nonce not found. Please refresh the page.'
			);

			return;
		}

		const ajaxData = new FormData();

		ajaxData.append(
			'action',
			'wcdi_get_preview_invoice'
		);

		ajaxData.append(
			'nonce',
			nonce
		);

		const form =
			document.getElementById(
				'wcdi-settings-form'
			);

		if (!form) {
			showError(
				messages.previewFailed ||
					'Failed to generate preview.'
			);

			return;
		}

		const formData = new FormData(form);

		// Preserve duplicate fields like email_attachment_types[].
		// Pro's invoice-layout fields live under a separate array
		// (wcdi_pro_settings) since they're stored in their own option -
		// forward both prefixes to the preview endpoint.
		for (const [key, value] of formData.entries()) {
			if (
				!key.startsWith('wcdi_settings[') &&
				!key.startsWith('wcdi_pro_settings[')
			) {
				continue;
			}

			ajaxData.append(
				key,
				value
			);
		}

		fetch(config.ajaxUrl || ajaxurl, {
			method: 'POST',
			body: ajaxData,
			credentials: 'same-origin',
			signal: activeRequest.signal,
		})
			.then((response) => {
				return response.text().then((text) => ({
					ok: response.ok,
					status: response.status,
					text,
				}));
			})
			.then((responseData) => {

				let data;

				try {

					data = JSON.parse(responseData.text);

				} catch (e) {

					console.error(
						'Invalid JSON Response:',
						responseData.text
					);

					showError(
						messages.invalidJson ||
							'Invalid server response. Please try again.'
					);

					return;
				}

				if (currentRequestId !== requestId) {
					return;
				}

				hideLoading();
				activeRequest = null;

				if (!responseData.ok) {
					showError(getAjaxErrorMessage(data));

					return;
				}

				if (
					data.success &&
					data.data &&
					data.data.html
				) {

					const iframe =
						document.querySelector(
							IFRAME_SELECTOR
						);

					if (iframe) {
						iframe.srcdoc = data.data.html;
						hasPreview = true;
					}

					const content =
						document.querySelector(
							CONTENT_SELECTOR
						);

					if (content) {
						content.style.display =
							'flex';
					}

				} else {

					const errorMsg =
						data.data &&
							typeof data.data === 'string'
							? data.data
							: messages.previewFailed ||
								'Failed to generate preview.';

					showError(errorMsg);
				}
			})
			.catch((error) => {
				if (error.name === 'AbortError') {
					return;
				}

				activeRequest = null;

				console.error(
					'Preview update error:',
					error
				);

				showError(
					messages.previewErrored ||
						'An error occurred while updating the preview.'
				);
			});
	}

	function getAjaxErrorMessage(data) {
		if (data && typeof data.data === 'string') {
			return data.data;
		}

		if (data && data.data && typeof data.data.message === 'string') {
			return data.data.message;
		}

		return messages.previewErrored ||
			'An error occurred while updating the preview.';
	}

	/**
	 * Debounced update
	 */
	function debouncedUpdatePreview(event = null) {

		clearTimeout(debounceTimer);

		if (event && event.target) {

			const element = event.target;

			if (
				element.matches(TEMPLATE_MODE_SELECTOR)
			) {

				toggleCustomTemplateRows(
					element.value
				);

				updatePreview();

				return;
			}
		}

		debounceTimer = setTimeout(
			updatePreview,
			DEBOUNCE_DELAY
		);
	}

	/**
	 * Attach listeners
	 */
	function attachEventListeners() {

		const inputs =
			document.querySelectorAll(
				INPUT_SELECTOR
			);

		inputs.forEach((input) => {

			if (input.matches(TEMPLATE_MODE_SELECTOR)) {
				input.addEventListener(
					'change',
					debouncedUpdatePreview
				);

				return;
			}

			// Checkbox / radio
			if (
				input.type === 'checkbox' ||
				input.type === 'radio'
			) {

				input.addEventListener(
					'change',
					debouncedUpdatePreview
				);

			} else {

				input.addEventListener(
					'input',
					debouncedUpdatePreview
				);

				input.addEventListener(
					'change',
					debouncedUpdatePreview
				);
			}
		});
	}

	/**
	 * Init
	 */
	function init() {

		const preview =
			document.querySelector(
				PREVIEW_SELECTOR
			);

		if (!preview) {
			return;
		}

		attachEventListeners();

		// Initial select state
		const templateModeSelect =
			document.querySelector(
				TEMPLATE_MODE_SELECTOR
			);

		if (templateModeSelect) {

			toggleCustomTemplateRows(
				templateModeSelect.value
			);
		}

		// WP media uploader
		if (
			window.wc &&
			window.wc.medias
		) {

			window.wc.medias.on(
				'select',
				function () {

					debouncedUpdatePreview();
				}
			);
		}

		// Initial preview
		updatePreview();
	}

	/**
	 * DOM Ready
	 */
	if (
		document.readyState === 'loading'
	) {

		document.addEventListener(
			'DOMContentLoaded',
			init
		);

	} else {

		init();
	}

})();
