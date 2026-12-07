=== License Manager for WooCommerce ===
Contributors: jethrolanda
Tags: woocommerce, license, licensing, software, digital
Requires at least: 5.7
Requires PHP: 7.2
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Issue and manage software licenses for WooCommerce purchases.

== Description ==

License Manager for WooCommerce issues a license key for each quantity of a licensed product in a paid order. Set the number of sites each license can activate, view and manage issued licenses in wp-admin, and connect your software to the license REST API.

WooCommerce is required to issue licenses. The plugin remains available without WooCommerce so you can review its setup instructions.

Features:

* Enable licenses individually on WooCommerce products.
* Set an activation limit for each licensed product.
* Issue unique keys when orders become processing or completed.
* Revoke licenses when orders are canceled or refunded.
* View activation counts and manage license status in wp-admin.
* Activate, deactivate, and validate keys using the REST API.
* Deliver license-protected plugin updates through the WordPress updater.
* Store license keys as hashes in the license table.

== Installation ==

1. Upload the `license-manager` folder to the `/wp-content/plugins/` directory, or install the plugin through the WordPress Plugins screen.
2. Activate WooCommerce.
3. Activate License Manager for WooCommerce from the Plugins screen.
4. Edit a WooCommerce product, check **License this product**, choose the **Allowed activations**, set the plugin slug and latest version, and select its update ZIP.
5. When an order reaches Processing or Completed, a unique key is issued for each purchased quantity.
6. Customers can find their keys in their order details and emails. Review and manage keys from **Licenses** in wp-admin.

Canceled and refunded orders have their licenses revoked automatically.

== License API ==

All endpoints accept JSON `POST` requests with these fields:

* `license_key` (required): the key issued with the WooCommerce order.
* `site_url` (required): the WordPress site URL using the license.

Endpoints:

* `POST /wp-json/license-manager/v1/activate` registers the site, unless the key is inactive or its activation limit is reached.
* `POST /wp-json/license-manager/v1/deactivate` removes that site's activation.
* `POST /wp-json/license-manager/v1/validate` checks the key and reports its status and activation count.
* `POST /wp-json/license-manager/v1/update-check` checks for a licensed plugin update.
* `GET /wp-json/license-manager/v1/update-package` serves a signed update package URL returned by the update check.

Example request:

`{"license_key":"LM-ABCD1234-EFGH5678-IJKL9012-MNOP3456","site_url":"https://example.com"}`

Activation and deactivation are idempotent for a given key and site. Send API requests over HTTPS. A license key is a secret; do not expose it on public pages or in logs or source code.

== Automatic plugin updates ==

To configure updates for a product:

1. In the WooCommerce product's **General** settings, add the plugin ZIP under **Downloadable files**. Use a ZIP file whose top-level directory matches the plugin slug.
2. Enable **License this product**, set **Plugin slug** to the directory slug used by the premium plugin, enter its latest version, and select the ZIP as **Plugin update ZIP**.
3. Copy `includes/class-license-manager-updater.php` into the premium plugin.
4. Load the updater from the premium plugin's main file. The license key callback should return the key saved by that plugin's license settings:

    require_once __DIR__ . '/includes/class-license-manager-updater.php';

    $updater = new \License_Manager\Client\Updater(
        array(
            'api_url' => 'https://store.example.com/wp-json/license-manager/v1/',
            'plugin_file' => plugin_basename( __FILE__ ),
            'plugin_name' => 'My Premium Plugin',
            'plugin_slug' => 'my-premium-plugin',
            'version' => MY_PREMIUM_PLUGIN_VERSION,
            'license_key_callback' => function() {
                return get_option( 'my_premium_plugin_license_key', '' );
            },
        )
    );

Call `$updater->activate_license()` after the customer saves a key. Check its return value with `is_wp_error()` and show the error to the customer if activation fails. Call `$updater->deactivate_license()` before the customer removes or replaces an active key. Only an activated site can receive updates, and normal license activation limits apply.

The configured slug must match the WooCommerce product's **Plugin slug**. Update package links are signed and are rejected if the license is revoked, expired, or deactivated. Use HTTPS for the store and the premium plugin's saved license key; do not hardcode the key.

== Frequently Asked Questions ==

= How do I issue license keys? =

Edit a WooCommerce product, enable **License this product**, and save. Keys are issued when an order for that product becomes processing or completed.

= How many sites can use a key? =

Set **Allowed activations** on the product. Each key issued for that product uses the configured limit.

= Where can I manage licenses? =

Open **Licenses** in wp-admin to review activation counts and revoke or reactivate keys.

== Changelog ==

= 1.0.0 =
* Initial release.
