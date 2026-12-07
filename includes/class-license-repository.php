<?php

namespace License_Manager;

defined('ABSPATH') || exit;

class License_Repository
{
	protected $licenses_table;
	protected $activations_table;

	public function __construct()
	{
		global $wpdb;

		$this->licenses_table = $wpdb->prefix . 'lm_licenses';
		$this->activations_table = $wpdb->prefix . 'lm_activations';
	}

	public static function install()
	{
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$charset_collate = $wpdb->get_charset_collate();
		$licenses_table = $wpdb->prefix . 'lm_licenses';
		$activations_table = $wpdb->prefix . 'lm_activations';

		$licenses_sql = "CREATE TABLE $licenses_table (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			license_hash char(64) NOT NULL,
			product_id bigint(20) unsigned NOT NULL,
			order_id bigint(20) unsigned NOT NULL,
			order_item_id bigint(20) unsigned NOT NULL,
			purchase_index smallint(5) unsigned NOT NULL DEFAULT 1,
			customer_email varchar(190) NOT NULL,
			status varchar(20) NOT NULL DEFAULT 'active',
			activation_limit smallint(5) unsigned NOT NULL DEFAULT 1,
			expires_at datetime NULL,
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY license_hash (license_hash),
			UNIQUE KEY order_item_purchase (order_item_id,purchase_index),
			KEY product_id (product_id),
			KEY order_id (order_id),
			KEY status (status)
		) ENGINE=InnoDB $charset_collate;";

		$activations_sql = "CREATE TABLE $activations_table (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			license_id bigint(20) unsigned NOT NULL,
			site_url varchar(255) NOT NULL,
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY license_site (license_id,site_url),
			KEY license_id (license_id)
		) ENGINE=InnoDB $charset_collate;";

		dbDelta($licenses_sql);
		dbDelta($activations_sql);
		update_option( 'license_manager_db_version', LICENSE_MANAGER_VERSION );
	}

	public function create_license($key, $data)
	{
		global $wpdb;

		$inserted = $wpdb->insert(
			$this->licenses_table,
			array(
				'license_hash' => hash('sha256', $key),
				'product_id' => absint($data['product_id']),
				'order_id' => absint($data['order_id']),
				'order_item_id' => absint($data['order_item_id']),
				'purchase_index' => absint($data['purchase_index']),
				'customer_email' => sanitize_email($data['customer_email']),
				'status' => 'active',
				'activation_limit' => max(1, absint($data['activation_limit'])),
				'expires_at' => null,
				'created_at' => current_time('mysql', true),
			),
			array('%s', '%d', '%d', '%d', '%d', '%s', '%s', '%d', '%s', '%s')
		);

		if (false === $inserted) {
			return new \WP_Error('license_create_failed', __('The license could not be saved.', 'license-manager'));
		}

		return (int) $wpdb->insert_id;
	}

	public function get_by_key($key)
	{
		global $wpdb;

		return $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$this->licenses_table} WHERE license_hash = %s",
				hash('sha256', $key)
			)
		);
	}

	public function get_by_id($license_id)
	{
		global $wpdb;

		return $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$this->licenses_table} WHERE id = %d",
				absint($license_id)
			)
		);
	}

	public function activate($license, $site_url)
	{
		global $wpdb;

		if (false === $wpdb->query('START TRANSACTION')) {
			return new \WP_Error(
				'activation_failed',
				__('This site could not be activated.', 'license-manager'),
				array('status' => 500)
			);
		}

		$locked_license = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$this->licenses_table} WHERE id = %d FOR UPDATE",
				$license->id
			)
		);

		if (!$locked_license || 'active' !== $locked_license->status) {
			$wpdb->query('ROLLBACK');
			return new \WP_Error(
				'license_inactive',
				__('This license is not active.', 'license-manager'),
				array('status' => 403)
			);
		}

		if ($this->has_activation($license->id, $site_url)) {
			$wpdb->query('COMMIT');
			return true;
		}

		$count = $this->count_activations($license->id);
		if ($count >= (int) $locked_license->activation_limit) {
			$wpdb->query('ROLLBACK');
			return new \WP_Error(
				'activation_limit_reached',
				__('The activation limit for this license has been reached.', 'license-manager'),
				array('status' => 403)
			);
		}

		$inserted = $wpdb->insert(
			$this->activations_table,
			array(
				'license_id' => (int) $license->id,
				'site_url' => $site_url,
				'created_at' => current_time('mysql', true),
			),
			array('%d', '%s', '%s')
		);

		if (false === $inserted) {
			$wpdb->query('ROLLBACK');
			return new \WP_Error(
				'activation_failed',
				__('This site could not be activated.', 'license-manager'),
				array('status' => 500)
			);
		}

		$wpdb->query('COMMIT');
		return true;
	}

	public function has_activation($license_id, $site_url)
	{
		global $wpdb;

		return (bool) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT id FROM {$this->activations_table} WHERE license_id = %d AND site_url = %s",
				$license_id,
				$site_url
			)
		);
	}

	public function count_activations($license_id)
	{
		global $wpdb;

		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$this->activations_table} WHERE license_id = %d",
				$license_id
			)
		);
	}

	public function deactivate($license_id, $site_url)
	{
		global $wpdb;

		return false !== $wpdb->delete(
			$this->activations_table,
			array('license_id' => (int) $license_id, 'site_url' => $site_url),
			array('%d', '%s')
		);
	}

	public function update_status($license_id, $status)
	{
		global $wpdb;

		return false !== $wpdb->update(
			$this->licenses_table,
			array('status' => $status),
			array('id' => absint($license_id)),
			array('%s'),
			array('%d')
		);
	}

	public function update_order_licenses_status($order_id, $status)
	{
		global $wpdb;

		return false !== $wpdb->update(
			$this->licenses_table,
			array('status' => $status),
			array('order_id' => absint($order_id)),
			array('%s'),
			array('%d')
		);
	}

	public function get_licenses($limit, $offset)
	{
		global $wpdb;

		return $wpdb->get_results(
			$wpdb->prepare(
				"SELECT licenses.*, COUNT(activations.id) AS activation_count
				FROM {$this->licenses_table} AS licenses
				LEFT JOIN {$this->activations_table} AS activations ON activations.license_id = licenses.id
				GROUP BY licenses.id
				ORDER BY licenses.created_at DESC
				LIMIT %d OFFSET %d",
				$limit,
				$offset
			)
		);
	}

	public function count_licenses()
	{
		global $wpdb;

		return (int) $wpdb->get_var("SELECT COUNT(*) FROM {$this->licenses_table}");
	}
}
