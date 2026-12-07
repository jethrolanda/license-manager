<?php
/**
 * Plugin Name: License Manager for WooCommerce
 * Description: Issue and manage software licenses for WooCommerce purchases.
 * Version: 1.0.0
 * Author: Jethrolanda
 * Author URI: https://jethrolanda.com/
 * Text Domain: license-manager
 * Requires at least: 5.7
 * Requires PHP: 7.2
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 */

defined( 'ABSPATH' ) || exit;

define( 'LICENSE_MANAGER_VERSION', '1.0.0' );
define( 'LICENSE_MANAGER_FILE', __FILE__ );
define( 'LICENSE_MANAGER_PATH', plugin_dir_path( __FILE__ ) );

require_once LICENSE_MANAGER_PATH . 'includes/class-license-repository.php';
require_once LICENSE_MANAGER_PATH . 'includes/class-woocommerce.php';
require_once LICENSE_MANAGER_PATH . 'includes/class-license-rest.php';
require_once LICENSE_MANAGER_PATH . 'includes/class-license-admin.php';
require_once LICENSE_MANAGER_PATH . 'includes/class-plugin.php';

register_activation_hook( LICENSE_MANAGER_FILE, array( 'License_Manager\\License_Repository', 'install' ) );

new License_Manager\Plugin();
