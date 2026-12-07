<?php

namespace License_Manager;

defined('ABSPATH') || exit;

class Plugin
{
	public function __construct()
	{
		if (get_option( 'license_manager_db_version' ) !== LICENSE_MANAGER_VERSION) {
			License_Repository::install();
		}

		new WooCommerce();
		new License_Rest();
		new License_Admin();
	}
}
