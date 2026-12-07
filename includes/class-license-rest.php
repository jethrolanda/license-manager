<?php

namespace License_Manager;

defined('ABSPATH') || exit;

class License_Rest
{
	protected $licenses;

	public function __construct()
	{
		$this->licenses = new License_Repository();
		add_action('rest_api_init', array($this, 'register_routes'));
	}

	public function register_routes()
	{
		$args = array(
			'license_key' => array(
				'required' => true,
				'type' => 'string',
				'sanitize_callback' => 'sanitize_text_field',
			),
			'site_url' => array(
				'required' => true,
				'type' => 'string',
				'sanitize_callback' => 'esc_url_raw',
			),
		);

		register_rest_route('license-manager/v1', '/activate', array(
			'methods' => \WP_REST_Server::CREATABLE,
			'callback' => array($this, 'activate'),
			'permission_callback' => '__return_true',
			'args' => $args,
		));
		register_rest_route('license-manager/v1', '/deactivate', array(
			'methods' => \WP_REST_Server::CREATABLE,
			'callback' => array($this, 'deactivate'),
			'permission_callback' => '__return_true',
			'args' => $args,
		));
		register_rest_route('license-manager/v1', '/validate', array(
			'methods' => \WP_REST_Server::CREATABLE,
			'callback' => array($this, 'validate'),
			'permission_callback' => '__return_true',
			'args' => $args,
		));

		$update_args = array_merge(
			$args,
			array(
				'plugin_slug' => array(
					'required' => true,
					'type' => 'string',
					'sanitize_callback' => 'sanitize_title',
				),
				'installed_version' => array(
					'required' => true,
					'type' => 'string',
					'sanitize_callback' => 'sanitize_text_field',
				),
			)
		);

		register_rest_route('license-manager/v1', '/update-check', array(
			'methods' => \WP_REST_Server::CREATABLE,
			'callback' => array($this, 'check_for_update'),
			'permission_callback' => '__return_true',
			'args' => $update_args,
		));
		register_rest_route('license-manager/v1', '/update-package', array(
			'methods' => \WP_REST_Server::READABLE,
			'callback' => array($this, 'download_update_package'),
			'permission_callback' => '__return_true',
			'args' => array(
				'token' => array(
					'required' => true,
					'type' => 'string',
					'sanitize_callback' => 'sanitize_text_field',
				),
				'signature' => array(
					'required' => true,
					'type' => 'string',
					'sanitize_callback' => 'sanitize_text_field',
				),
			),
		));
	}

	public function activate($request)
	{
		$license = $this->find_license($request);
		if (is_wp_error($license)) {
			return $license;
		}

		if (!$this->is_license_active($license)) {
			return new \WP_Error(
				'license_inactive',
				__('This license is expired or has been revoked.', 'license-manager'),
				array('status' => 403)
			);
		}

		$site_url = $this->normalize_site_url($request->get_param('site_url'));
		if (is_wp_error($site_url)) {
			return $site_url;
		}

		$activated = $this->licenses->activate($license, $site_url);
		if (is_wp_error($activated)) {
			return $activated;
		}

		return rest_ensure_response(array(
			'success' => true,
			'message' => __('License activated for this site.', 'license-manager'),
			'activations' => $this->licenses->count_activations($license->id),
			'activation_limit' => (int) $license->activation_limit,
		));
	}

	public function deactivate($request)
	{
		$license = $this->find_license($request);
		if (is_wp_error($license)) {
			return $license;
		}

		$site_url = $this->normalize_site_url($request->get_param('site_url'));
		if (is_wp_error($site_url)) {
			return $site_url;
		}

		if (!$this->licenses->deactivate($license->id, $site_url)) {
			return new \WP_Error(
				'deactivation_failed',
				__('This site could not be deactivated.', 'license-manager'),
				array('status' => 500)
			);
		}

		return rest_ensure_response(array(
			'success' => true,
			'message' => __('License deactivated for this site.', 'license-manager'),
			'activations' => $this->licenses->count_activations($license->id),
		));
	}

	public function validate($request)
	{
		$license = $this->find_license($request);
		if (is_wp_error($license)) {
			return rest_ensure_response(array('valid' => false, 'status' => 'invalid'));
		}

		$site_url = $this->normalize_site_url($request->get_param('site_url'));
		if (is_wp_error($site_url)) {
			return $site_url;
		}

		$valid = $this->is_license_active($license);

		return rest_ensure_response(array(
			'valid' => $valid,
			'status' => $valid ? 'active' : ('active' === $license->status ? 'expired' : 'revoked'),
			'activated' => $valid && $this->licenses->has_activation($license->id, $site_url),
			'activations' => $this->licenses->count_activations($license->id),
			'activation_limit' => (int) $license->activation_limit,
			'expires_at' => $license->expires_at,
		));
	}

	public function check_for_update($request)
	{
		$license = $this->find_license($request);
		if (is_wp_error($license)) {
			return $license;
		}

		if (!$this->is_license_active($license)) {
			return new \WP_Error(
				'license_inactive',
				__('This license is expired or has been revoked.', 'license-manager'),
				array('status' => 403)
			);
		}

		$site_url = $this->normalize_site_url($request->get_param('site_url'));
		if (is_wp_error($site_url)) {
			return $site_url;
		}

		if (!function_exists('wc_get_product')) {
			return new \WP_Error(
				'woocommerce_unavailable',
				__('WooCommerce must be active to check software updates.', 'license-manager'),
				array('status' => 503)
			);
		}

		$product = wc_get_product($license->product_id);
		$plugin_slug = sanitize_title($request->get_param('plugin_slug'));
		if (!$product || !$this->is_product_licensed($product)) {
			return new \WP_Error(
				'product_not_licensed',
				__('This product is not configured for software updates.', 'license-manager'),
				array('status' => 404)
			);
		}

		$licensed_slug = $product->get_meta('_license_manager_plugin_slug', true) ?: $product->get_slug();
		if ($plugin_slug !== $licensed_slug) {
			return new \WP_Error(
				'product_mismatch',
				__('This license does not belong to the requested plugin.', 'license-manager'),
				array('status' => 403)
			);
		}

		$latest_version = sanitize_text_field($product->get_meta('_license_manager_plugin_version', true));
		$installed_version = sanitize_text_field($request->get_param('installed_version'));
		$download_id = sanitize_text_field($product->get_meta('_license_manager_update_download_id', true));
		$download = $download_id ? $product->get_file($download_id) : false;

		if (
			!$this->is_valid_version($latest_version)
			|| !$this->is_valid_version($installed_version)
			|| !$download
			|| !$download->get_enabled()
			|| !$this->is_zip_download($download)
		) {
			return new \WP_Error(
				'update_not_configured',
				__('Set a valid plugin version and downloadable ZIP on the WooCommerce product.', 'license-manager'),
				array('status' => 404)
			);
		}

		if (!$this->licenses->has_activation($license->id, $site_url)) {
			return new \WP_Error(
				'license_site_not_activated',
				__('Activate this license on the site before checking for updates.', 'license-manager'),
				array('status' => 403)
			);
		}

		$update_available = version_compare($latest_version, $installed_version, '>');
		$response = array(
			'update_available' => $update_available,
			'slug' => $plugin_slug,
			'name' => $product->get_name(),
			'version' => $latest_version,
			'url' => $product->get_permalink(),
		);

		if ($update_available) {
			$response['package'] = $this->get_update_package_url(
				$license,
				$product,
				$download_id,
				$site_url
			);
		}

		return rest_ensure_response($response);
	}

	public function download_update_package($request)
	{
		if (!function_exists('wc_get_product') || !class_exists('\WC_Download_Handler')) {
			return new \WP_Error(
				'woocommerce_unavailable',
				__('WooCommerce must be active to download software updates.', 'license-manager'),
				array('status' => 503)
			);
		}

		$token = $request->get_param('token');
		$signature = $request->get_param('signature');
		$payload = $this->verify_package_token($token, $signature);

		if (is_wp_error($payload)) {
			return $payload;
		}

		$license = $this->licenses->get_by_id($payload['license_id']);
		if (
			!$license
			|| (int) $license->product_id !== $payload['product_id']
			|| !$this->is_license_active($license)
			|| !$this->licenses->has_activation($license->id, $payload['site_url'])
		) {
			return new \WP_Error(
				'license_inactive',
				__('This license is not authorized to download updates.', 'license-manager'),
				array('status' => 403)
			);
		}

		$product = wc_get_product($payload['product_id']);
		if (!$product || !$this->is_product_licensed($product)) {
			return new \WP_Error(
				'product_not_licensed',
				__('This product is not configured for software updates.', 'license-manager'),
				array('status' => 404)
			);
		}

		$plugin_slug = $product->get_meta('_license_manager_plugin_slug', true) ?: $product->get_slug();
		$download_id = sanitize_text_field($product->get_meta('_license_manager_update_download_id', true));
		if (
			$plugin_slug !== $payload['plugin_slug']
			|| $download_id !== $payload['download_id']
		) {
			return new \WP_Error(
				'update_package_changed',
				__('The update package has changed. Check for updates again.', 'license-manager'),
				array('status' => 403)
			);
		}

		$download = $product->get_file($download_id);
		if (!$download || !$download->get_enabled() || !$this->is_zip_download($download)) {
			return new \WP_Error(
				'update_package_missing',
				__('The update ZIP is no longer available.', 'license-manager'),
				array('status' => 404)
			);
		}

		$file_path = $product->get_file_download_path($download_id);
		if (!$file_path || !class_exists('\WC_Download_Handler')) {
			return new \WP_Error(
				'update_download_failed',
				__('WooCommerce could not serve the update ZIP.', 'license-manager'),
				array('status' => 500)
			);
		}

		$filename = sanitize_file_name($download->get_name());
		if (!$filename || 'zip' !== strtolower(pathinfo($filename, PATHINFO_EXTENSION))) {
			$filename = 'plugin-update.zip';
		}

		add_filter('option_woocommerce_downloads_redirect_fallback_allowed', '__return_false');
		\WC_Download_Handler::download_file_force($file_path, $filename);

		return new \WP_Error(
			'update_download_failed',
			__('WooCommerce could not serve the update ZIP.', 'license-manager'),
			array('status' => 500)
		);
	}

	private function get_update_package_url($license, $product, $download_id, $site_url)
	{
		$payload = array(
			'license_id' => (int) $license->id,
			'product_id' => (int) $product->get_id(),
			'plugin_slug' => $product->get_meta('_license_manager_plugin_slug', true) ?: $product->get_slug(),
			'download_id' => $download_id,
			'site_url' => $site_url,
		);
		$token = rtrim(strtr(base64_encode(wp_json_encode($payload)), '+/', '-_'), '=');
		$signature = hash_hmac('sha256', $token, wp_salt('auth'));

		return add_query_arg(
			array(
				'token' => $token,
				'signature' => $signature,
			),
			rest_url('license-manager/v1/update-package')
		);
	}

	private function verify_package_token($token, $signature)
	{
		if (
			!is_string($token)
			|| strlen($token) > 2048
			|| !preg_match('/^[A-Za-z0-9_-]+$/', $token)
			|| !is_string($signature)
			|| !preg_match('/^[a-f0-9]{64}$/i', $signature)
		) {
			return new \WP_Error(
				'invalid_package_link',
				__('This update link is invalid.', 'license-manager'),
				array('status' => 403)
			);
		}

		$expected_signature = hash_hmac('sha256', $token, wp_salt('auth'));
		if (!hash_equals($expected_signature, strtolower($signature))) {
			return new \WP_Error(
				'invalid_package_link',
				__('This update link is invalid.', 'license-manager'),
				array('status' => 403)
			);
		}

		$encoded_payload = strtr($token, '-_', '+/');
		$encoded_payload .= str_repeat('=', (4 - strlen($encoded_payload) % 4) % 4);
		$payload_json = base64_decode($encoded_payload, true);
		$payload = $payload_json ? json_decode($payload_json, true) : null;

		if (
			!is_array($payload)
			|| empty($payload['license_id'])
			|| empty($payload['product_id'])
			|| empty($payload['plugin_slug'])
			|| empty($payload['download_id'])
			|| empty($payload['site_url'])
			|| absint($payload['license_id']) !== (int) $payload['license_id']
			|| absint($payload['product_id']) !== (int) $payload['product_id']
			|| strlen($payload['site_url']) > 255
		) {
			return new \WP_Error(
				'invalid_package_link',
				__('This update link is invalid.', 'license-manager'),
				array('status' => 403)
			);
		}

		return array(
			'license_id' => absint($payload['license_id']),
			'product_id' => absint($payload['product_id']),
			'plugin_slug' => sanitize_title($payload['plugin_slug']),
			'download_id' => sanitize_text_field($payload['download_id']),
			'site_url' => sanitize_text_field($payload['site_url']),
		);
	}

	private function is_product_licensed($product)
	{
		return 'yes' === $product->get_meta('_license_manager_license_enabled', true)
			|| 'yes' === $product->get_meta('_lm_license_enabled', true);
	}

	private function is_zip_download($download)
	{
		$file_path = wp_parse_url($download->get_file(), PHP_URL_PATH);

		return 'zip' === strtolower(pathinfo($file_path, PATHINFO_EXTENSION));
	}

	private function is_valid_version($version)
	{
		return is_string($version)
			&& (bool) preg_match('/^\d+(?:\.\d+)*(?:[-+][a-zA-Z0-9.-]+)?$/', $version);
	}

	private function find_license($request)
	{
		$key = strtoupper(preg_replace('/[^A-Z0-9-]/', '', sanitize_text_field($request->get_param('license_key'))));
		$license = $this->licenses->get_by_key($key);

		if (!$license) {
			return new \WP_Error(
				'invalid_license',
				__('The license key was not found.', 'license-manager'),
				array('status' => 404)
			);
		}

		return $license;
	}

	private function normalize_site_url($url)
	{
		$parts = wp_parse_url(esc_url_raw($url));
		if (empty($parts['host'])) {
			return new \WP_Error(
				'invalid_site_url',
				__('Enter a valid site URL.', 'license-manager'),
				array('status' => 400)
			);
		}

		$host = strtolower(rtrim($parts['host'], '.'));
		$port = isset($parts['port']) ? ':' . absint($parts['port']) : '';
		$path = isset($parts['path']) ? untrailingslashit($parts['path']) : '';
		$site_url = $host . $port . $path;

		if (strlen($site_url) > 255) {
			return new \WP_Error(
				'invalid_site_url',
				__('The site URL is too long.', 'license-manager'),
				array('status' => 400)
			);
		}

		return $site_url;
	}

	private function is_license_active($license)
	{
		if ('active' !== $license->status) {
			return false;
		}

		return empty($license->expires_at) || strtotime($license->expires_at . ' UTC') >= time();
	}
}
