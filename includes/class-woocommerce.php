<?php

namespace License_Manager;

defined('ABSPATH') || exit;

class WooCommerce
{
	protected $licenses;

	public function __construct()
	{
		$this->licenses = new License_Repository();

		add_action('woocommerce_product_options_general_product_data', array($this, 'render_product_fields'));
		add_action('woocommerce_admin_process_product_object', array($this, 'save_product_fields'));
		add_action('woocommerce_order_status_processing', array($this, 'issue_order_licenses'));
		add_action('woocommerce_order_status_completed', array($this, 'issue_order_licenses'));
		add_action('woocommerce_order_status_cancelled', array($this, 'revoke_order_licenses'));
		add_action('woocommerce_order_status_refunded', array($this, 'revoke_order_licenses'));
	}

	public function render_product_fields()
	{
		if (!function_exists('woocommerce_wp_checkbox')) {
			return;
		}

		global $post;

		if (empty($post->ID)) {
			return;
		}

		$product = wc_get_product($post->ID);
		if (!$product) {
			return;
		}

		echo '<div class="options_group">';
		woocommerce_wp_checkbox(array(
			'id' => '_license_manager_license_enabled',
			'label' => __('License this product', 'license-manager'),
			'description' => __('Issue a software license when an order for this product is paid.', 'license-manager'),
		));
		woocommerce_wp_text_input(array(
			'id' => '_license_manager_activation_limit',
			'label' => __('Allowed activations', 'license-manager'),
			'description' => __('Maximum number of sites that can use each license.', 'license-manager'),
			'type' => 'number',
			'desc_tip' => true,
			'custom_attributes' => array('min' => '1', 'step' => '1'),
		));
		woocommerce_wp_text_input(array(
			'id' => '_license_manager_plugin_slug',
			'label' => __('Plugin slug', 'license-manager'),
			'description' => __('Must match the slug configured in the premium plugin updater.', 'license-manager'),
			'value' => $product->get_meta('_license_manager_plugin_slug', true) ?: $product->get_slug(),
			'desc_tip' => true,
		));
		woocommerce_wp_text_input(array(
			'id' => '_license_manager_plugin_version',
			'label' => __('Latest plugin version', 'license-manager'),
			'description' => __('Version number included in the selected update ZIP.', 'license-manager'),
			'value' => $product->get_meta('_license_manager_plugin_version', true),
			'desc_tip' => true,
		));
		$download_options = array('' => __('Select an update ZIP', 'license-manager'));
		foreach ($product->get_downloads() as $download_id => $download) {
			if (!$this->is_zip_download($download)) {
				continue;
			}

			$download_options[$download_id] = $download->get_name();
		}
		woocommerce_wp_select(array(
			'id' => '_license_manager_update_download_id',
			'label' => __('Plugin update ZIP', 'license-manager'),
			'description' => __('Add a downloadable ZIP file to this product, then select it here.', 'license-manager'),
			'value' => $product->get_meta('_license_manager_update_download_id', true),
			'options' => $download_options,
			'desc_tip' => true,
		));
		echo '</div>';
	}

	public function save_product_fields($product)
	{
		if (
			!isset($_POST['woocommerce_meta_nonce'])
			|| !wp_verify_nonce(wp_unslash($_POST['woocommerce_meta_nonce']), 'woocommerce_save_data')
			|| !current_user_can('edit_post', $product->get_id())
		) {
			return;
		}

		$product->update_meta_data(
			'_license_manager_license_enabled',
			isset($_POST['_license_manager_license_enabled']) ? 'yes' : 'no'
		);

		if (isset($_POST['_license_manager_activation_limit'])) {
			$product->update_meta_data(
				'_license_manager_activation_limit',
				max(1, absint(wp_unslash($_POST['_license_manager_activation_limit'])))
			);
		}

		if (isset($_POST['_license_manager_plugin_slug'])) {
			$plugin_slug = sanitize_title(wp_unslash($_POST['_license_manager_plugin_slug']));
			$product->update_meta_data('_license_manager_plugin_slug', $plugin_slug ?: $product->get_slug());
		}

		if (isset($_POST['_license_manager_plugin_version'])) {
			$product->update_meta_data(
				'_license_manager_plugin_version',
				sanitize_text_field(wp_unslash($_POST['_license_manager_plugin_version']))
			);
		}

		if (isset($_POST['_license_manager_update_download_id'])) {
			$download_id = sanitize_text_field(wp_unslash($_POST['_license_manager_update_download_id']));
			$downloads = $product->get_downloads();

			if (isset($downloads[$download_id]) && $this->is_zip_download($downloads[$download_id])) {
				$product->update_meta_data('_license_manager_update_download_id', $download_id);
			} else {
				$product->delete_meta_data('_license_manager_update_download_id');
			}
		}
	}

	public function issue_order_licenses($order_id)
	{
		$order = wc_get_order($order_id);
		if (!$order) {
			return;
		}

		foreach ($order->get_items() as $item) {
			$product_id = $item->get_product_id();
			$product = wc_get_product($product_id);

			if (!$product || 'yes' !== $this->get_product_license_setting($product, 'license_enabled')) {
				continue;
			}

			$quantity = absint($item->get_quantity());
			if (!$quantity) {
				continue;
			}

			$keys = $item->get_meta('_license_manager_license_keys', true);
			if (empty($keys)) {
				$keys = $item->get_meta('_lm_license_keys', true);
			}

			$keys = is_array($keys) ? $keys : array();

			for ($index = 1; $index <= $quantity; $index++) {
				if (isset($keys[$index])) {
					continue;
				}

				$key = $this->generate_license_key();
				$license_id = $this->licenses->create_license($key, array(
					'product_id' => $product_id,
					'order_id' => $order->get_id(),
					'order_item_id' => $item->get_id(),
					'purchase_index' => $index,
					'customer_email' => $order->get_billing_email(),
					'activation_limit' => $this->get_product_license_setting($product, 'activation_limit') ?: 1,
				));

				if (is_wp_error($license_id)) {
					if (function_exists('wc_get_logger')) {
						wc_get_logger()->error(
							$license_id->get_error_message(),
							array('source' => 'license-manager', 'order_id' => $order->get_id(), 'order_item_id' => $item->get_id())
						);
					}
					$order->add_order_note(
						__(
							'A license could not be issued for one of this order\'s products. Please check the License Manager logs.',
							'license-manager'
						)
					);
					continue;
				}

				$keys[$index] = $key;
				$item->add_meta_data(__('License key', 'license-manager'), $key, false);
				$item->update_meta_data('_license_manager_license_keys', $keys);
				$item->save();
			}
		}
	}

	public function revoke_order_licenses($order_id)
	{
		if (!$this->licenses->update_order_licenses_status($order_id, 'revoked') && function_exists('wc_get_logger')) {
			wc_get_logger()->error(
				__('Licenses for this order could not be revoked.', 'license-manager'),
				array('source' => 'license-manager', 'order_id' => absint($order_id))
			);
		}
	}

	private function generate_license_key()
	{
		$segments = array();

		for ($index = 0; $index < 4; $index++) {
			$segments[] = strtoupper(wp_generate_password(8, false, false));
		}

		return 'LM-' . implode('-', $segments);
	}

	private function get_product_license_setting($product, $setting)
	{
		// Support metadata created by early development builds.
		$meta_key = 'license_enabled' === $setting
			? '_license_manager_license_enabled'
			: '_license_manager_activation_limit';
		$legacy_meta_key = 'license_enabled' === $setting ? '_lm_license_enabled' : '_lm_activation_limit';
		$value = $product->get_meta($meta_key, true);

		return '' === $value ? $product->get_meta($legacy_meta_key, true) : $value;
	}

	private function is_zip_download($download)
	{
		$file_path = wp_parse_url($download->get_file(), PHP_URL_PATH);

		return 'zip' === strtolower(pathinfo($file_path, PATHINFO_EXTENSION));
	}
}
