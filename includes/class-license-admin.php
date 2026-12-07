<?php

namespace License_Manager;

defined('ABSPATH') || exit;

class License_Admin
{
	protected $licenses;
	protected $page_slug = 'license-manager';
	protected $per_page = 20;

	public function __construct()
	{
		$this->licenses = new License_Repository();
		add_action('admin_menu', array($this, 'register_menu'));
		add_action('admin_post_license_manager_update_license', array($this, 'update_license_status'));
	}

	public function register_menu()
	{
		add_menu_page(
			__('License Manager', 'license-manager'),
			__('Licenses', 'license-manager'),
			$this->get_capability(),
			$this->page_slug,
			array($this, 'render_page'),
			'dashicons-admin-network',
			56
		);
	}

	public function render_page()
	{
		if (!current_user_can($this->get_capability())) {
			return;
		}

		$page = isset($_GET['paged']) ? max(1, absint($_GET['paged'])) : 1;
		$licenses = $this->licenses->get_licenses($this->per_page, ($page - 1) * $this->per_page);
		$total = $this->licenses->count_licenses();
		?>
		<div class="wrap">
			<h1><?php esc_html_e('License Manager', 'license-manager'); ?></h1>
			<?php if (isset($_GET['updated'])) : ?>
				<div class="notice notice-success is-dismissible">
					<p><?php esc_html_e('License status updated.', 'license-manager'); ?></p>
				</div>
			<?php endif; ?>
			<?php if (!class_exists('WooCommerce')) : ?>
				<div class="notice notice-warning">
					<p>
						<?php
						esc_html_e(
							'Install and activate WooCommerce to issue licenses from product purchases.',
							'license-manager'
						);
						?>
					</p>
				</div>
			<?php endif; ?>
			<p>
				<?php
				esc_html_e(
					'Paid orders for licensed products generate keys. Customers can find them in their order details and emails.',
					'license-manager'
				);
				?>
			</p>
			<div class="card">
				<h2><?php esc_html_e('Get started', 'license-manager'); ?></h2>
				<ol>
					<li>
						<?php
						esc_html_e(
							'Edit a WooCommerce product and enable "License this product".',
							'license-manager'
						);
						?>
					</li>
					<li>
						<?php
						esc_html_e(
							'Choose how many sites each license can activate, then save the product.',
							'license-manager'
						);
						?>
					</li>
					<li>
						<?php
						esc_html_e(
							'Add the premium plugin ZIP as a downloadable file, then set its slug and latest version.',
							'license-manager'
						);
						?>
					</li>
					<li>
						<?php
						esc_html_e(
							'Copy the updater class into your premium plugin and configure it to read the customer license key.',
							'license-manager'
						);
						?>
					</li>
				</ol>
				<p><strong><?php esc_html_e('License and update API endpoints', 'license-manager'); ?></strong></p>
				<p><code><?php echo esc_html(rest_url('license-manager/v1/activate')); ?></code><br>
					<code><?php echo esc_html(rest_url('license-manager/v1/deactivate')); ?></code><br>
					<code><?php echo esc_html(rest_url('license-manager/v1/validate')); ?></code><br>
					<code><?php echo esc_html(rest_url('license-manager/v1/update-check')); ?></code></p>
			</div>

			<h2><?php esc_html_e('Issued licenses', 'license-manager'); ?></h2>
			<table class="widefat striped">
				<thead>
					<tr>
						<th><?php esc_html_e('Product', 'license-manager'); ?></th>
						<th><?php esc_html_e('Customer', 'license-manager'); ?></th>
						<th><?php esc_html_e('Order', 'license-manager'); ?></th>
						<th><?php esc_html_e('Status', 'license-manager'); ?></th>
						<th><?php esc_html_e('Activations', 'license-manager'); ?></th>
						<th><?php esc_html_e('Issued', 'license-manager'); ?></th>
						<th><?php esc_html_e('Action', 'license-manager'); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php if (empty($licenses)) : ?>
						<tr>
							<td colspan="7">
								<?php esc_html_e('No licenses yet. Enable licensing on a product to get started.', 'license-manager'); ?>
							</td>
						</tr>
					<?php else : ?>
						<?php foreach ($licenses as $license) : ?>
							<?php
							$product = function_exists('wc_get_product') ? wc_get_product($license->product_id) : false;
							$status_label = 'active' === $license->status
								? __('Active', 'license-manager')
								: __('Revoked', 'license-manager');
							?>
							<tr>
								<td>
									<?php
									echo esc_html(
										$product
											? $product->get_name()
											: sprintf(__('Product #%d', 'license-manager'), $license->product_id)
									);
									?>
								</td>
								<td><?php echo esc_html($license->customer_email); ?></td>
								<td>
									<?php if (function_exists('wc_get_order') && wc_get_order($license->order_id)) : ?>
										<a href="<?php echo esc_url(admin_url(
											'post.php?post=' . absint($license->order_id) . '&action=edit'
										)); ?>">
											#<?php echo esc_html($license->order_id); ?>
										</a>
									<?php else : ?>
										#<?php echo esc_html($license->order_id); ?>
									<?php endif; ?>
								</td>
								<td><?php echo esc_html($status_label); ?></td>
								<td>
									<?php echo esc_html((int) $license->activation_count . ' / ' . (int) $license->activation_limit); ?>
								</td>
								<td><?php echo esc_html(mysql2date(get_option('date_format'), $license->created_at, true)); ?></td>
								<td>
									<form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
										<input type="hidden" name="action" value="license_manager_update_license">
										<input type="hidden" name="license_id" value="<?php echo esc_attr($license->id); ?>">
										<input
											type="hidden"
											name="status"
											value="<?php echo esc_attr('active' === $license->status ? 'revoked' : 'active'); ?>"
										>
										<?php wp_nonce_field('license_manager_update_license_' . $license->id); ?>
										<button class="button button-small" type="submit">
											<?php
											echo esc_html(
												'active' === $license->status
													? __('Revoke', 'license-manager')
													: __('Reactivate', 'license-manager')
											);
											?>
										</button>
									</form>
								</td>
							</tr>
						<?php endforeach; ?>
					<?php endif; ?>
				</tbody>
			</table>
			<?php
			echo wp_kses_post(paginate_links(array(
				'base' => add_query_arg('paged', '%#%'),
				'format' => '',
				'current' => $page,
				'total' => max(1, (int) ceil($total / $this->per_page)),
			)));
			?>
		</div>
		<?php
	}

	public function update_license_status()
	{
		if (!current_user_can($this->get_capability())) {
			wp_die(esc_html__('You are not allowed to manage licenses.', 'license-manager'));
		}

		$license_id = isset($_POST['license_id']) ? absint($_POST['license_id']) : 0;
		check_admin_referer('license_manager_update_license_' . $license_id);

		$status = isset($_POST['status']) ? sanitize_key(wp_unslash($_POST['status'])) : '';
		if (!$license_id || !in_array($status, array('active', 'revoked'), true)) {
			wp_die(esc_html__('The requested license update is invalid.', 'license-manager'));
		}

		if (!$this->licenses->update_status($license_id, $status)) {
			wp_die(esc_html__('The license could not be updated. Please try again.', 'license-manager'));
		}

		wp_safe_redirect(admin_url('admin.php?page=' . $this->page_slug . '&updated=1'));
		exit;
	}

	private function get_capability()
	{
		return class_exists('WooCommerce') ? 'manage_woocommerce' : 'manage_options';
	}
}
