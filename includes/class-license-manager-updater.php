<?php

namespace License_Manager\Client;

defined('ABSPATH') || exit;

if (!class_exists(__NAMESPACE__ . '\Updater', false)) {
	class Updater
	{
		protected $settings;

		public function __construct($settings)
		{
			$defaults = array(
				'api_url' => '',
				'plugin_file' => '',
				'plugin_name' => '',
				'plugin_slug' => '',
				'version' => '',
				'license_key_callback' => null,
			);
			$this->settings = wp_parse_args($settings, $defaults);

			if (!$this->has_valid_settings()) {
				_doing_it_wrong(
					__METHOD__,
					esc_html__('The license updater settings are incomplete or invalid.', 'license-manager'),
					'1.0.0'
				);
				return;
			}

			add_filter('pre_set_site_transient_update_plugins', array($this, 'check_for_updates'));
		}

		public function check_for_updates($transient)
		{
			$plugin_file = $this->settings['plugin_file'];
			if (!is_object($transient) || empty($transient->checked[$plugin_file])) {
				return $transient;
			}

			$license_key = call_user_func($this->settings['license_key_callback']);
			$license_key = is_string($license_key) ? sanitize_text_field($license_key) : '';
			if ('' === $license_key) {
				return $transient;
			}

			$response = wp_remote_post(
				trailingslashit($this->settings['api_url']) . 'update-check',
				array(
					'timeout' => 15,
					'redirection' => 0,
					'sslverify' => true,
					'headers' => array('Content-Type' => 'application/json'),
					'body' => wp_json_encode(array(
						'license_key' => $license_key,
						'site_url' => home_url(),
						'plugin_slug' => $this->settings['plugin_slug'],
						'installed_version' => $this->settings['version'],
					)),
				)
			);

			if (is_wp_error($response) || 200 !== wp_remote_retrieve_response_code($response)) {
				return $transient;
			}

			$update = json_decode(wp_remote_retrieve_body($response), true);
			if (
				!is_array($update)
				|| empty($update['slug'])
				|| $update['slug'] !== $this->settings['plugin_slug']
				|| empty($update['version'])
				|| !$this->is_valid_version($update['version'])
			) {
				return $transient;
			}

			if (!isset($transient->response) || !is_array($transient->response)) {
				$transient->response = array();
			}
			if (!isset($transient->no_update) || !is_array($transient->no_update)) {
				$transient->no_update = array();
			}

			$update_data = array(
				'id' => !empty($update['url']) ? esc_url_raw($update['url']) : $this->settings['api_url'],
				'slug' => $this->settings['plugin_slug'],
				'plugin' => $plugin_file,
				'name' => $this->settings['plugin_name'],
				'new_version' => sanitize_text_field($update['version']),
				'url' => !empty($update['url']) ? esc_url_raw($update['url']) : '',
			);

			if (
				!empty($update['update_available'])
				&& version_compare($update_data['new_version'], $this->settings['version'], '>')
				&& $this->is_valid_package_url(isset($update['package']) ? $update['package'] : '')
			) {
				$update_data['package'] = esc_url_raw($update['package']);
				$transient->response[$plugin_file] = (object) $update_data;
				unset($transient->no_update[$plugin_file]);
			} else {
				$update_data['package'] = false;
				$transient->no_update[$plugin_file] = (object) $update_data;
				unset($transient->response[$plugin_file]);
			}

			return $transient;
		}

		public function activate_license()
		{
			return $this->request_license_action('activate');
		}

		public function deactivate_license()
		{
			return $this->request_license_action('deactivate');
		}

		private function request_license_action($action)
		{
			if (!in_array($action, array('activate', 'deactivate'), true)) {
				return new \WP_Error(
					'invalid_license_action',
					__('The requested license action is invalid.', 'license-manager')
				);
			}

			$license_key = call_user_func($this->settings['license_key_callback']);
			$license_key = is_string($license_key) ? sanitize_text_field($license_key) : '';
			if ('' === $license_key) {
				return new \WP_Error(
					'license_key_missing',
					__('Enter a license key before activating it.', 'license-manager')
				);
			}

			$response = wp_remote_post(
				trailingslashit($this->settings['api_url']) . $action,
				array(
					'timeout' => 15,
					'redirection' => 0,
					'sslverify' => true,
					'headers' => array('Content-Type' => 'application/json'),
					'body' => wp_json_encode(array(
						'license_key' => $license_key,
						'site_url' => home_url(),
					)),
				)
			);

			if (is_wp_error($response)) {
				return $response;
			}

			$response_code = wp_remote_retrieve_response_code($response);
			$body = json_decode(wp_remote_retrieve_body($response), true);
			if ($response_code < 200 || $response_code >= 300 || !is_array($body)) {
				return new \WP_Error(
					isset($body['code']) ? sanitize_key($body['code']) : 'license_action_failed',
					isset($body['message'])
						? sanitize_text_field($body['message'])
						: __('The license server could not complete the request.', 'license-manager'),
					array('status' => $response_code)
				);
			}

			return $body;
		}

		private function has_valid_settings()
		{
			$api_url = wp_parse_url($this->settings['api_url']);

			return is_array($api_url)
				&& isset($api_url['scheme'], $api_url['host'])
				&& 'https' === strtolower($api_url['scheme'])
				&& empty($api_url['query'])
				&& empty($api_url['fragment'])
				&& '' !== $this->settings['plugin_file']
				&& '' !== $this->settings['plugin_name']
				&& '' !== sanitize_title($this->settings['plugin_slug'])
				&& $this->settings['plugin_slug'] === sanitize_title($this->settings['plugin_slug'])
				&& $this->is_valid_version($this->settings['version'])
				&& is_callable($this->settings['license_key_callback']);
		}

		private function is_valid_package_url($package_url)
		{
			$package = is_string($package_url) ? wp_parse_url($package_url) : false;
			$api = wp_parse_url($this->settings['api_url']);
			$api_port = isset($api['port']) ? (int) $api['port'] : 443;
			$package_port = is_array($package) && isset($package['port']) ? (int) $package['port'] : 443;

			return is_array($package)
				&& isset($package['scheme'], $package['host'])
				&& 'https' === strtolower($package['scheme'])
				&& strtolower($package['host']) === strtolower($api['host'])
				&& $package_port === $api_port;
		}

		private function is_valid_version($version)
		{
			return is_string($version)
				&& (bool) preg_match('/^\d+(?:\.\d+)*(?:[-+][a-zA-Z0-9.-]+)?$/', $version);
		}
	}
}
