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
