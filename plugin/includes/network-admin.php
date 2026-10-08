<?php
/**
 * Network administration for the Penn OneTrust plugin.
 *
 * @package PennOnetrust
 */

namespace PennOnetrust\NetworkAdmin;

defined('ABSPATH') || exit;

use function PennOnetrust\{default_network_footer_compliance_items, default_options, footer_compliance_menu_id, footer_compliance_menu_items_snapshot, for_each_network_site, network_activity_log, network_activity_options, network_activity_retention_policies, network_activity_setting_changes, network_footer_compliance_items, network_managed_option_keys, network_options, purge_page_cache, sanitize_network_footer_compliance_items, synchronize_footer_compliance_menu};

const CAPABILITY = 'manage_network_options';
const ROLLUP_CACHE_KEY = 'penn_onetrust_network_rollup';

add_action('network_admin_menu', function (): void {
	add_menu_page(
		__('Penn OneTrust Implementation & Remediation - General Settings', 'penn-onetrust'),
		__('Penn OneTrust', 'penn-onetrust'),
		CAPABILITY,
		'penn-onetrust-network',
		__NAMESPACE__ . '\render_settings_page',
		'dashicons-shield',
		80
	);
	add_submenu_page(
		'penn-onetrust-network',
		__('Penn OneTrust Implementation & Remediation - General Settings', 'penn-onetrust'),
		__('General Settings', 'penn-onetrust'),
		CAPABILITY,
		'penn-onetrust-network',
		__NAMESPACE__ . '\\render_settings_page'
	);
	add_submenu_page(
		'penn-onetrust-network',
		__('Penn OneTrust Implementation & Remediation - Site Injections', 'penn-onetrust'),
		__('Site Injections', 'penn-onetrust'),
		CAPABILITY,
		'penn-onetrust-network-site-injections',
		__NAMESPACE__ . '\\render_site_injections_page'
	);
	$networkAuditHook = add_submenu_page(
		'penn-onetrust-network',
		__('Penn OneTrust Implementation & Remediation - Site Audit Log', 'penn-onetrust'),
		__('Site Audit Log', 'penn-onetrust'),
		CAPABILITY,
		'penn-onetrust-network-audit',
		__NAMESPACE__ . '\\render_audit_page'
	);
	add_action('load-' . $networkAuditHook, static function (): void {
		add_screen_option('per_page', [
			'label' => __('Sites per page', 'penn-onetrust'),
			'default' => 20,
			'option' => 'penn_onetrust_network_audit_per_page',
		]);
	});
	if (is_super_admin()) {
		$networkActivityHook = add_submenu_page(
			'penn-onetrust-network',
			__('Penn OneTrust Implementation & Remediation - Activity Log', 'penn-onetrust'),
			__('Activity Log', 'penn-onetrust'),
			CAPABILITY,
			'penn-onetrust-network-activity',
			__NAMESPACE__ . '\\render_activity_page'
		);
		add_action('load-' . $networkActivityHook, static function (): void {
			add_screen_option('per_page', [
				'label' => __('Activity entries per page', 'penn-onetrust'),
				'default' => 25,
				'option' => 'penn_onetrust_network_activity_per_page',
			]);
		});
		$networkRetentionHook = add_submenu_page(
			'penn-onetrust-network',
			__('Penn OneTrust Implementation & Remediation - Log Retention Policies', 'penn-onetrust'),
			__('Log Retention Policies', 'penn-onetrust'),
			CAPABILITY,
			'penn-onetrust-network-retention',
			__NAMESPACE__ . '\\render_retention_page'
		);
		add_action('load-' . $networkRetentionHook, static function (): void {
			add_screen_option('per_page', [
				'label' => __('Policies per page', 'penn-onetrust'),
				'default' => 20,
				'option' => 'penn_onetrust_network_retention_per_page',
			]);
		});
		add_submenu_page(
			'penn-onetrust-network',
			__('Penn OneTrust Implementation & Remediation - Footer Compliance Menu', 'penn-onetrust'),
			__('Footer Compliance Menu', 'penn-onetrust'),
			CAPABILITY,
			'penn-onetrust-network-footer-menu',
			__NAMESPACE__ . '\\render_footer_menu_page'
		);
	}
});

foreach (['save_settings', 'save_site_injections', 'refresh_rollup', 'scan', 'apply', 'save_retention_policy', 'set_retention_policy', 'delete_retention_policies', 'export_activity', 'bulk_activity', 'save_footer_menu', 'reset_footer_menu'] as $action) {
	add_action('network_admin_edit_penn_onetrust_network_' . $action, __NAMESPACE__ . '\\handle_' . $action);
}
add_action('network_admin_edit_penn_onetrust_network_bulk_action', __NAMESPACE__ . '\\handle_bulk_action');
add_action('network_admin_edit_penn_onetrust_network_site_action', __NAMESPACE__ . '\\handle_site_action');
add_filter('set-screen-option', static function ($status, string $option, $value) {
	if (in_array($option, ['penn_onetrust_network_audit_per_page', 'penn_onetrust_network_activity_per_page', 'penn_onetrust_network_retention_per_page'], TRUE)) {
		return max(1, min(999, (int) $value));
	}
	return $status;
}, 10, 3);

function guard(string $action): void {
	if (!current_user_can(CAPABILITY)) {
		wp_die(__('You are not allowed to do that.', 'penn-onetrust'));
	}
	check_admin_referer('penn_onetrust_network_' . $action);
}

function settings_url(array $args = []): string {
	return add_query_arg($args, network_admin_url('admin.php?page=penn-onetrust-network'));
}

function site_injections_url(array $args = []): string {
	return add_query_arg($args, network_admin_url('admin.php?page=penn-onetrust-network-site-injections'));
}

function audit_url(array $args = []): string {
	return add_query_arg($args, network_admin_url('admin.php?page=penn-onetrust-network-audit'));
}

function activity_url(array $args = []): string {
	return add_query_arg($args, network_admin_url('admin.php?page=penn-onetrust-network-activity'));
}

function retention_url(array $args = []): string {
	return add_query_arg($args, network_admin_url('admin.php?page=penn-onetrust-network-retention'));
}

function footer_menu_url(array $args = []): string {
	return add_query_arg($args, network_admin_url('admin.php?page=penn-onetrust-network-footer-menu'));
}

function activity_guard(string $action): void {
	if (!current_user_can(CAPABILITY) || !is_super_admin()) {
		wp_die(__('Only super administrators may access the network activity log.', 'penn-onetrust'));
	}
	check_admin_referer('penn_onetrust_network_' . $action);
}

function activity_access(): void {
	if (!current_user_can(CAPABILITY) || !is_super_admin()) {
		wp_die(__('Only super administrators may access the network activity log.', 'penn-onetrust'));
	}
}

function network_setting_fields(): array {
	return [
		'domain_script' => ['label' => __('Default domain script ID', 'penn-onetrust'), 'type' => 'text'],
		'script_injection' => ['label' => __('Default injection', 'penn-onetrust'), 'type' => 'radio', 'choices' => ['plugin' => __('Inject with this plugin', 'penn-onetrust'), 'manual' => __('Manual theme injection', 'penn-onetrust')]],
		'skip_admin' => ['label' => __('Skip on admin screens', 'penn-onetrust'), 'type' => 'checkbox', 'choices' => ['1' => __('Do not inject on wp-admin requests', 'penn-onetrust')]],
		'mode' => ['label' => __('Default remediation mode', 'penn-onetrust'), 'type' => 'radio', 'choices' => ['report_only' => __('Manual Fix', 'penn-onetrust'), 'auto_fix' => __('Auto-fix', 'penn-onetrust')]],
		'vimeo_dnt_value' => ['label' => __('Default Vimeo DNT value', 'penn-onetrust'), 'type' => 'select', 'choices' => ['1' => 'dnt=1', 'true' => 'dnt=true']],
		'render_filter' => ['label' => __('Render-time remediation', 'penn-onetrust'), 'type' => 'checkbox', 'choices' => ['1' => __('Rewrite content as it renders in auto-fix mode', 'penn-onetrust')]],
		'cookie_button_label' => ['label' => __('Default shortcode button label', 'penn-onetrust'), 'type' => 'text'],
		'log_retention_days' => ['label' => __('Site audit log retention (days)', 'penn-onetrust'), 'type' => 'number', 'description' => __('Controls the rollback log stored on each site. Configure the network-wide Activity Log on the Log Retention Policies page.', 'penn-onetrust')],
	];
}

function render_default_control(string $key, array $field, $value): void {
	$name = 'penn_onetrust_network[defaults][' . $key . ']';
	if ($field['type'] === 'text') {
		printf('<input type="text" class="regular-text" name="%s" value="%s">', esc_attr($name), esc_attr((string) $value));
		return;
	}
	if ($field['type'] === 'number') {
		printf('<input type="number" min="0" max="3650" name="%s" value="%s">', esc_attr($name), esc_attr((string) $value));
		if (!empty($field['description'])) {
			printf('<p class="description">%s</p>', esc_html($field['description']));
		}
		return;
	}
	if ($field['type'] === 'select') {
		printf('<select name="%s">', esc_attr($name));
		foreach ($field['choices'] as $choice => $label) {
			printf('<option value="%s" %s>%s</option>', esc_attr($choice), selected((string) $value, $choice, FALSE), esc_html($label));
		}
		echo '</select>';
		return;
	}
	foreach ($field['choices'] as $choice => $label) {
		if ($field['type'] === 'checkbox') {
			printf('<label><input type="checkbox" name="%s" value="1" %s> %s</label>', esc_attr($name), checked((bool) $value, TRUE, FALSE), esc_html($label));
		}
		else {
			printf('<label><input type="radio" name="%s" value="%s" %s> %s</label><br>', esc_attr($name), esc_attr($choice), checked((string) $value, $choice, FALSE), esc_html($label));
		}
	}
}

function render_settings_page(): void {
	$network = network_options();
	$defaults = wp_parse_args($network['defaults'], default_options());
	echo '<div class="wrap penn-onetrust-network-settings"><h1>' . esc_html__('Penn OneTrust Implementation & Remediation - General Settings', 'penn-onetrust') . '</h1>';
	echo '<p>' . esc_html__('These values are defaults for all sites. Lock a setting to enforce its network value and prevent site-level overrides. Page and post exclusions remain local to each site. Manage network footer links and operational Activity Log retention from their dedicated Penn OneTrust pages.', 'penn-onetrust') . '</p>';
	if (!empty($_GET['updated'])) {
		echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__('Network settings saved.', 'penn-onetrust') . '</p></div>';
	}
	echo '<form method="post" action="' . esc_url(network_admin_url('edit.php?action=penn_onetrust_network_save_settings')) . '">';
	wp_nonce_field('penn_onetrust_network_save_settings');
	echo '<table class="form-table"><thead><tr><th>' . esc_html__('Setting', 'penn-onetrust') . '</th><th>' . esc_html__('Network default', 'penn-onetrust') . '</th><th>' . esc_html__('Enforce', 'penn-onetrust') . '</th></tr></thead><tbody>';
	foreach (network_setting_fields() as $key => $field) {
		echo '<tr><th scope="row">' . esc_html($field['label']) . '</th><td>';
		render_default_control($key, $field, $defaults[$key]);
		echo '</td><td><label class="penn-onetrust-network-lock"><input type="checkbox" name="penn_onetrust_network[locked][' . esc_attr($key) . ']" value="1" ' . checked(!empty($network['locked'][$key]), TRUE, FALSE) . '><span class="penn-onetrust-network-lock__track" aria-hidden="true"><span class="penn-onetrust-network-lock__thumb"></span></span><span>' . esc_html__('Lock network-wide', 'penn-onetrust') . '</span></label></td></tr>';
	}
	echo '</tbody></table>';
	submit_button(__('Save network settings', 'penn-onetrust'));
	echo '</form></div>';
}

function site_injection_rows(): array {
	$rows = [];
	for_each_network_site(static function (int $siteId) use (&$rows): void {
		$site = get_site($siteId);
		$rows[] = [
			'id' => $siteId,
			'name' => (string) get_option('blogname'),
			'url' => get_home_url($siteId, '/'),
			'banner_enabled' => \PennOnetrust\banner_injection_enabled(),
			'footer_menu_enabled' => \PennOnetrust\footer_menu_injection_enabled(),
			'dashboard_url' => get_admin_url($siteId),
			'fallback_name' => $site ? $site->domain . $site->path : sprintf(__('Site #%d', 'penn-onetrust'), $siteId),
		];
	});
	return $rows;
}

function render_site_injections_page(): void {
	if (!current_user_can(CAPABILITY)) {
		wp_die(__('You are not allowed to manage site injections.', 'penn-onetrust'));
	}
	$rows = site_injection_rows();
	echo '<div class="wrap penn-onetrust-network-site-injections"><h1>' . esc_html__('Site Injections', 'penn-onetrust') . '</h1>';
	echo '<p>' . esc_html__('Enable the OneTrust consent banner and managed footer compliance menu independently for each site. These controls stay site-specific and are not affected by network default locks.', 'penn-onetrust') . '</p>';
	echo '<details id="footer-menu-instructions" class="notice notice-info inline"><summary><strong>' . esc_html__('Instructions: make footer links visible', 'penn-onetrust') . '</strong></summary><div>';
	echo '<h3>' . esc_html__('1. Enable and synchronize the site', 'penn-onetrust') . '</h3>';
	echo '<p>' . esc_html__('Turn on Footer compliance menu for the site below, then save. This creates or updates that site’s managed Penn Footer Compliance menu using the links configured in Network Admin → Penn OneTrust → Footer Compliance Menu. It does not overwrite unrelated site menu items.', 'penn-onetrust') . '</p>';
	echo '<p>' . esc_html__('The toggle controls whether this site receives managed footer-menu updates. It does not insert markup into every theme footer automatically.', 'penn-onetrust') . '</p>';
	echo '<h3>' . esc_html__('2. Choose how the theme displays it', 'penn-onetrust') . '</h3>';
	echo '<p><strong>' . esc_html__('Classic themes:', 'penn-onetrust') . '</strong> ' . esc_html__('The plugin assigns the managed menu to an available footer navigation location. Confirm that the active theme renders that location in its footer. Use Appearance → Menus → Manage Locations to review the assignment when needed.', 'penn-onetrust') . '</p>';
	echo '<p><strong>' . esc_html__('Block themes:', 'penn-onetrust') . '</strong> ' . esc_html__('Open the site dashboard, then Appearance → Editor → Templates → Footer. Add the Penn Footer Compliance block where the links should appear, then save the template. The block renders the current managed menu for the site.', 'penn-onetrust') . '</p>';
	echo '<p><strong>' . esc_html__('Custom footers:', 'penn-onetrust') . '</strong> ' . esc_html__('Add the Penn Footer Compliance block to the template, pattern, or widget area that renders the footer. The [penn_onetrust_cookie_settings] shortcode only creates the Manage Cookies button; it does not render the complete link menu.', 'penn-onetrust') . '</p>';
	echo '<h3>' . esc_html__('3. Maintain the shared links', 'penn-onetrust') . '</h3>';
	echo '<p>' . esc_html__('Manage the network source of truth in Network Admin → Penn OneTrust → Footer Compliance Menu. Saving or re-syncing there applies managed-link changes only to sites with Footer compliance menu enabled. Site-local, non-managed menu links remain untouched.', 'penn-onetrust') . '</p>';
	echo '<h3>' . esc_html__('If the links still do not appear', 'penn-onetrust') . '</h3>';
	echo '<p>' . esc_html__('Verify that the site toggle is on and saved, then confirm that the theme’s footer template actually contains either its assigned navigation location or the Penn Footer Compliance block. Clear any page cache after changing a template or menu.', 'penn-onetrust') . '</p></div></details>';
	if (isset($_GET['updated'])) {
		printf('<div class="notice notice-success is-dismissible"><p>%s</p></div>', esc_html(sprintf(_n('Updated injections for %d site.', 'Updated injections for %d sites.', (int) $_GET['updated'], 'penn-onetrust'), (int) $_GET['updated'])));
	}
	echo '<form method="post" action="' . esc_url(network_admin_url('edit.php?action=penn_onetrust_network_save_site_injections')) . '">';
	wp_nonce_field('penn_onetrust_network_save_site_injections');
	echo '<table class="wp-list-table widefat fixed striped table-view-list"><thead><tr><th scope="col">' . esc_html__('Site', 'penn-onetrust') . '</th><th scope="col">' . esc_html__('URL', 'penn-onetrust') . '</th><th scope="col">' . esc_html__('OneTrust banner', 'penn-onetrust') . '</th><th scope="col">' . esc_html__('Footer compliance menu', 'penn-onetrust') . '</th></tr></thead><tbody>';
	foreach ($rows as $row) {
		$name = $row['name'] !== '' ? $row['name'] : $row['fallback_name'];
		$input = 'penn_onetrust_site_injections[' . (int) $row['id'] . ']';
		echo '<tr><td class="column-primary"><strong><a href="' . esc_url($row['dashboard_url']) . '">' . esc_html($name) . '</a></strong></td>';
		echo '<td><a href="' . esc_url($row['url']) . '">' . esc_html($row['url']) . '</a></td>';
		echo '<td><label class="penn-onetrust-network-lock"><input type="checkbox" role="switch" aria-label="' . esc_attr(sprintf(__('Enable the OneTrust banner for %s', 'penn-onetrust'), $name)) . '" name="' . esc_attr($input . '[banner_injection_enabled]') . '" value="1" ' . checked($row['banner_enabled'], TRUE, FALSE) . '><span class="penn-onetrust-network-lock__track" aria-hidden="true"><span class="penn-onetrust-network-lock__thumb"></span></span><span class="screen-reader-text">' . esc_html__('Enable OneTrust banner', 'penn-onetrust') . '</span></label></td>';
		echo '<td><label class="penn-onetrust-network-lock"><input type="checkbox" role="switch" aria-label="' . esc_attr(sprintf(__('Enable the footer compliance menu for %s', 'penn-onetrust'), $name)) . '" name="' . esc_attr($input . '[footer_menu_injection_enabled]') . '" value="1" ' . checked($row['footer_menu_enabled'], TRUE, FALSE) . '><span class="penn-onetrust-network-lock__track" aria-hidden="true"><span class="penn-onetrust-network-lock__thumb"></span></span><span class="screen-reader-text">' . esc_html__('Enable footer compliance menu', 'penn-onetrust') . '</span></label></td></tr>';
	}
	echo '</tbody></table>';
	submit_button(__('Save site injection settings', 'penn-onetrust'));
	echo '</form></div>';
}

function handle_save_site_injections(): void {
	guard('save_site_injections');
	$incoming = (array) wp_unslash($_POST['penn_onetrust_site_injections'] ?? []);
	$updatedSiteCount = 0;
	$changes = [];
	for_each_network_site(static function (int $siteId) use ($incoming, &$updatedSiteCount, &$changes): void {
		$siteOptions = \PennOnetrust\site_options();
		$before = [
			'banner_injection_enabled' => \PennOnetrust\banner_injection_enabled(),
			'footer_menu_injection_enabled' => \PennOnetrust\footer_menu_injection_enabled(),
		];
		$values = (array) ($incoming[$siteId] ?? []);
		$after = [
			'banner_injection_enabled' => !empty($values['banner_injection_enabled']),
			'footer_menu_injection_enabled' => !empty($values['footer_menu_injection_enabled']),
		];
		if ($before === $after) {
			return;
		}
		update_option('penn_onetrust', array_merge($siteOptions, $after), FALSE);
		if ($after['footer_menu_injection_enabled'] && !$before['footer_menu_injection_enabled']) {
			synchronize_footer_compliance_menu(network_footer_compliance_items());
		}
		purge_page_cache();
		$updatedSiteCount++;
		$changes[$siteId] = ['from' => $before, 'to' => $after];
	});
	if ($changes !== []) {
		network_activity_log('site_injections_changed', __('Updated per-site OneTrust injection settings.', 'penn-onetrust'), ['site_id' => 0, 'sites' => $changes]);
	}
	delete_site_transient(ROLLUP_CACHE_KEY);
	wp_safe_redirect(site_injections_url(['updated' => $updatedSiteCount]));
	exit;
}

function handle_save_settings(): void {
	guard('save_settings');
	$before = network_options();
	$incoming = wp_unslash($_POST['penn_onetrust_network'] ?? []);
	$values = (array) ($incoming['defaults'] ?? []);
	$locked = (array) ($incoming['locked'] ?? []);
	$defaults = default_options();
	$clean = [
		'domain_script' => trim(sanitize_text_field($values['domain_script'] ?? $defaults['domain_script'])),
		'script_injection' => in_array($values['script_injection'] ?? '', ['plugin', 'manual'], TRUE) ? $values['script_injection'] : $defaults['script_injection'],
		'mode' => in_array($values['mode'] ?? '', ['report_only', 'auto_fix'], TRUE) ? $values['mode'] : $defaults['mode'],
		'vimeo_dnt_value' => in_array($values['vimeo_dnt_value'] ?? '', ['1', 'true'], TRUE) ? $values['vimeo_dnt_value'] : $defaults['vimeo_dnt_value'],
		'skip_admin' => !empty($values['skip_admin']),
		'cookie_button_label' => sanitize_text_field($values['cookie_button_label'] ?? $defaults['cookie_button_label']),
		'render_filter' => !empty($values['render_filter']),
		'log_retention_days' => max(0, (int) ($values['log_retention_days'] ?? $defaults['log_retention_days'])),
	];
	$cleanLocked = [];
	foreach (network_managed_option_keys() as $key) {
		$cleanLocked[$key] = !empty($locked[$key]);
	}
	$after = ['defaults' => $clean, 'locked' => $cleanLocked];
	update_site_option('penn_onetrust_network', $after);
	$changes = array_filter([
		'defaults' => network_activity_setting_changes($before['defaults'], $after['defaults']),
		'locked' => network_activity_setting_changes($before['locked'], $after['locked']),
	]);
	if ($changes !== []) {
		network_activity_log('network_settings_changed', __('Updated Penn OneTrust network defaults or locks.', 'penn-onetrust'), ['site_id' => 0, ...$changes]);
	}
	for_each_network_site(static function (): void {
		\PennOnetrust\reconcile_footer_compliance_menu();
		purge_page_cache();
	});
	delete_site_transient(ROLLUP_CACHE_KEY);
	wp_safe_redirect(settings_url(['updated' => 1]));
	exit;
}

function footer_menu_access(): void {
	if (!current_user_can(CAPABILITY) || !is_super_admin()) {
		wp_die(__('Only super administrators may manage the network footer compliance menu.', 'penn-onetrust'));
	}
}

function footer_menu_guard(string $action): void {
	footer_menu_access();
	check_admin_referer(
		'penn_onetrust_network_' . $action,
		$action === 'reset_footer_menu' ? 'penn_onetrust_reset_footer_menu_nonce' : '_wpnonce'
	);
}

function footer_menu_item_is_in_sync(array $item, ?array $siteItem): bool {
	if ($siteItem === NULL) {
		return FALSE;
	}
	return $siteItem['title'] === $item['title']
		&& !empty($siteItem['trigger_onetrust']) === !empty($item['trigger_onetrust'])
		&& $siteItem['url'] === $item['url']
		&& trim(preg_replace('/\s+/', ' ', $siteItem['classes'])) === trim(preg_replace('/\s+/', ' ', $item['classes']));
}

function footer_menu_out_of_sync_sites(array $items): array {
	$outOfSync = array_fill_keys(array_column($items, 'id'), []);
	for_each_network_site(static function (int $siteId) use (&$outOfSync, $items): void {
		if (!\PennOnetrust\footer_menu_injection_enabled()) {
			return;
		}
		$siteItems = footer_compliance_menu_items_snapshot(footer_compliance_menu_id());
		$siteName = (string) get_option('blogname');
		if ($siteName === '') {
			$site = get_site($siteId);
			$siteName = $site ? $site->domain . $site->path : sprintf(__('Site #%d', 'penn-onetrust'), $siteId);
		}
		foreach ($items as $item) {
			if (!footer_menu_item_is_in_sync($item, $siteItems[$item['id']] ?? NULL)) {
				$outOfSync[$item['id']][] = [
					'name' => $siteName,
					'url' => get_admin_url($siteId, 'nav-menus.php'),
				];
			}
		}
	});
	return $outOfSync;
}

function render_footer_menu_item_row(int $index, array $item, array $outOfSyncSites): void {
	$name = 'penn_onetrust_footer_menu_items[' . $index . ']';
	$title = (string) ($item['title'] ?? '');
	$triggerOnetrust = !empty($item['trigger_onetrust']);
	$url = (string) ($item['url'] ?? '');
	$classes = (string) ($item['classes'] ?? '');
	echo '<tr class="penn-onetrust-footer-menu-item-row">';
	echo '<td class="column-primary"><strong data-menu-display="title">' . esc_html($title) . '</strong><div class="row-actions"><span class="edit"><a href="#" class="penn-onetrust-edit-footer-menu-item">' . esc_html__('Edit', 'penn-onetrust') . '</a> | </span><span class="delete"><a href="#" class="penn-onetrust-remove-footer-menu-item">' . esc_html__('Delete', 'penn-onetrust') . '</a></span></div><input type="hidden" data-menu-field="id" name="' . esc_attr($name . '[id]') . '" value="' . esc_attr($item['id'] ?? '') . '"><input type="hidden" data-menu-field="title" name="' . esc_attr($name . '[title]') . '" value="' . esc_attr($title) . '"><input type="hidden" data-menu-field="type" name="' . esc_attr($name . '[type]') . '" value="link"><input type="hidden" data-menu-field="trigger_onetrust" name="' . esc_attr($name . '[trigger_onetrust]') . '" value="' . ($triggerOnetrust ? '1' : '0') . '"></td>';
	echo '<td><span data-menu-display="url">' . esc_html($url) . '</span><input type="hidden" data-menu-field="url" name="' . esc_attr($name . '[url]') . '" value="' . esc_attr($url) . '"></td>';
	echo '<td><span data-menu-display="classes">' . esc_html($classes) . '</span><input type="hidden" data-menu-field="classes" name="' . esc_attr($name . '[classes]') . '" value="' . esc_attr($classes) . '"></td>';
	if ($outOfSyncSites === []) {
		echo '<td><span class="penn-onetrust-footer-menu-sync-status penn-onetrust-footer-menu-sync-status--synced">' . esc_html__('In sync', 'penn-onetrust') . '</span></td>';
	}
	else {
		$siteLinks = [];
		foreach ($outOfSyncSites as $site) {
			$siteLinks[] = '<a href="' . esc_url($site['url']) . '">' . esc_html($site['name']) . '</a>';
		}
		echo '<td><span class="penn-onetrust-footer-menu-sync-status penn-onetrust-footer-menu-sync-status--out-of-sync">' . esc_html__('Out of sync:', 'penn-onetrust') . '</span> ' . implode(', ', $siteLinks) . '</td>';
	}
	echo '</tr>';
}

function render_footer_menu_page(): void {
	footer_menu_access();
	$items = network_footer_compliance_items();
	$outOfSync = footer_menu_out_of_sync_sites($items);
	$siteCount = (int) get_sites(['count' => TRUE]);
	echo '<div class="wrap"><h1 class="wp-heading-inline">' . esc_html__('Footer Compliance Links', 'penn-onetrust') . '</h1><button type="button" class="page-title-action" id="penn-onetrust-add-footer-menu-item">' . esc_html__('Add New Link', 'penn-onetrust') . '</button><hr class="wp-header-end">';
	if (isset($_GET['updated'])) {
		echo '<div class="notice notice-success is-dismissible"><p>' . esc_html(sprintf(_n('Footer compliance links updated on %d site.', 'Footer compliance links updated on %d sites.', (int) $_GET['updated'], 'penn-onetrust'), (int) $_GET['updated'])) . '</p></div>';
	}
	echo '<p>' . esc_html(sprintf(_n('Manage the network source of truth for Penn footer compliance links. Sync applies the managed links to %d site and preserves unrelated site-local menu items.', 'Manage the network source of truth for Penn footer compliance links. Sync applies the managed links to %d sites and preserves unrelated site-local menu items.', $siteCount, 'penn-onetrust'), $siteCount)) . '</p>';
	echo '<form id="penn-onetrust-footer-menu-form" method="post" action="' . esc_url(network_admin_url('edit.php?action=penn_onetrust_network_save_footer_menu')) . '">';
	wp_nonce_field('penn_onetrust_network_save_footer_menu');
	wp_nonce_field('penn_onetrust_network_reset_footer_menu', 'penn_onetrust_reset_footer_menu_nonce');
	echo '<div class="penn-onetrust-footer-menu-toolbar"><button type="button" class="button button-primary" id="penn-onetrust-open-sync-dialog">' . esc_html__('Re-Sync', 'penn-onetrust') . '</button><button type="button" class="button penn-onetrust-reset-dialog__confirm" id="penn-onetrust-open-reset-dialog"><span class="dashicons dashicons-warning" aria-hidden="true"></span>' . esc_html__('Reset', 'penn-onetrust') . '</button></div>';
	echo '<table class="wp-list-table widefat fixed striped table-view-list" id="penn-onetrust-network-footer-menu-items"><thead><tr><th scope="col" class="manage-column column-primary">' . esc_html__('Link', 'penn-onetrust') . '</th><th scope="col" class="manage-column">' . esc_html__('URL', 'penn-onetrust') . '</th><th scope="col" class="manage-column">' . esc_html__('CSS Classes', 'penn-onetrust') . '</th><th scope="col" class="manage-column">' . esc_html__('Site Status', 'penn-onetrust') . '</th></tr></thead><tbody>';
	foreach ($items as $index => $item) {
		render_footer_menu_item_row((int) $index, $item, $outOfSync[$item['id']] ?? []);
	}
	echo '</tbody></table>';
	echo '</form>';
	echo '<dialog id="penn-onetrust-sync-footer-menu-dialog" class="penn-onetrust-sync-dialog" aria-labelledby="penn-onetrust-sync-footer-menu-dialog-title"><div class="penn-onetrust-reset-dialog__content"><h2 id="penn-onetrust-sync-footer-menu-dialog-title">' . esc_html__('Sync footer links?', 'penn-onetrust') . '</h2>';
	echo '<p>' . esc_html(sprintf(_n('This will make the managed footer links on %d site match the links in this grid.', 'This will make the managed footer links on %d sites match the links in this grid.', $siteCount, 'penn-onetrust'), $siteCount)) . '</p>';
	echo '<p class="penn-onetrust-reset-dialog__note">' . esc_html__('Managed links may be added, updated, or removed. Site-local menu links are not part of this sync.', 'penn-onetrust') . '</p>';
	echo '<div class="penn-onetrust-reset-dialog__actions"><button type="button" class="button" id="penn-onetrust-close-sync-dialog">' . esc_html__('Cancel', 'penn-onetrust') . '</button><button type="submit" form="penn-onetrust-footer-menu-form" class="button button-primary">' . esc_html__('Sync All Sites', 'penn-onetrust') . '</button></div></div></dialog>';
	echo '<style>.penn-onetrust-sync-dialog{width:min(100% - 32px,560px);padding:0;border:0;border-radius:8px;box-shadow:0 16px 48px rgba(0,0,0,.24)}.penn-onetrust-sync-dialog::backdrop{background:rgba(0,0,0,.42)}.penn-onetrust-sync-dialog h2{margin:0 0 16px;font-size:22px;line-height:1.3}.penn-onetrust-sync-dialog p{margin:0 0 14px;font-size:16px;line-height:1.55}</style>';
	echo '<dialog id="penn-onetrust-reset-footer-menu-dialog" class="penn-onetrust-reset-dialog" aria-labelledby="penn-onetrust-reset-dialog-title">';
	echo '<div class="penn-onetrust-reset-dialog__content"><h2 id="penn-onetrust-reset-dialog-title"><span class="dashicons dashicons-warning" aria-hidden="true"></span>' . esc_html__('Reset footer links?', 'penn-onetrust') . '</h2>';
	echo '<p>' . esc_html__('The managed footer links will be restored to the default links shipped with this plugin and applied to all sites.', 'penn-onetrust') . '</p>';
	echo '<p class="penn-onetrust-reset-dialog__note">' . esc_html__('Local links not managed by this plugin will be kept.', 'penn-onetrust') . '</p>';
	echo '<div class="penn-onetrust-reset-dialog__actions"><button type="button" class="button" id="penn-onetrust-close-reset-dialog">' . esc_html__('Cancel', 'penn-onetrust') . '</button><button type="submit" form="penn-onetrust-footer-menu-form" formaction="' . esc_url(network_admin_url('edit.php?action=penn_onetrust_network_reset_footer_menu')) . '" class="button penn-onetrust-reset-dialog__confirm">' . esc_html__('Reset links', 'penn-onetrust') . '</button></div></div></dialog>';
	echo '<dialog id="penn-onetrust-footer-menu-item-dialog" class="penn-onetrust-footer-menu-item-dialog" aria-labelledby="penn-onetrust-footer-menu-item-dialog-title"><form id="penn-onetrust-footer-menu-item-form"><div class="penn-onetrust-footer-menu-item-dialog__content"><h2 id="penn-onetrust-footer-menu-item-dialog-title">' . esc_html__('Add Footer Link', 'penn-onetrust') . '</h2><div class="penn-onetrust-footer-menu-item-dialog__fields"><label>' . esc_html__('Link Text', 'penn-onetrust') . '<input type="text" name="title" required></label><input type="hidden" name="type" value="link"><label>' . esc_html__('URL', 'penn-onetrust') . '<input type="text" name="url"></label><label>' . esc_html__('CSS Classes', 'penn-onetrust') . '<input type="text" name="classes"></label></div><div class="penn-onetrust-footer-menu-item-dialog__actions"><button type="button" class="button" id="penn-onetrust-cancel-footer-menu-item">' . esc_html__('Cancel', 'penn-onetrust') . '</button><button type="submit" class="button button-primary" id="penn-onetrust-save-footer-menu-item">' . esc_html__('Add Link', 'penn-onetrust') . '</button></div></div></form></dialog>';
	echo '<dialog id="penn-onetrust-delete-footer-menu-item-dialog" class="penn-onetrust-delete-footer-menu-item-dialog" aria-labelledby="penn-onetrust-delete-footer-menu-item-dialog-title"><div class="penn-onetrust-footer-menu-item-dialog__content"><h2 id="penn-onetrust-delete-footer-menu-item-dialog-title"><span class="dashicons dashicons-warning" aria-hidden="true"></span>' . esc_html__('Delete footer link?', 'penn-onetrust') . '</h2><p>' . esc_html__('This link will be removed when you save changes and apply them to all sites.', 'penn-onetrust') . '</p><div class="penn-onetrust-footer-menu-item-dialog__actions"><button type="button" class="button" id="penn-onetrust-cancel-delete-footer-menu-item">' . esc_html__('Cancel', 'penn-onetrust') . '</button><button type="button" class="button penn-onetrust-reset-dialog__confirm" id="penn-onetrust-confirm-delete-footer-menu-item">' . esc_html__('Delete Link', 'penn-onetrust') . '</button></div></div></dialog>';
	echo '<style>.penn-onetrust-footer-menu-toolbar{display:flex;gap:8px;align-items:center;margin:16px 0}.penn-onetrust-footer-menu-sync-status--synced{color:#008a20}.penn-onetrust-footer-menu-sync-status--out-of-sync{color:#d63638;font-weight:600}.penn-onetrust-reset-dialog,.penn-onetrust-footer-menu-item-dialog,.penn-onetrust-delete-footer-menu-item-dialog{width:min(100% - 32px,560px);padding:0;border:0;border-radius:8px;box-shadow:0 16px 48px rgba(0,0,0,.24)}.penn-onetrust-reset-dialog::backdrop,.penn-onetrust-footer-menu-item-dialog::backdrop,.penn-onetrust-delete-footer-menu-item-dialog::backdrop{background:rgba(0,0,0,.42)}.penn-onetrust-reset-dialog__content,.penn-onetrust-footer-menu-item-dialog__content{padding:28px}.penn-onetrust-reset-dialog h2,.penn-onetrust-footer-menu-item-dialog h2,.penn-onetrust-delete-footer-menu-item-dialog h2{display:flex;align-items:center;gap:8px;margin:0 0 16px;font-size:22px;line-height:1.3}.penn-onetrust-reset-dialog h2 .dashicons,.penn-onetrust-delete-footer-menu-item-dialog h2 .dashicons{width:24px;height:24px;font-size:24px;color:#d63638}.penn-onetrust-reset-dialog p,.penn-onetrust-delete-footer-menu-item-dialog p{margin:0 0 14px;font-size:16px;line-height:1.55}.penn-onetrust-reset-dialog__note{color:#50575e}.penn-onetrust-reset-dialog__actions,.penn-onetrust-footer-menu-item-dialog__actions{display:flex;justify-content:flex-end;gap:8px;margin-top:24px}.penn-onetrust-reset-dialog__actions .button,.penn-onetrust-footer-menu-item-dialog__actions .button{min-height:36px;padding:0 16px;font-size:14px}.penn-onetrust-footer-menu-item-dialog__fields{display:grid;gap:16px}.penn-onetrust-footer-menu-item-dialog__fields label{display:grid;gap:6px;font-weight:600}.penn-onetrust-footer-menu-item-dialog__fields input,.penn-onetrust-footer-menu-item-dialog__fields select{width:100%;min-height:36px}#penn-onetrust-open-reset-dialog,#penn-onetrust-reset-footer-menu-dialog .penn-onetrust-reset-dialog__confirm,#penn-onetrust-delete-footer-menu-item-dialog .penn-onetrust-reset-dialog__confirm{border-color:#b32d2e;background:#d63638;color:#fff}#penn-onetrust-open-reset-dialog .dashicons{width:16px;height:16px;margin:3px 4px 0 -2px;font-size:16px;vertical-align:top}#penn-onetrust-open-reset-dialog:hover,#penn-onetrust-open-reset-dialog:focus,#penn-onetrust-reset-footer-menu-dialog .penn-onetrust-reset-dialog__confirm:hover,#penn-onetrust-reset-footer-menu-dialog .penn-onetrust-reset-dialog__confirm:focus,#penn-onetrust-delete-footer-menu-item-dialog .penn-onetrust-reset-dialog__confirm:hover,#penn-onetrust-delete-footer-menu-item-dialog .penn-onetrust-reset-dialog__confirm:focus{border-color:#8a2424;background:#b32d2e;color:#fff}</style>';
	echo '<template id="penn-onetrust-footer-menu-item-template"><tr class="penn-onetrust-footer-menu-item-row"><td class="column-primary"><strong data-menu-display="title"></strong><div class="row-actions"><span class="edit"><a href="#" class="penn-onetrust-edit-footer-menu-item">' . esc_html__('Edit', 'penn-onetrust') . '</a> | </span><span class="delete"><a href="#" class="penn-onetrust-remove-footer-menu-item">' . esc_html__('Delete', 'penn-onetrust') . '</a></span></div><input type="hidden" data-menu-field="id" name="penn_onetrust_footer_menu_items[__index__][id]" value=""><input type="hidden" data-menu-field="title" name="penn_onetrust_footer_menu_items[__index__][title]" value=""><input type="hidden" data-menu-field="type" name="penn_onetrust_footer_menu_items[__index__][type]" value="link"><input type="hidden" data-menu-field="trigger_onetrust" name="penn_onetrust_footer_menu_items[__index__][trigger_onetrust]" value="0"></td><td><span data-menu-display="url"></span><input type="hidden" data-menu-field="url" name="penn_onetrust_footer_menu_items[__index__][url]" value=""></td><td><span data-menu-display="classes"></span><input type="hidden" data-menu-field="classes" name="penn_onetrust_footer_menu_items[__index__][classes]" value=""></td></tr></template>';
	echo '<script>document.addEventListener("DOMContentLoaded", function () { var lastTrigger = null; var selector = "#penn-onetrust-open-sync-dialog, #penn-onetrust-open-reset-dialog, #penn-onetrust-add-footer-menu-item, .penn-onetrust-edit-footer-menu-item, .penn-onetrust-remove-footer-menu-item"; document.addEventListener("click", function (event) { var trigger = event.target.closest(selector); if (trigger) { lastTrigger = trigger; } }); document.querySelectorAll("dialog").forEach(function (dialog) { dialog.addEventListener("close", function () { if (lastTrigger) { lastTrigger.focus(); lastTrigger = null; } }); }); });</script>';
	echo '<script>document.addEventListener("DOMContentLoaded", function () { var editorForm = document.querySelector("#penn-onetrust-footer-menu-item-form"); var footerMenuForm = document.querySelector("#penn-onetrust-footer-menu-form"); function saveAndSync() { window.setTimeout(function () { footerMenuForm.requestSubmit(); }, 0); } editorForm.addEventListener("submit", function () { if (editorForm.reportValidity()) { saveAndSync(); } }); document.addEventListener("click", function (event) { if (event.target.closest("#penn-onetrust-confirm-delete-footer-menu-item")) { saveAndSync(); } }); });</script>';
	echo '<script>document.addEventListener("DOMContentLoaded", function () { var dialog = document.querySelector("#penn-onetrust-sync-footer-menu-dialog"); document.addEventListener("click", function (event) { if (event.target.closest("#penn-onetrust-open-sync-dialog")) { dialog.showModal(); return; } if (event.target.closest("#penn-onetrust-close-sync-dialog")) { dialog.close(); } }); });</script>';
	echo '<script>document.addEventListener("DOMContentLoaded", function () { var table = document.querySelector("#penn-onetrust-network-footer-menu-items"); var editor = document.querySelector("#penn-onetrust-footer-menu-item-dialog"); var editorForm = document.querySelector("#penn-onetrust-footer-menu-item-form"); var editorTitle = document.querySelector("#penn-onetrust-footer-menu-item-dialog-title"); var editorSave = document.querySelector("#penn-onetrust-save-footer-menu-item"); var deleteDialog = document.querySelector("#penn-onetrust-delete-footer-menu-item-dialog"); var activeRow = null; var deletedRow = null; function setRowValue(row, field, value) { row.querySelector("[data-menu-field=" + field + "]").value = value; var display = row.querySelector("[data-menu-display=" + field + "]"); if (display) { display.textContent = field === "type" && value === "cookies" ? "Manage Cookies" : value; } } function syncEditorBehavior() { var isCookies = editorForm.elements.type.value === "cookies"; if (isCookies) { editorForm.elements.url.value = "#"; } editorForm.elements.url.readOnly = isCookies; } function openEditor(row) { activeRow = row; editorForm.reset(); if (row) { editorTitle.textContent = "Edit Footer Link"; editorSave.textContent = "Save Link"; ["title", "type", "url", "classes"].forEach(function (field) { editorForm.elements[field].value = row.querySelector("[data-menu-field=" + field + "]").value; }); } else { editorTitle.textContent = "Add Footer Link"; editorSave.textContent = "Add Link"; } syncEditorBehavior(); editor.showModal(); editorForm.elements.title.focus(); } document.addEventListener("click", function (event) { var edit = event.target.closest(".penn-onetrust-edit-footer-menu-item"); if (edit) { event.preventDefault(); openEditor(edit.closest("tr")); return; } var remove = event.target.closest(".penn-onetrust-remove-footer-menu-item"); if (remove) { event.preventDefault(); deletedRow = remove.closest("tr"); deleteDialog.showModal(); return; } if (event.target.closest("#penn-onetrust-add-footer-menu-item")) { openEditor(null); return; } if (event.target.closest("#penn-onetrust-cancel-footer-menu-item")) { editor.close(); return; } if (event.target.closest("#penn-onetrust-cancel-delete-footer-menu-item")) { deleteDialog.close(); deletedRow = null; return; } if (event.target.closest("#penn-onetrust-confirm-delete-footer-menu-item")) { deletedRow.remove(); deletedRow = null; deleteDialog.close(); return; } if (event.target.closest("#penn-onetrust-open-reset-dialog")) { document.querySelector("#penn-onetrust-reset-footer-menu-dialog").showModal(); return; } if (event.target.closest("#penn-onetrust-close-reset-dialog")) { document.querySelector("#penn-onetrust-reset-footer-menu-dialog").close(); } }); editorForm.addEventListener("submit", function (event) { event.preventDefault(); if (!editorForm.reportValidity()) { return; } var values = { id: activeRow ? activeRow.querySelector("[data-menu-field=id]").value : "", title: editorForm.elements.title.value, type: editorForm.elements.type.value, url: editorForm.elements.url.value, classes: editorForm.elements.classes.value }; if (!activeRow) { table.querySelector("tbody").insertAdjacentHTML("beforeend", document.querySelector("#penn-onetrust-footer-menu-item-template").innerHTML.replaceAll("__index__", "new_" + Date.now())); activeRow = table.querySelector("tbody").lastElementChild; } ["id", "title", "type", "url", "classes"].forEach(function (field) { setRowValue(activeRow, field, values[field]); }); editor.close(); activeRow = null; }); editorForm.elements.type.addEventListener("change", syncEditorBehavior); });</script>';
	echo '</div>';
}

function synchronize_network_footer_menu(array $items): int {
	$siteCount = 0;
	for_each_network_site(static function () use (&$siteCount, $items): void {
		if (!\PennOnetrust\footer_menu_injection_enabled()) {
			return;
		}
		synchronize_footer_compliance_menu($items);
		purge_page_cache();
		$siteCount++;
	});
	return $siteCount;
}

function handle_save_footer_menu(): void {
	footer_menu_guard('save_footer_menu');
	$before = network_footer_compliance_items();
	$items = sanitize_network_footer_compliance_items((array) wp_unslash($_POST['penn_onetrust_footer_menu_items'] ?? []));
	update_site_option(\PennOnetrust\NETWORK_FOOTER_MENU_ITEMS_OPTION, $items);
	$siteCount = synchronize_network_footer_menu($items);
	network_activity_log('footer_menu_synchronized', sprintf(__('Synchronized the network footer compliance menu to %d site(s).', 'penn-onetrust'), $siteCount), ['site_id' => 0, 'site_count' => $siteCount, 'items' => ['from' => $before, 'to' => $items]]);
	wp_safe_redirect(footer_menu_url(['updated' => $siteCount]));
	exit;
}

function handle_reset_footer_menu(): void {
	footer_menu_guard('reset_footer_menu');
	$before = network_footer_compliance_items();
	$items = default_network_footer_compliance_items();
	update_site_option(\PennOnetrust\NETWORK_FOOTER_MENU_ITEMS_OPTION, $items);
	$siteCount = synchronize_network_footer_menu($items);
	network_activity_log('footer_menu_reset', sprintf(__('Reset and synchronized the network footer compliance menu on %d site(s).', 'penn-onetrust'), $siteCount), ['site_id' => 0, 'site_count' => $siteCount, 'items' => ['from' => $before, 'to' => $items]]);
	wp_safe_redirect(footer_menu_url(['updated' => $siteCount]));
	exit;
}

function build_rollup(): array {
	if (large_network()) {
		return ['time' => time(), 'sites' => [], 'large_network' => TRUE];
	}
	$sites = [];
	for_each_network_site(static function (int $siteId) use (&$sites): void {
		$scan = (array) get_option('penn_onetrust_last_scan', []);
		$totals = (array) ($scan['totals'] ?? []);
		$sites[] = [
			'id' => $siteId,
			'name' => (string) get_option('blogname'),
			'url' => home_url('/'),
			'mode' => \PennOnetrust\options()['mode'],
			'last_scan' => (int) ($scan['time'] ?? 0),
			'fixable' => (int) ($totals['fixable'] ?? 0),
			'manual' => (int) ($totals['manual'] ?? 0),
		];
	});
	$rollup = ['time' => time(), 'sites' => $sites];
	set_site_transient(ROLLUP_CACHE_KEY, $rollup, HOUR_IN_SECONDS);
	return $rollup;
}

function get_rollup(): array {
	if (large_network()) {
		return ['time' => time(), 'sites' => [], 'large_network' => TRUE];
	}
	$rollup = get_site_transient(ROLLUP_CACHE_KEY);
	return is_array($rollup) ? $rollup : build_rollup();
}

function large_network(): bool {
	return wp_is_large_network('sites');
}

function remediation_guidance(): array {
	return [
		'fixable' => __('Safe automatic fixes: YouTube embeds are rewritten to use youtube-nocookie.com, and Vimeo embeds receive the configured DNT parameter. The original content and each change are recorded in the site action log.', 'penn-onetrust'),
		'manual' => __('Manual review: Google Maps, Wistia, Box, and unsupported or unclear embeds are not changed automatically. Review the site audit for the provider-specific guidance, then update the embed or obtain the provider consent configuration required by OneTrust.', 'penn-onetrust'),
	];
}

function selected_site_ids(): array {
	$requested = (array) ($_REQUEST['site_ids'] ?? []);
	if (isset($_REQUEST['site_id'])) {
		$requested[] = $_REQUEST['site_id'];
	}
	$requested = array_values(array_unique(array_filter(array_map('intval', $requested))));
	if ($requested === []) {
		return [];
	}
	return array_map('intval', get_sites([
		'fields' => 'ids',
		'number' => count($requested),
		'site__in' => $requested,
	]));
}

function export_report(array $sites): void {
	$guidance = remediation_guidance();
	network_activity_log('network_audit_exported', sprintf(__('Exported the network audit report for %d site(s).', 'penn-onetrust'), count($sites)), ['site_id' => 0, 'site_count' => count($sites)]);
	nocache_headers();
	header('Content-Type: text/csv; charset=utf-8');
	header('Content-Disposition: attachment; filename=penn-onetrust-network-audit-' . gmdate('Y-m-d') . '.csv');
	$output = fopen('php://output', 'w');
	fputcsv($output, [
		__('Site', 'penn-onetrust'),
		__('Site URL', 'penn-onetrust'),
		__('Mode', 'penn-onetrust'),
		__('Last scan', 'penn-onetrust'),
		__('Auto-fixable findings', 'penn-onetrust'),
		__('Findings needing attention', 'penn-onetrust'),
		__('What can be fixed automatically', 'penn-onetrust'),
		__('What needs manual review', 'penn-onetrust'),
	]);
	foreach ($sites as $site) {
		fputcsv($output, [
			$site['name'] ?: $site['url'],
			$site['url'],
			$site['mode'] === 'auto_fix' ? __('Auto-fix', 'penn-onetrust') : __('Manual Fix', 'penn-onetrust'),
			$site['last_scan'] ? wp_date('Y-m-d H:i', $site['last_scan']) : __('Never', 'penn-onetrust'),
			$site['fixable'],
			$site['manual'],
			$guidance['fixable'],
			$guidance['manual'],
		]);
	}
	fclose($output);
	exit;
}

function site_action_url(string $action, int $siteId): string {
	return wp_nonce_url(
		add_query_arg([
			'action' => 'penn_onetrust_network_site_action',
			'operation' => $action,
			'site_id' => $siteId,
		], network_admin_url('edit.php')),
		'penn_onetrust_network_site_action'
	);
}

if (!class_exists('\WP_List_Table')) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

class NetworkAuditListTable extends \WP_List_Table {
	private array $sites;

	public function __construct(array $sites) {
		parent::__construct([
			'singular' => 'site',
			'plural' => 'sites',
			'ajax' => FALSE,
		]);
		$this->sites = $sites;
	}

	public function get_columns(): array {
		return [
			'cb' => '<input type="checkbox" />',
			'site' => __('Site', 'penn-onetrust'),
			'mode' => __('Mode', 'penn-onetrust'),
			'last_scan' => __('Last scan', 'penn-onetrust'),
			'fixable' => __('Auto-fixable', 'penn-onetrust'),
			'manual' => __('Needs attention', 'penn-onetrust'),
		];
	}

	protected function get_sortable_columns(): array {
		return [
			'site' => ['site', FALSE],
			'mode' => ['mode', FALSE],
			'last_scan' => ['last_scan', TRUE],
			'fixable' => ['fixable', TRUE],
			'manual' => ['manual', TRUE],
		];
	}

	protected function get_bulk_actions(): array {
		return [
			'scan' => __('Scan selected sites', 'penn-onetrust'),
			'apply' => __('Apply safe fixes to selected sites', 'penn-onetrust'),
			'export' => __('Export selected sites (CSV)', 'penn-onetrust'),
		];
	}

	protected function display_tablenav($which): void {
		echo '<div class="tablenav ' . esc_attr($which) . '">';
		if ($which === 'bottom') {
			echo '<div class="alignleft actions bulkactions">';
			echo '<label for="penn-onetrust-bulk-action" class="screen-reader-text">' . esc_html__('Select bulk action', 'penn-onetrust') . '</label>';
			echo '<select name="penn_onetrust_bulk_action" id="penn-onetrust-bulk-action"><option value="">' . esc_html__('Bulk actions', 'penn-onetrust') . '</option>';
			foreach ($this->get_bulk_actions() as $action => $label) {
				printf('<option value="%s">%s</option>', esc_attr($action), esc_html($label));
			}
			echo '</select>';
			submit_button(__('Apply', 'penn-onetrust'), 'action', 'penn_onetrust_apply_bulk', FALSE);
			echo '</div>';
		}
		$this->pagination($which);
		echo '<br class="clear" /></div>';
	}

	public function column_cb($site): string {
		return sprintf('<input type="checkbox" name="site_ids[]" value="%d" />', (int) $site['id']);
	}

	public function column_site($site): string {
		$actions = [
			'view' => sprintf('<a href="%s">%s</a>', esc_url($site['url']), esc_html__('View site', 'penn-onetrust')),
			'audit' => sprintf('<a href="%s">%s</a>', esc_url($site['audit_url']), esc_html__('Open audit', 'penn-onetrust')),
			'scan' => sprintf('<a href="%s">%s</a>', esc_url(site_action_url('scan', (int) $site['id'])), esc_html__('Scan', 'penn-onetrust')),
			'apply' => sprintf('<a href="%s">%s</a>', esc_url(site_action_url('apply', (int) $site['id'])), esc_html__('Apply safe fixes', 'penn-onetrust')),
			'export' => sprintf('<a href="%s">%s</a>', esc_url(site_action_url('export', (int) $site['id'])), esc_html__('Export CSV', 'penn-onetrust')),
		];
		return sprintf('<strong><a href="%1$s">%2$s</a></strong> <span class="site-id">#%3$d</span>%4$s', esc_url($site['url']), esc_html($site['name'] ?: $site['url']), (int) $site['id'], $this->row_actions($actions));
	}

	public function column_default($site, $columnName): string {
		return match ($columnName) {
			'mode' => esc_html($site['mode'] === 'auto_fix' ? __('Auto-fix', 'penn-onetrust') : __('Manual Fix', 'penn-onetrust')),
			'last_scan' => esc_html($site['last_scan'] ? wp_date('Y-m-d H:i', $site['last_scan']) : __('Never', 'penn-onetrust')),
			'fixable', 'manual' => (string) (int) $site[$columnName],
			default => '',
		};
	}

	public function no_items(): void {
		esc_html_e('No sites match the current filter.', 'penn-onetrust');
	}

	public function prepare_items(): void {
		$columns = $this->get_columns();
		$this->_column_headers = [$columns, [], $this->get_sortable_columns()];
		$search = sanitize_text_field(wp_unslash($_REQUEST['s'] ?? ''));
		$orderby = sanitize_key($_REQUEST['orderby'] ?? 'site');
		$order = strtoupper(sanitize_key($_REQUEST['order'] ?? 'asc')) === 'DESC' ? 'DESC' : 'ASC';
		$sites = array_values(array_filter($this->sites, static function (array $site) use ($search): bool {
			return $search === '' || str_contains(strtolower($site['name'] . ' ' . $site['url']), strtolower($search));
		}));
		usort($sites, static function (array $left, array $right) use ($orderby, $order): int {
			$comparison = match ($orderby) {
				'mode' => strcmp($left['mode'], $right['mode']),
				'last_scan', 'fixable', 'manual' => $left[$orderby] <=> $right[$orderby],
				default => strcasecmp($left['name'] ?: $left['url'], $right['name'] ?: $right['url']),
			};
			return $order === 'DESC' ? -$comparison : $comparison;
		});
		$perPage = $this->get_items_per_page('penn_onetrust_network_audit_per_page', 20);
		$currentPage = $this->get_pagenum();
		$this->items = array_slice($sites, ($currentPage - 1) * $perPage, $perPage);
		$this->set_pagination_args(['total_items' => count($sites), 'per_page' => $perPage]);
	}
}

function activity_filters(): array {
	$from = sanitize_text_field(wp_unslash($_REQUEST['activity_from'] ?? ''));
	$to = sanitize_text_field(wp_unslash($_REQUEST['activity_to'] ?? ''));
	return [
		'from' => preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) ? $from : '',
		'to' => preg_match('/^\d{4}-\d{2}-\d{2}$/', $to) ? $to : '',
		'actor' => max(0, (int) ($_REQUEST['activity_actor'] ?? 0)),
		'site' => isset($_REQUEST['activity_site']) && $_REQUEST['activity_site'] !== '' ? max(0, (int) $_REQUEST['activity_site']) : NULL,
		'action' => sanitize_key($_REQUEST['activity_action'] ?? ''),
		'search' => sanitize_text_field(wp_unslash($_REQUEST['s'] ?? '')),
	];
}

function activity_query_conditions(array $filters): array {
	global $wpdb;
	$clauses = [];
	$args = [];
	if ($filters['from'] !== '') {
		$clauses[] = 'created >= %d';
		$args[] = strtotime($filters['from'] . ' 00:00:00');
	}
	if ($filters['to'] !== '') {
		$clauses[] = 'created < %d';
		$args[] = strtotime('+1 day', strtotime($filters['to'] . ' 00:00:00'));
	}
	if ($filters['actor'] > 0) {
		$clauses[] = 'user_id = %d';
		$args[] = $filters['actor'];
	}
	if ($filters['site'] !== NULL) {
		$clauses[] = 'site_id = %d';
		$args[] = $filters['site'];
	}
	if ($filters['action'] !== '') {
		$clauses[] = 'action = %s';
		$args[] = $filters['action'];
	}
	if ($filters['search'] !== '') {
		$clauses[] = '(action LIKE %s OR summary LIKE %s)';
		$like = '%' . $wpdb->esc_like($filters['search']) . '%';
		$args[] = $like;
		$args[] = $like;
	}
	return [$clauses === [] ? '' : ' WHERE ' . implode(' AND ', $clauses), $args];
}

function activity_log_entries(array $filters, array $entryIds = [], ?int $limit = NULL, int $offset = 0): array {
	global $wpdb;
	[$where, $args] = activity_query_conditions($filters);
	if ($entryIds !== []) {
		$where .= $where === '' ? ' WHERE ' : ' AND ';
		$where .= 'id IN (' . implode(',', array_fill(0, count($entryIds), '%d')) . ')';
		$args = [...$args, ...$entryIds];
	}
	$sql = 'SELECT * FROM ' . \PennOnetrust\network_activity_log_table() . $where . ' ORDER BY created DESC';
	if ($limit !== NULL) {
		$sql .= ' LIMIT %d OFFSET %d';
		$args = [...$args, $limit, $offset];
	}
	return $args === [] ? $wpdb->get_results($sql) : $wpdb->get_results($wpdb->prepare($sql, ...$args));
}

function activity_filter_options(string $field): array {
	global $wpdb;
	$table = \PennOnetrust\network_activity_log_table();
	$values = array_map('intval', $wpdb->get_col('SELECT DISTINCT ' . $field . ' FROM ' . $table . ' ORDER BY ' . $field));
	return array_values(array_unique($values));
}

function render_activity_filters(array $filters): void {
	global $wpdb;
	echo '<div class="tablenav top"><div class="alignleft actions">';
	printf('<label class="screen-reader-text" for="penn-onetrust-activity-from">%s</label><input id="penn-onetrust-activity-from" type="date" name="activity_from" value="%s"> ', esc_html__('From date', 'penn-onetrust'), esc_attr($filters['from']));
	printf('<label class="screen-reader-text" for="penn-onetrust-activity-to">%s</label><input id="penn-onetrust-activity-to" type="date" name="activity_to" value="%s"> ', esc_html__('To date', 'penn-onetrust'), esc_attr($filters['to']));
	echo '<select name="activity_actor"><option value="0">' . esc_html__('All actors', 'penn-onetrust') . '</option>';
	foreach (activity_filter_options('user_id') as $userId) {
		$user = get_userdata($userId);
		printf('<option value="%d" %s>%s</option>', $userId, selected($filters['actor'], $userId, FALSE), esc_html($user ? $user->display_name : __('System', 'penn-onetrust')));
	}
	echo '</select> <select name="activity_site"><option value="">' . esc_html__('All sites', 'penn-onetrust') . '</option>';
	foreach (activity_filter_options('site_id') as $siteId) {
		$site = $siteId ? get_site($siteId) : NULL;
		$label = $siteId === 0 ? __('Network', 'penn-onetrust') : ($site ? $site->domain . $site->path : sprintf(__('Deleted site #%d', 'penn-onetrust'), $siteId));
		printf('<option value="%d" %s>%s</option>', $siteId, selected($filters['site'], $siteId, FALSE), esc_html($label));
	}
	echo '</select> <select name="activity_action"><option value="">' . esc_html__('All actions', 'penn-onetrust') . '</option>';
	foreach ($wpdb->get_col('SELECT DISTINCT action FROM ' . \PennOnetrust\network_activity_log_table() . ' ORDER BY action') as $action) {
		printf('<option value="%s" %s>%s</option>', esc_attr($action), selected($filters['action'], $action, FALSE), esc_html(ucwords(str_replace('_', ' ', $action))));
	}
	submit_button(__('Filter', 'penn-onetrust'), 'secondary', 'filter_action', FALSE);
	echo '</div></div>';
}

function activity_export_url(array $args = []): string {
	$filters = array_filter($_REQUEST, static fn($key): bool => in_array($key, ['activity_from', 'activity_to', 'activity_actor', 'activity_site', 'activity_action', 's'], TRUE), ARRAY_FILTER_USE_KEY);
	return wp_nonce_url(add_query_arg([...$filters, ...$args, 'action' => 'penn_onetrust_network_export_activity'], network_admin_url('edit.php')), 'penn_onetrust_network_export_activity');
}

function activity_detail_label(string $key): string {
	return ucwords(str_replace('_', ' ', $key));
}

function activity_detail_value($value): string {
	if ($value === NULL) {
		return __('Not set', 'penn-onetrust');
	}
	if ($value === '') {
		return __('Empty', 'penn-onetrust');
	}
	if (is_bool($value)) {
		return $value ? __('Yes', 'penn-onetrust') : __('No', 'penn-onetrust');
	}
	if (is_array($value)) {
		return (string) wp_json_encode($value);
	}
	return (string) $value;
}

function activity_detail_lines(array $details, string $prefix = ''): array {
	$lines = [];
	foreach ($details as $key => $value) {
		$label = ($prefix === '' ? '' : $prefix . ' - ') . activity_detail_label((string) $key);
		if (is_array($value) && array_key_exists('from', $value) && array_key_exists('to', $value)) {
			$lines[] = sprintf(__('%1$s: Before: %2$s; After: %3$s', 'penn-onetrust'), $label, activity_detail_value($value['from']), activity_detail_value($value['to']));
		}
		elseif (is_array($value)) {
			$lines = [...$lines, ...activity_detail_lines($value, $label)];
		}
		else {
			$lines[] = sprintf(__('%1$s: %2$s', 'penn-onetrust'), $label, activity_detail_value($value));
		}
	}
	return $lines;
}

function activity_entry_detail_lines($entry): array {
	$details = json_decode((string) ($entry->details ?? ''), TRUE);
	return is_array($details) ? activity_detail_lines($details) : [];
}

function activity_entry_details_text($entry): string {
	$lines = activity_entry_detail_lines($entry);
	return implode("\n", [(string) $entry->summary, ...$lines]);
}

function activity_entry_details_html($entry): string {
	$lines = activity_entry_detail_lines($entry);
	$output = '<strong>' . esc_html((string) $entry->summary) . '</strong>';
	if ($lines !== []) {
		$output .= '<ul class="penn-onetrust-activity-details">';
		foreach ($lines as $line) {
			$output .= '<li>' . esc_html($line) . '</li>';
		}
		$output .= '</ul>';
	}
	return $output;
}

function export_activity_entries(array $entries): void {
	nocache_headers();
	header('Content-Type: text/csv; charset=utf-8');
	header('Content-Disposition: attachment; filename=penn-onetrust-activity-' . gmdate('Y-m-d') . '.csv');
	$output = fopen('php://output', 'w');
	fputcsv($output, [__('Time', 'penn-onetrust'), __('Actor', 'penn-onetrust'), __('Site', 'penn-onetrust'), __('Action', 'penn-onetrust'), __('Details', 'penn-onetrust')]);
	foreach ($entries as $entry) {
		$user = get_userdata((int) $entry->user_id);
		$site = (int) $entry->site_id ? get_site((int) $entry->site_id) : NULL;
		$values = [wp_date('Y-m-d H:i:s', (int) $entry->created), $user ? $user->display_name . ' (' . $user->user_login . ')' : __('System', 'penn-onetrust'), (int) $entry->site_id === 0 ? __('Network', 'penn-onetrust') : ($site ? $site->domain . $site->path : sprintf(__('Deleted site #%d', 'penn-onetrust'), (int) $entry->site_id)), (string) $entry->action, activity_entry_details_text($entry)];
		fputcsv($output, array_map(static fn($value): string => preg_match('/^[=+\-@]/', (string) $value) ? "'" . $value : (string) $value, $values));
	}
	fclose($output);
	exit;
}

class NetworkActivityListTable extends \WP_List_Table {
	private array $filters;

	public function __construct(array $filters) {
		parent::__construct(['singular' => 'activity entry', 'plural' => 'activity entries', 'ajax' => FALSE]);
		$this->filters = $filters;
	}

	public function get_columns(): array {
		return ['cb' => '<input type="checkbox" />', 'created' => __('Time', 'penn-onetrust'), 'actor' => __('Actor', 'penn-onetrust'), 'scope' => __('Site', 'penn-onetrust'), 'action' => __('Action', 'penn-onetrust'), 'summary' => __('Details', 'penn-onetrust')];
	}

	protected function get_sortable_columns(): array {
		return ['created' => ['created', TRUE], 'actor' => ['user_id', FALSE], 'scope' => ['site_id', FALSE], 'action' => ['action', FALSE]];
	}

	protected function get_bulk_actions(): array {
		return ['export' => __('Export selected logs (CSV)', 'penn-onetrust')];
	}

	protected function display_tablenav($which): void {
		echo '<div class="tablenav ' . esc_attr($which) . '"><div class="alignleft actions bulkactions">';
		echo '<select name="penn_onetrust_activity_bulk_action"><option value="">' . esc_html__('Bulk actions', 'penn-onetrust') . '</option>';
		foreach ($this->get_bulk_actions() as $action => $label) {
			printf('<option value="%s">%s</option>', esc_attr($action), esc_html($label));
		}
		echo '</select>';
		submit_button(__('Apply', 'penn-onetrust'), 'action', 'penn_onetrust_apply_activity_bulk', FALSE);
		echo '</div>';
		$this->pagination($which);
		echo '<br class="clear" /></div>';
	}

	public function column_cb($entry): string {
		return sprintf('<input type="checkbox" name="activity_ids[]" value="%d" />', (int) $entry->id);
	}

	public function column_created($entry): string { return esc_html(wp_date('Y-m-d H:i:s', (int) $entry->created)); }
	public function column_actor($entry): string { $user = get_userdata((int) $entry->user_id); return esc_html($user ? $user->display_name . ' (' . $user->user_login . ')' : __('System', 'penn-onetrust')); }
	public function column_scope($entry): string { $site = (int) $entry->site_id ? get_site((int) $entry->site_id) : NULL; return esc_html((int) $entry->site_id === 0 ? __('Network', 'penn-onetrust') : ($site ? $site->domain . $site->path : sprintf(__('Deleted site #%d', 'penn-onetrust'), (int) $entry->site_id))); }
	public function column_action($entry): string { return esc_html(ucwords(str_replace('_', ' ', (string) $entry->action))); }
	public function column_summary($entry): string { return activity_entry_details_html($entry); }
	public function no_items(): void { esc_html_e('No plugin activity matches the current filter.', 'penn-onetrust'); }

	public function prepare_items(): void {
		global $wpdb;
		$this->_column_headers = [$this->get_columns(), [], $this->get_sortable_columns()];
		$orderby = in_array(sanitize_key($_REQUEST['orderby'] ?? ''), ['created', 'user_id', 'site_id', 'action'], TRUE) ? sanitize_key($_REQUEST['orderby']) : 'created';
		$order = strtoupper(sanitize_key($_REQUEST['order'] ?? 'desc')) === 'ASC' ? 'ASC' : 'DESC';
		[$where, $args] = activity_query_conditions($this->filters);
		$countSql = 'SELECT COUNT(*) FROM ' . \PennOnetrust\network_activity_log_table() . $where;
		$total = (int) $wpdb->get_var($args === [] ? $countSql : $wpdb->prepare($countSql, ...$args));
		$perPage = $this->get_items_per_page('penn_onetrust_network_activity_per_page', 25);
		$listSql = 'SELECT * FROM ' . \PennOnetrust\network_activity_log_table() . $where . ' ORDER BY ' . $orderby . ' ' . $order . ' LIMIT %d OFFSET %d';
		$listArgs = [...$args, $perPage, ($this->get_pagenum() - 1) * $perPage];
		$this->items = $wpdb->get_results($wpdb->prepare($listSql, ...$listArgs));
		$this->set_pagination_args(['total_items' => $total, 'per_page' => $perPage]);
	}
}

class NetworkRetentionPolicyListTable extends \WP_List_Table {
	private array $policies;

	public function __construct(array $policies) { parent::__construct(['singular' => 'retention policy', 'plural' => 'retention policies', 'ajax' => FALSE]); $this->policies = $policies; }
	public function get_columns(): array { return ['name' => __('Policy', 'penn-onetrust'), 'status' => __('Status', 'penn-onetrust'), 'days' => __('Retention', 'penn-onetrust'), 'source' => __('Type', 'penn-onetrust')]; }
	protected function get_sortable_columns(): array { return ['name' => ['name', FALSE], 'status' => ['status', FALSE], 'days' => ['days', FALSE], 'source' => ['source', FALSE]]; }
	protected function display_tablenav($which): void {
		echo '<div class="tablenav ' . esc_attr($which) . '">';
		$this->pagination($which);
		echo '<br class="clear" /></div>';
	}
	public function column_name($policy): string {
		$actions = ['activate' => sprintf('<a href="%s">%s</a>', esc_url(retention_action_url('set_retention_policy', $policy['id'])), esc_html__('Set active', 'penn-onetrust'))];
		if ($policy['source'] === 'custom') {
			$actions['edit'] = sprintf('<a href="#" class="penn-onetrust-edit-retention-policy" data-policy-id="%1$s" data-policy-name="%2$s" data-policy-days="%3$d">%4$s</a>', esc_attr($policy['id']), esc_attr($policy['name']), (int) $policy['days'], esc_html__('Edit', 'penn-onetrust'));
			if (network_activity_options()['policy_id'] !== $policy['id']) {
				$actions['delete'] = sprintf('<a href="#" class="penn-onetrust-delete-retention-policy" data-policy-id="%1$s" data-policy-name="%2$s">%3$s</a>', esc_attr($policy['id']), esc_attr($policy['name']), esc_html__('Delete', 'penn-onetrust'));
			}
		}
		return '<strong>' . esc_html($policy['name']) . '</strong>' . $this->row_actions($actions);
	}
	public function column_status($policy): string { return esc_html(network_activity_options()['policy_id'] === $policy['id'] ? __('Active', 'penn-onetrust') : __('Inactive', 'penn-onetrust')); }
	public function column_days($policy): string { return esc_html((int) $policy['days'] === 0 ? __('Indefinitely', 'penn-onetrust') : sprintf(_n('%d day', '%d days', (int) $policy['days'], 'penn-onetrust'), (int) $policy['days'])); }
	public function column_source($policy): string { return esc_html($policy['source'] === 'preset' ? __('Standard preset', 'penn-onetrust') : __('Custom', 'penn-onetrust')); }
	public function no_items(): void { esc_html_e('No retention policies match the current filter.', 'penn-onetrust'); }
	public function prepare_items(): void {
		$this->_column_headers = [$this->get_columns(), [], $this->get_sortable_columns()];
		$search = sanitize_text_field(wp_unslash($_REQUEST['s'] ?? ''));
		$orderby = in_array(sanitize_key($_REQUEST['orderby'] ?? ''), ['name', 'status', 'days', 'source'], TRUE) ? sanitize_key($_REQUEST['orderby']) : 'name';
		$order = strtoupper(sanitize_key($_REQUEST['order'] ?? 'asc')) === 'DESC' ? 'DESC' : 'ASC';
		$policies = array_values(array_filter($this->policies, static fn(array $policy): bool => $search === '' || str_contains(strtolower($policy['name']), strtolower($search))));
		$activeId = network_activity_options()['policy_id'];
		usort($policies, static function (array $left, array $right) use ($orderby, $order, $activeId): int { $comparison = $orderby === 'days' ? $left['days'] <=> $right['days'] : ($orderby === 'status' ? (($left['id'] === $activeId) <=> ($right['id'] === $activeId)) : strcasecmp($left[$orderby], $right[$orderby])); return $order === 'DESC' ? -$comparison : $comparison; });
		$perPage = $this->get_items_per_page('penn_onetrust_network_retention_per_page', 20);
		$this->items = array_slice($policies, ($this->get_pagenum() - 1) * $perPage, $perPage);
		$this->set_pagination_args(['total_items' => count($policies), 'per_page' => $perPage]);
	}
}

function retention_action_url(string $action, string $policyId): string {
	return wp_nonce_url(add_query_arg(['action' => 'penn_onetrust_network_' . $action, 'policy_id' => $policyId], network_admin_url('edit.php')), 'penn_onetrust_network_' . $action);
}

function render_activity_page(): void {
	activity_access();
	$filters = activity_filters();
	$table = new NetworkActivityListTable($filters);
	$table->prepare_items();
	echo '<div class="wrap"><h1>' . esc_html__('Penn OneTrust Implementation & Remediation - Activity Log', 'penn-onetrust') . '</h1><p>' . esc_html__('Review network-wide Penn OneTrust activity, then filter or export the records needed for review.', 'penn-onetrust') . '</p>';
	echo '<p><a class="button" href="' . esc_url(retention_url()) . '">' . esc_html__('Manage log retention policies', 'penn-onetrust') . '</a> <a class="button" href="' . esc_url(activity_export_url()) . '">' . esc_html__('Export filtered logs (CSV)', 'penn-onetrust') . '</a></p>';
	echo '<form method="get"><input type="hidden" name="page" value="penn-onetrust-network-activity">';
	render_activity_filters($filters);
	$table->search_box(__('Search activity', 'penn-onetrust'), 'penn-onetrust-activity');
	echo '</form><form method="post" action="' . esc_url(network_admin_url('edit.php?action=penn_onetrust_network_bulk_activity')) . '">';
	wp_nonce_field('penn_onetrust_network_bulk_activity');
	$table->display();
	echo '</form></div>';
}

function render_retention_page(): void {
	activity_access();
	$policies = network_activity_retention_policies();
	$table = new NetworkRetentionPolicyListTable($policies);
	$table->prepare_items();
	echo '<div class="wrap"><h1 class="wp-heading-inline">' . esc_html__('Penn OneTrust Implementation & Remediation - Log Retention Policies', 'penn-onetrust') . '</h1> <button type="button" class="page-title-action" id="penn-onetrust-add-retention-policy">' . esc_html__('Add New Policy', 'penn-onetrust') . '</button><hr class="wp-header-end">';
	if (!empty($_GET['updated'])) {
		echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__('Retention policy saved.', 'penn-onetrust') . '</p></div>';
	}
	if (!empty($_GET['deleted'])) {
		echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__('Selected custom retention policies deleted.', 'penn-onetrust') . '</p></div>';
	}
	echo '<p>' . esc_html__('Standard presets cannot be changed or deleted. Add custom policies for institution-specific requirements, then set one active for the network Activity Log. These policies do not affect each site&apos;s separate rollback audit log.', 'penn-onetrust') . '</p>';
	echo '<form method="get"><input type="hidden" name="page" value="penn-onetrust-network-retention">';
	$table->search_box(__('Search policies', 'penn-onetrust'), 'penn-onetrust-policies');
	echo '</form>';
	$table->display();
	echo '<dialog id="penn-onetrust-retention-policy-dialog" class="penn-onetrust-retention-policy-dialog" aria-labelledby="penn-onetrust-retention-policy-dialog-title"><form method="post" action="' . esc_url(network_admin_url('edit.php?action=penn_onetrust_network_save_retention_policy')) . '"><div class="penn-onetrust-retention-policy-dialog__content"><h2 id="penn-onetrust-retention-policy-dialog-title">' . esc_html__('Add Retention Policy', 'penn-onetrust') . '</h2>';
	wp_nonce_field('penn_onetrust_network_save_retention_policy');
	echo '<input type="hidden" name="policy_id" value=""><p><label for="penn-onetrust-retention-policy-name">' . esc_html__('Policy name', 'penn-onetrust') . '</label><input id="penn-onetrust-retention-policy-name" class="regular-text" type="text" name="policy_name" required></p><p><label for="penn-onetrust-retention-policy-days">' . esc_html__('Retention days', 'penn-onetrust') . '</label><input id="penn-onetrust-retention-policy-days" type="number" min="1" max="36500" name="retention_days" value="365"></p><p><label><input type="checkbox" name="retain_indefinitely" value="1"> ' . esc_html__('Retain indefinitely', 'penn-onetrust') . '</label></p><p class="submit"><button type="button" class="button" data-retention-dialog-cancel>' . esc_html__('Cancel', 'penn-onetrust') . '</button> <button type="submit" class="button button-primary" data-retention-dialog-submit>' . esc_html__('Add Policy', 'penn-onetrust') . '</button></p></div></form></dialog>';
	echo '<dialog id="penn-onetrust-delete-retention-policy-dialog" class="penn-onetrust-retention-policy-dialog" aria-labelledby="penn-onetrust-delete-retention-policy-dialog-title"><form method="post" action="' . esc_url(network_admin_url('edit.php?action=penn_onetrust_network_delete_retention_policies')) . '"><div class="penn-onetrust-retention-policy-dialog__content"><h2 id="penn-onetrust-delete-retention-policy-dialog-title">' . esc_html__('Delete retention policy?', 'penn-onetrust') . '</h2><p data-retention-delete-message></p>';
	wp_nonce_field('penn_onetrust_network_delete_retention_policies');
	echo '<input type="hidden" name="policy_ids[]" value=""><p class="submit"><button type="button" class="button" data-retention-dialog-cancel>' . esc_html__('Cancel', 'penn-onetrust') . '</button> <button type="submit" class="button button-link-delete">' . esc_html__('Delete Policy', 'penn-onetrust') . '</button></p></div></form></dialog>';
	echo '<script>document.addEventListener("DOMContentLoaded",function(){var editor=document.querySelector("#penn-onetrust-retention-policy-dialog"),deleteDialog=document.querySelector("#penn-onetrust-delete-retention-policy-dialog"),editorForm=editor.querySelector("form"),deleteForm=deleteDialog.querySelector("form");function openEditor(trigger){editorForm.reset();var editing=!!trigger;editor.querySelector("h2").textContent=editing?"Edit Retention Policy":"Add Retention Policy";editor.querySelector("[data-retention-dialog-submit]").textContent=editing?"Save Policy":"Add Policy";editorForm.elements.policy_id.value=editing?trigger.dataset.policyId:"";editorForm.elements.policy_name.value=editing?trigger.dataset.policyName:"";editorForm.elements.retention_days.value=editing?trigger.dataset.policyDays:"365";editorForm.elements.retain_indefinitely.checked=editing&&trigger.dataset.policyDays==="0";editor.showModal();editorForm.elements.policy_name.focus()}document.addEventListener("click",function(event){var add=event.target.closest("#penn-onetrust-add-retention-policy"),edit=event.target.closest(".penn-onetrust-edit-retention-policy"),remove=event.target.closest(".penn-onetrust-delete-retention-policy"),cancel=event.target.closest("[data-retention-dialog-cancel]");if(add){openEditor(null)}if(edit){event.preventDefault();openEditor(edit)}if(remove){event.preventDefault();deleteForm.elements["policy_ids[]"].value=remove.dataset.policyId;deleteDialog.querySelector("[data-retention-delete-message]").textContent="This will permanently delete "+remove.dataset.policyName+".";deleteDialog.showModal()}if(cancel){cancel.closest("dialog").close()}})});</script>';
	echo '</div>';
}

function handle_save_retention_policy(): void {
	activity_guard('save_retention_policy');
	$policies = network_activity_retention_policies();
	$policyId = sanitize_key($_POST['policy_id'] ?? '');
	$name = sanitize_text_field($_POST['policy_name'] ?? '');
	if ($name === '') {
		wp_safe_redirect(retention_url(['edit_policy' => $policyId ?: 'new']));
		exit;
	}
	$days = !empty($_POST['retain_indefinitely']) ? 0 : max(1, min(36500, (int) ($_POST['retention_days'] ?? 365)));
	$updated = FALSE;
	$changes = [];
	foreach ($policies as &$policy) {
		if ($policy['id'] === $policyId && $policy['source'] === 'custom') {
			$changes = network_activity_setting_changes(['policy_name' => $policy['name'], 'retention_days' => (int) $policy['days']], ['policy_name' => $name, 'retention_days' => $days]);
			$policy['name'] = $name;
			$policy['days'] = $days;
			$updated = TRUE;
			break;
		}
	}
	unset($policy);
	if (!$updated) {
		$policyId = 'policy_' . substr(md5(wp_generate_uuid4()), 0, 16);
		$policies[] = ['id' => $policyId, 'name' => $name, 'days' => $days, 'source' => 'custom'];
	}
	update_site_option('penn_onetrust_log_retention_policies', $policies);
	$details = $updated ? ['site_id' => 0, 'policy_id' => $policyId, ...$changes] : ['site_id' => 0, 'policy' => ['from' => NULL, 'to' => ['id' => $policyId, 'name' => $name, 'days' => $days, 'source' => 'custom']]];
	network_activity_log($updated ? 'retention_policy_updated' : 'retention_policy_created', sprintf($updated ? __('Updated retention policy "%s".', 'penn-onetrust') : __('Created retention policy "%s".', 'penn-onetrust'), $name), $details);
	wp_safe_redirect(retention_url(['updated' => 1]));
	exit;
}

function handle_set_retention_policy(): void {
	activity_guard('set_retention_policy');
	$policyId = sanitize_key($_REQUEST['policy_id'] ?? '');
	foreach (network_activity_retention_policies() as $policy) {
		if ($policy['id'] === $policyId) {
			$before = network_activity_options();
			$after = ['policy_id' => $policyId, 'retention_days' => (int) $policy['days']];
			update_site_option('penn_onetrust_network_activity', $after);
			network_activity_log('activity_retention_changed', sprintf(__('Set "%s" as the active activity-log retention policy.', 'penn-onetrust'), $policy['name']), ['site_id' => 0, ...network_activity_setting_changes($before, $after)]);
			break;
		}
	}
	wp_safe_redirect(retention_url(['updated' => 1]));
	exit;
}

function handle_delete_retention_policies(): void {
	activity_guard('delete_retention_policies');
	$policyIds = (array) ($_REQUEST['policy_ids'] ?? []);
	if (isset($_REQUEST['policy_id'])) {
		$policyIds[] = $_REQUEST['policy_id'];
	}
	$policyIds = array_values(array_unique(array_filter(array_map('sanitize_key', $policyIds))));
	$activeId = network_activity_options()['policy_id'];
	$policies = network_activity_retention_policies();
	$deleted = array_filter($policies, static fn(array $policy): bool => in_array($policy['id'], $policyIds, TRUE) && $policy['source'] === 'custom' && $policy['id'] !== $activeId);
	$policies = array_values(array_filter($policies, static fn(array $policy): bool => !in_array($policy['id'], array_column($deleted, 'id'), TRUE)));
	if ($deleted !== []) {
		update_site_option('penn_onetrust_log_retention_policies', $policies);
		network_activity_log('retention_policies_deleted', sprintf(__('Deleted %d custom retention policy record(s).', 'penn-onetrust'), count($deleted)), ['site_id' => 0, 'policies' => ['from' => $deleted, 'to' => NULL]]);
	}
	wp_safe_redirect(retention_url(['deleted' => count($deleted)]));
	exit;
}

function handle_export_activity(): void {
	activity_guard('export_activity');
	network_activity_log('activity_logs_exported', __('Exported filtered activity-log records as CSV.', 'penn-onetrust'), ['site_id' => 0, ...activity_filters()]);
	export_activity_entries(activity_log_entries(activity_filters()));
}

function handle_bulk_activity(): void {
	activity_guard('bulk_activity');
	if (sanitize_key($_POST['penn_onetrust_activity_bulk_action'] ?? '') !== 'export') {
		wp_safe_redirect(activity_url());
		exit;
	}
	$entryIds = array_values(array_unique(array_filter(array_map('intval', (array) ($_POST['activity_ids'] ?? [])))));
	if ($entryIds === []) {
		wp_safe_redirect(activity_url(['error' => 'no_activity']));
		exit;
	}
	network_activity_log('activity_logs_exported', sprintf(__('Exported %d selected activity-log record(s) as CSV.', 'penn-onetrust'), count($entryIds)), ['site_id' => 0, 'entry_ids' => $entryIds]);
	export_activity_entries(activity_log_entries(['from' => '', 'to' => '', 'actor' => 0, 'site' => NULL, 'action' => '', 'search' => ''], $entryIds));
}

function render_audit_page(): void {
	$rollup = get_rollup();
	$refreshUrl = wp_nonce_url(network_admin_url('edit.php?action=penn_onetrust_network_refresh_rollup'), 'penn_onetrust_network_refresh_rollup');
	$sites = $rollup['sites'] ?? [];
	foreach ($sites as &$site) {
		switch_to_blog($site['id']);
		$site['audit_url'] = admin_url('admin.php?page=penn-onetrust-audit');
		restore_current_blog();
	}
	unset($site);
	$table = new NetworkAuditListTable($sites);
	$table->prepare_items();
	echo '<div class="wrap"><h1>' . esc_html__('Penn OneTrust Implementation & Remediation - Site Audit Log', 'penn-onetrust') . '</h1><p>' . esc_html__('Rollup last refreshed', 'penn-onetrust') . ' ' . esc_html(wp_date('Y-m-d H:i', (int) $rollup['time'])) . '.</p>';
	if (!empty($_GET['refreshed'])) {
		echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__('Network audit rollup refreshed.', 'penn-onetrust') . '</p></div>';
	}
	if (!empty($_GET['queued_scans'])) {
		printf('<div class="notice notice-success is-dismissible"><p>%s</p></div>', esc_html(sprintf(__('Queued scans for %d site(s). Each site processes 50 posts per background task.', 'penn-onetrust'), (int) $_GET['queued_scans'])));
	}
	if (!empty($_GET['queued_applies'])) {
		printf('<div class="notice notice-success is-dismissible"><p>%s</p></div>', esc_html(sprintf(__('Queued fixes for %d site(s) in auto-fix mode. Each site processes 50 posts per background task.', 'penn-onetrust'), (int) $_GET['queued_applies'])));
	}
	if (!empty($_GET['error']) && $_GET['error'] === 'large_network') {
		echo '<div class="notice notice-warning"><p>Network bulk actions are disabled for large networks. Run actions from each site until a background worker is configured.</p></div>';
	}
	if (!empty($_GET['error']) && $_GET['error'] === 'no_sites') {
		echo '<div class="notice notice-warning is-dismissible"><p>' . esc_html__('Select at least one site before choosing an action.', 'penn-onetrust') . '</p></div>';
	}
	if (!empty($rollup['large_network'])) {
		echo '<div class="notice notice-warning"><p>This network is too large to generate an in-request rollup. Use each site’s audit screen while a background reporting job is configured.</p></div>';
	}
	echo '<p><a class="button" href="' . esc_url($refreshUrl) . '">' . esc_html__('Refresh rollup', 'penn-onetrust') . '</a></p>';
	echo '<form method="get"><input type="hidden" name="page" value="penn-onetrust-network-audit">';
	$table->search_box(__('Search sites', 'penn-onetrust'), 'penn-onetrust-sites');
	echo '</form>';
	if (empty($rollup['large_network'])) {
		echo '<form method="post" action="' . esc_url(network_admin_url('edit.php?action=penn_onetrust_network_bulk_action')) . '">';
		wp_nonce_field('penn_onetrust_network_bulk_action');
		$table->display();
		echo '</form>';
		$guidance = remediation_guidance();
		echo '<h2>' . esc_html__('Remediation guidance', 'penn-onetrust') . '</h2><p><strong>' . esc_html__('Auto-fixable findings:', 'penn-onetrust') . '</strong> ' . esc_html($guidance['fixable']) . '</p><p><strong>' . esc_html__('Findings needing attention:', 'penn-onetrust') . '</strong> ' . esc_html($guidance['manual']) . '</p>';
	}
	echo '</div>';
}

function handle_bulk_action(): void {
	guard('bulk_action');
	if (large_network()) {
		wp_safe_redirect(audit_url(['error' => 'large_network']));
		exit;
	}
	$siteIds = selected_site_ids();
	if ($siteIds === []) {
		wp_safe_redirect(audit_url(['error' => 'no_sites']));
		exit;
	}
	$action = sanitize_key($_POST['penn_onetrust_bulk_action'] ?? '');
	if (!in_array($action, ['scan', 'apply', 'export'], TRUE)) {
		wp_safe_redirect(audit_url(['error' => 'invalid_action']));
		exit;
	}
	if ($action === 'export') {
		$selected = array_filter(get_rollup()['sites'] ?? [], static fn(array $site): bool => in_array((int) $site['id'], $siteIds, TRUE));
		export_report($selected);
	}
	$processed = 0;
	foreach ($siteIds as $siteId) {
		switch_to_blog($siteId);
		try {
			if ($action === 'scan') {
				\PennOnetrust\Admin\queue_scan_job(FALSE);
				$processed++;
			}
			elseif ($action === 'apply' && \PennOnetrust\options()['mode'] === 'auto_fix') {
				\PennOnetrust\Admin\queue_apply_job();
				$processed++;
			}
		}
		finally {
			restore_current_blog();
		}
	}
	delete_site_transient(ROLLUP_CACHE_KEY);
	$args = $action === 'apply' ? ['queued_applies' => $processed] : ['queued_scans' => $processed];
	wp_safe_redirect(audit_url($args));
	exit;
}

function handle_site_action(): void {
	guard('site_action');
	if (large_network()) {
		wp_safe_redirect(audit_url(['error' => 'large_network']));
		exit;
	}
	$siteIds = selected_site_ids();
	$action = sanitize_key($_REQUEST['operation'] ?? '');
	if ($siteIds === [] || !in_array($action, ['scan', 'apply', 'export'], TRUE)) {
		wp_safe_redirect(audit_url(['error' => $siteIds === [] ? 'no_sites' : 'invalid_action']));
		exit;
	}
	if ($action === 'export') {
		$selected = array_filter(get_rollup()['sites'] ?? [], static fn(array $site): bool => in_array((int) $site['id'], $siteIds, TRUE));
		export_report($selected);
	}
	switch_to_blog($siteIds[0]);
	try {
		if ($action === 'scan') {
			\PennOnetrust\Admin\queue_scan_job(FALSE);
			$args = ['queued_scans' => 1];
		}
		elseif (\PennOnetrust\options()['mode'] === 'auto_fix') {
			\PennOnetrust\Admin\queue_apply_job();
			$args = ['queued_applies' => 1];
		}
		else {
			$args = ['queued_applies' => 0];
		}
	}
	finally {
		restore_current_blog();
	}
	delete_site_transient(ROLLUP_CACHE_KEY);
	wp_safe_redirect(audit_url($args));
	exit;
}

function handle_refresh_rollup(): void {
	guard('refresh_rollup');
	build_rollup();
	network_activity_log('network_rollup_refreshed', __('Refreshed the network audit rollup.', 'penn-onetrust'), ['site_id' => 0]);
	wp_safe_redirect(audit_url(['refreshed' => 1]));
	exit;
}

function handle_scan(): void {
	guard('scan');
	if (large_network()) {
		wp_safe_redirect(audit_url(['error' => 'large_network']));
		exit;
	}
	$sites = 0;
	for_each_network_site(static function () use (&$sites): void {
		\PennOnetrust\Admin\queue_scan_job(FALSE);
		$sites++;
	});
	delete_site_transient(ROLLUP_CACHE_KEY);
	wp_safe_redirect(audit_url(['queued_scans' => $sites]));
	exit;
}

function handle_apply(): void {
	guard('apply');
	if (large_network()) {
		wp_safe_redirect(audit_url(['error' => 'large_network']));
		exit;
	}
	$sites = 0;
	for_each_network_site(static function () use (&$sites): void {
		if (\PennOnetrust\options()['mode'] !== 'auto_fix') {
			return;
		}
		\PennOnetrust\Admin\queue_apply_job();
		$sites++;
	});
	delete_site_transient(ROLLUP_CACHE_KEY);
	wp_safe_redirect(audit_url(['queued_applies' => $sites]));
	exit;
}
