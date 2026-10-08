<?php
/**
 * Plugin Name:       Penn OneTrust Implementation & Remediation
 * Plugin URI:        https://github.com/upenn/penn-onetrust-wordpress
 * Description:       Injects OneTrust consent scripts, audits and safely remediates affected embeds, provisions compliance footer navigation, and provides auditable site and network governance controls.
 * Version:           2.0.0
 * Requires at least: 6.2
 * Requires PHP:      8.0
 * Author:            Aous Abbas
 * Author URI:        mailto:aous@nursing.upenn.edu
 * Text Domain:       penn-onetrust
 * Domain Path:       /languages
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 *
 * Provides OneTrust consent-script injection, safe embed auditing and
 * remediation, Penn compliance footer navigation, and auditable single-site
 * and multisite governance controls. The embed engine in includes/embed is
 * shared with the Drupal module so both platforms behave identically.
 *
 * SCRIPT ORDERING (important): WordPress cannot guarantee a hook-based
 * injection is the literal first element of <head>; anything hard-coded in
 * the theme's header.php before wp_head() wins. The plugin hooks wp_head at
 * the earliest priority and offers a verification check; for a hard
 * guarantee use manual mode and paste the snippet directly into header.php.
 */

namespace PennOnetrust;

defined('ABSPATH') || exit;

add_action('init', static function (): void {
	load_plugin_textdomain('penn-onetrust', FALSE, dirname(plugin_basename(__FILE__)) . '/languages');
});

/**
 * Property ID ("domain script ID") pre-populated in the settings field on
 * activation — the university-wide OneTrust property (as served on
 * www.upenn.edu). Override with the 'penn_onetrust_default_domain_script'
 * filter if a site ever needs a different one. Appending "-test" to the ID
 * in the settings field loads OneTrust's test script instead of production.
 */
const DEFAULT_DOMAIN_SCRIPT = '019efefd-a67f-723b-a8f3-c265c8af6b83';
const FALLBACK_FOOTER_MENU_LOCATION = 'penn_onetrust_footer';
const MANAGED_FOOTER_MENU_META = '_penn_onetrust_footer_menu_item';
const FOOTER_MENU_INITIALIZED_META = '_penn_onetrust_footer_menu_initialized';
const NETWORK_FOOTER_MENU_ITEMS_OPTION = 'penn_onetrust_network_footer_menu_items';
const NETWORK_ACTIVITY_SCHEMA_VERSION = 2;
const LOCAL_ACTIVITY_SCHEMA_VERSION = 1;

require_once __DIR__ . '/includes/embed/Finding.php';
require_once __DIR__ . '/includes/embed/RemediationResult.php';
require_once __DIR__ . '/includes/embed/EmbedHandlerInterface.php';
require_once __DIR__ . '/includes/embed/AbstractEmbedHandler.php';
require_once __DIR__ . '/includes/embed/YouTubeHandler.php';
require_once __DIR__ . '/includes/embed/VimeoHandler.php';
require_once __DIR__ . '/includes/embed/AbstractFlagHandler.php';
require_once __DIR__ . '/includes/embed/GoogleMapsHandler.php';
require_once __DIR__ . '/includes/embed/WistiaHandler.php';
require_once __DIR__ . '/includes/embed/BoxHandler.php';
require_once __DIR__ . '/includes/embed/ProviderCatalog.php';
require_once __DIR__ . '/includes/embed/CatalogHandler.php';
require_once __DIR__ . '/includes/embed/EmbedEngine.php';

/**
 * Default option values. Nothing site- or account-specific ships here.
 */
function default_options(): array {
	return [
		'domain_script'      => apply_filters('penn_onetrust_default_domain_script', DEFAULT_DOMAIN_SCRIPT),
		'script_injection'   => 'plugin', // 'plugin' | 'manual'.
		'banner_injection_enabled' => false,
		'footer_menu_injection_enabled' => false,
		'mode'               => 'report_only', // 'report_only' | 'auto_fix'.
		'vimeo_dnt_value'    => '1',
		'skip_admin'         => true,
		'cookie_button_label'=> __('Manage Cookies', 'penn-onetrust'),
		'render_filter'      => true,
		'log_retention_days' => 365,
		'excluded_paths'     => [],
		'excluded_post_ids'  => [],
	];
}

function network_managed_option_keys(): array {
	return array_diff(array_keys(default_options()), ['banner_injection_enabled', 'footer_menu_injection_enabled', 'excluded_paths', 'excluded_post_ids']);
}

function site_options(): array {
	return (array) get_option('penn_onetrust', []);
}

function network_options(): array {
	$stored = (array) get_site_option('penn_onetrust_network', []);
	return [
		'defaults' => (array) ($stored['defaults'] ?? $stored),
		'locked' => (array) ($stored['locked'] ?? []),
	];
}

function network_option_is_locked(string $key): bool {
	return is_multisite() && !empty(network_options()['locked'][$key]);
}

/**
 * The plugin options, resolved from site values, network defaults and code defaults.
 */
function options(): array {
	$defaults = default_options();
	$site = site_options();
	if (!is_multisite()) {
		return wp_parse_args($site, $defaults);
	}
	$network = network_options();
	$resolved = $defaults;
	foreach (network_managed_option_keys() as $key) {
		if (array_key_exists($key, $network['defaults'])) {
			$resolved[$key] = $network['defaults'][$key];
		}
		if (!network_option_is_locked($key) && array_key_exists($key, $site)) {
			$resolved[$key] = $site[$key];
		}
		if (network_option_is_locked($key)) {
			unset($site[$key]);
		}
	}
	return wp_parse_args($site, $resolved);
}

function site_relative_path(string $urlOrPath): string {
	$path = (string) wp_parse_url($urlOrPath, PHP_URL_PATH);
	$homePath = rtrim((string) wp_parse_url(home_url('/'), PHP_URL_PATH), '/');
	if ($homePath !== '' && str_starts_with($path, $homePath . '/')) {
		$path = substr($path, strlen($homePath));
	}
	return '/' . ltrim($path, '/');
}

function path_matches_patterns(string $path, array $patterns): bool {
	$path = site_relative_path($path);
	foreach ($patterns as $pattern) {
		$pattern = '/' . ltrim(trim((string) $pattern), '/');
		if ($pattern === '/') {
			continue;
		}
		if (str_ends_with($pattern, '*')) {
			if (str_starts_with($path, rtrim($pattern, '*'))) {
				return TRUE;
			}
		}
		elseif (rtrim($path, '/') === rtrim($pattern, '/')) {
			return TRUE;
		}
	}
	return FALSE;
}

function is_request_excluded(): bool {
	$patterns = (array) options()['excluded_paths'];
	return $patterns !== [] && path_matches_patterns((string) ($_SERVER['REQUEST_URI'] ?? '/'), $patterns);
}

function is_post_excluded(\WP_Post $post): bool {
	$options = options();
	if (in_array($post->ID, array_map('intval', (array) $options['excluded_post_ids']), TRUE)) {
		return TRUE;
	}
	$permalink = get_permalink($post);
	return $permalink && path_matches_patterns($permalink, (array) $options['excluded_paths']);
}

/**
 * The shared embed engine.
 */
function engine(): Embed\EmbedEngine {
	static $engine = NULL;
	return $engine ??= new Embed\EmbedEngine();
}

/**
 * The action-log table name.
 */
function log_table(): string {
	global $wpdb;
	return $wpdb->prefix . 'penn_onetrust_log';
}

/**
 * Logs one remediation action with rollback data.
 */
function log_action(string $action, array $entry): int {
	global $wpdb;
	$id = (int) $wpdb->insert(log_table(), [
		'created'  => time(),
		'user_id'  => get_current_user_id(),
		'action'   => $action,
		'post_id'  => (int) ($entry['post_id'] ?? 0),
		'post_type'=> (string) ($entry['post_type'] ?? ''),
		'embed_type'=> (string) ($entry['embed_type'] ?? ''),
		'original_content' => wp_json_encode($entry['original_content'] ?? NULL),
		'new_content'      => wp_json_encode($entry['new_content'] ?? NULL),
		'message'  => mb_substr((string) ($entry['message'] ?? ''), 0, 1000),
	]);
	network_activity_log('remediation_' . $action, sprintf(__('Content remediation %1$s for post #%2$d.', 'penn-onetrust'), $action, (int) ($entry['post_id'] ?? 0)), [
		'post_id' => (int) ($entry['post_id'] ?? 0),
		'post_type' => (string) ($entry['post_type'] ?? ''),
		'embed_type' => (string) ($entry['embed_type'] ?? ''),
	]);
	return $id;
}

function network_activity_log_table(): string {
	global $wpdb;
	return $wpdb->base_prefix . 'penn_onetrust_network_activity';
}

function local_activity_log_table(): string {
	global $wpdb;
	return $wpdb->prefix . 'penn_onetrust_activity';
}

function network_activity_default_retention_policies(): array {
	return [
		['id' => 'standard', 'name' => __('Standard operational record', 'penn-onetrust'), 'days' => 365, 'source' => 'preset'],
		['id' => 'hipaa', 'name' => __('HIPAA documentation', 'penn-onetrust'), 'days' => 2190, 'source' => 'preset'],
		['id' => 'financial', 'name' => __('Financial/SOX-style record', 'penn-onetrust'), 'days' => 2555, 'source' => 'preset'],
		['id' => 'pci_dss', 'name' => __('PCI DSS audit history', 'penn-onetrust'), 'days' => 365, 'source' => 'preset'],
		['id' => 'indefinite', 'name' => __('Keep indefinitely', 'penn-onetrust'), 'days' => 0, 'source' => 'preset'],
	];
}

function local_activity_retention_policies(): array {
	$stored = get_option('penn_onetrust_activity_retention_policies', []);
	return is_array($stored) && $stored !== [] ? array_values($stored) : network_activity_default_retention_policies();
}

function local_activity_options(): array {
	$stored = (array) get_option('penn_onetrust_activity', []);
	$policies = local_activity_retention_policies();
	$policyId = sanitize_key($stored['policy_id'] ?? 'standard');
	foreach ($policies as $policy) {
		if (($policy['id'] ?? '') === $policyId) {
			return ['policy_id' => $policyId, 'retention_days' => (int) $policy['days']];
		}
	}
	$policy = $policies[0];
	return ['policy_id' => (string) $policy['id'], 'retention_days' => (int) $policy['days']];
}

function network_activity_retention_policies(): array {
	$stored = get_site_option('penn_onetrust_log_retention_policies', []);
	return is_array($stored) && $stored !== [] ? array_values($stored) : network_activity_default_retention_policies();
}

function network_activity_options(): array {
	$stored = (array) get_site_option('penn_onetrust_network_activity', []);
	$policies = network_activity_retention_policies();
	$policyId = sanitize_key($stored['policy_id'] ?? $stored['retention_preset'] ?? 'standard');
	foreach ($policies as $policy) {
		if (($policy['id'] ?? '') === $policyId) {
			return ['policy_id' => $policyId, 'retention_days' => (int) $policy['days']];
		}
	}
	$policy = $policies[0];
	return ['policy_id' => (string) $policy['id'], 'retention_days' => (int) $policy['days']];
}

function network_activity_log(string $action, string $summary, array $details = []): int {
	global $wpdb;
	if (!is_multisite()) {
		unset($details['site_id']);
		return (int) $wpdb->insert(local_activity_log_table(), [
			'created' => time(),
			'user_id' => get_current_user_id(),
			'action' => sanitize_key($action),
			'summary' => mb_substr(sanitize_text_field($summary), 0, 1000),
			'details' => wp_json_encode($details),
		]);
	}
	$siteId = array_key_exists('site_id', $details) ? max(0, (int) $details['site_id']) : get_current_blog_id();
	unset($details['site_id']);
	return (int) $wpdb->insert(network_activity_log_table(), [
		'created' => time(),
		'user_id' => get_current_user_id(),
		'site_id' => $siteId,
		'action' => sanitize_key($action),
		'summary' => mb_substr(sanitize_text_field($summary), 0, 1000),
		'details' => wp_json_encode($details),
	]);
}

function network_activity_setting_changes(array $before, array $after): array {
	$changes = [];
	foreach (array_unique(array_merge(array_keys($before), array_keys($after))) as $key) {
		$old = $before[$key] ?? NULL;
		$new = $after[$key] ?? NULL;
		if ($old !== $new) {
			$changes[$key] = ['from' => $old, 'to' => $new];
		}
	}
	return $changes;
}

function provision_network_activity_log(): void {
	if (!is_multisite()) {
		return;
	}
	global $wpdb;
	require_once ABSPATH . 'wp-admin/includes/upgrade.php';
	dbDelta('CREATE TABLE ' . network_activity_log_table() . " (
		id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
		created BIGINT UNSIGNED NOT NULL DEFAULT 0,
		user_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
		site_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
		action VARCHAR(64) NOT NULL DEFAULT '',
		summary TEXT NULL,
		details LONGTEXT NULL,
		PRIMARY KEY  (id),
		KEY created (created),
		KEY user_id (user_id),
		KEY site_id (site_id),
		KEY action (action)
	) " . $wpdb->get_charset_collate() . ';');
	update_site_option('penn_onetrust_network_activity_schema', NETWORK_ACTIVITY_SCHEMA_VERSION);
	if (!get_site_option('penn_onetrust_log_retention_policies', FALSE)) {
		$policies = network_activity_default_retention_policies();
		$legacy = (array) get_site_option('penn_onetrust_network_activity', []);
		if (($legacy['retention_preset'] ?? '') === 'custom') {
			$policies[] = [
				'id' => 'custom',
				'name' => sanitize_text_field($legacy['custom_policy_name'] ?? __('Custom policy', 'penn-onetrust')),
				'days' => max(1, (int) ($legacy['retention_days'] ?? 365)),
				'source' => 'custom',
			];
		}
		update_site_option('penn_onetrust_log_retention_policies', $policies);
	}
	if (!wp_next_scheduled('penn_onetrust_network_activity_purge')) {
		wp_schedule_event(time() + HOUR_IN_SECONDS, 'daily', 'penn_onetrust_network_activity_purge');
	}
}

function provision_local_activity_log(): void {
	if (is_multisite()) {
		return;
	}
	global $wpdb;
	require_once ABSPATH . 'wp-admin/includes/upgrade.php';
	dbDelta('CREATE TABLE ' . local_activity_log_table() . " (
		id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
		created BIGINT UNSIGNED NOT NULL DEFAULT 0,
		user_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
		action VARCHAR(64) NOT NULL DEFAULT '',
		summary TEXT NULL,
		details LONGTEXT NULL,
		PRIMARY KEY  (id),
		KEY created (created),
		KEY user_id (user_id),
		KEY action (action)
	) " . $wpdb->get_charset_collate() . ';');
	update_option('penn_onetrust_activity_schema', LOCAL_ACTIVITY_SCHEMA_VERSION, FALSE);
	if (!get_option('penn_onetrust_activity_retention_policies', FALSE)) {
		update_option('penn_onetrust_activity_retention_policies', network_activity_default_retention_policies(), FALSE);
	}
	if (!wp_next_scheduled('penn_onetrust_activity_purge')) {
		wp_schedule_event(time() + HOUR_IN_SECONDS, 'daily', 'penn_onetrust_activity_purge');
	}
}

/**
 * Clears known page caches when plugin output changes.
 */
function purge_page_cache(): void {
	if (function_exists('rocket_clean_domain')) {
		rocket_clean_domain();
	}
	elseif (has_action('litespeed_purge_all')) {
		do_action('litespeed_purge_all');
	}
	elseif (function_exists('w3tc_flush_all')) {
		w3tc_flush_all();
	}
	elseif (function_exists('wp_cache_clear_cache')) {
		wp_cache_clear_cache();
	}
	do_action('penn_onetrust_purge_page_cache');
}

/**
 * Registers a fallback location for themes without a footer navigation area.
 */
add_action('after_setup_theme', static function (): void {
	register_nav_menu(FALLBACK_FOOTER_MENU_LOCATION, __('Penn Footer Compliance', 'penn-onetrust'));
}, 20);

add_filter('manage_nav-menus_columns', static function (array $columns): array {
	$columns['css-classes'] = __('CSS Classes', 'penn-onetrust');
	return $columns;
});

add_filter('get_user_option_managenav-menuscolumnshidden', static function ($hidden): array {
	$hidden = is_array($hidden) ? $hidden : [];
	return array_values(array_diff($hidden, ['css-classes']));
});

add_filter('nav_menu_css_class', static function (array $classes, $menuItem): array {
	if (!footer_menu_injection_enabled() || !footer_menu_item_is_cookie((int) $menuItem->ID)) {
		return $classes;
	}
	return array_values(array_diff($classes, ['ot-sdk-show-settings']));
}, 10, 2);

add_filter('nav_menu_link_attributes', static function (array $attributes, $menuItem): array {
	if (!footer_menu_injection_enabled() || !footer_menu_item_is_cookie((int) $menuItem->ID)) {
		return $attributes;
	}
	$classes = preg_split('/\s+/', (string) ($attributes['class'] ?? ''), -1, PREG_SPLIT_NO_EMPTY);
	$classes[] = 'penn-onetrust-settings-trigger';
	$attributes['class'] = implode(' ', array_unique($classes));
	$attributes['data-penn-onetrust-settings-trigger'] = '';
	return $attributes;
}, 10, 2);

add_action('wp_enqueue_scripts', static function (): void {
	$scriptHandle = 'penn-onetrust-footer-compliance-trigger';
	wp_enqueue_style(
		'penn-onetrust-footer-compliance',
		plugins_url('assets/footer-compliance.css', __FILE__),
		[],
		'2.0.0'
	);
	wp_register_script($scriptHandle, FALSE, [], '2.0.0', TRUE);
	wp_enqueue_script($scriptHandle);
	wp_add_inline_script($scriptHandle, '
		document.addEventListener("click", function (event) {
			var trigger = event.target.closest(".penn-onetrust-settings-trigger");
			if (!trigger || !window.OneTrust || typeof window.OneTrust.ToggleInfoDisplay !== "function") {
				return;
			}
			event.preventDefault();
			window.OneTrust.ToggleInfoDisplay();
		});
	');
});

function footer_menu_location(): string {
	foreach (get_registered_nav_menus() as $location => $description) {
		if ($location === FALLBACK_FOOTER_MENU_LOCATION) {
			continue;
		}
		if (str_contains(strtolower($location . ' ' . $description), 'footer')) {
			return $location;
		}
	}
	return FALLBACK_FOOTER_MENU_LOCATION;
}

/**
 * Default links for a newly initialized menu. Administrators manage these
 * through Appearance > Menus after the first setup.
 */
function default_footer_compliance_items(): array {
	return [
		'privacy' => ['title' => __('Privacy Policy', 'penn-onetrust'), 'url' => 'https://www.upenn.edu/about/privacy-policy'],
		'nondiscrimination' => ['title' => __('Nondiscrimination', 'penn-onetrust'), 'url' => 'https://oeop.upenn.edu/resources/policies-handbooks-procedures'],
		'accessibility' => ['title' => __('Report accessibility issues and get help', 'penn-onetrust'), 'url' => 'https://accessibility.web-resources.upenn.edu/get-help'],
		'copyright' => ['title' => __('Report copyright infringement', 'penn-onetrust'), 'url' => 'https://www.upenn.edu/about/report-copyright-infringement'],
		'cookies' => ['title' => options()['cookie_button_label'], 'url' => '#', 'classes' => 'ot-sdk-show-settings'],
	];
}

function default_network_footer_compliance_items(): array {
	$items = [];
	foreach (default_footer_compliance_items() as $id => $item) {
		$items[] = [
			'id' => $id,
			'title' => $item['title'],
			'url' => $item['url'],
			'trigger_onetrust' => $id === 'cookies',
			'classes' => $item['classes'] ?? '',
		];
	}
	return $items;
}

function sanitize_network_footer_compliance_items(array $items): array {
	$clean = [];
	$usedIds = [];
	foreach ($items as $item) {
		$item = (array) $item;
		$title = sanitize_text_field($item['title'] ?? '');
		if ($title === '') {
			continue;
		}
		$id = sanitize_key($item['id'] ?? '');
		if ($id === '' || isset($usedIds[$id])) {
			$id = 'item_' . substr(md5(wp_generate_uuid4()), 0, 12);
		}
		$usedIds[$id] = TRUE;
		$classes = trim(sanitize_text_field($item['classes'] ?? ''));
		$triggerOnetrust = !empty($item['trigger_onetrust']) || ($item['type'] ?? '') === 'cookies';
		if ($triggerOnetrust && !preg_match('/(^|\s)ot-sdk-show-settings(?=\s|$)/', $classes)) {
			$classes = trim($classes . ' ot-sdk-show-settings');
		}
		$clean[] = [
			'id' => $id,
			'title' => $title,
			'url' => esc_url_raw($item['url'] ?? ''),
			'trigger_onetrust' => $triggerOnetrust,
			'classes' => $classes,
		];
	}
	return $clean;
}

function network_footer_compliance_items(): array {
	$stored = get_site_option(NETWORK_FOOTER_MENU_ITEMS_OPTION, NULL);
	return is_array($stored) ? sanitize_network_footer_compliance_items($stored) : default_network_footer_compliance_items();
}

function footer_menu_item_key(int $menuItemId): string {
	$meta = (string) get_post_meta($menuItemId, MANAGED_FOOTER_MENU_META, TRUE);
	if (str_starts_with($meta, 'onetrust:')) {
		return substr($meta, strlen('onetrust:'));
	}
	return str_starts_with($meta, 'cookies:') ? substr($meta, strlen('cookies:')) : $meta;
}

function footer_menu_item_is_cookie(int $menuItemId): bool {
	$meta = (string) get_post_meta($menuItemId, MANAGED_FOOTER_MENU_META, TRUE);
	return $meta === 'onetrust' || str_starts_with($meta, 'onetrust:') || $meta === 'cookies' || str_starts_with($meta, 'cookies:');
}

function footer_menu_item_meta(array $item): string {
	return !empty($item['trigger_onetrust']) ? 'onetrust:' . $item['id'] : $item['id'];
}

function footer_compliance_menu_id(): int {
	$location = footer_menu_location();
	$locations = get_nav_menu_locations();
	if (!empty($locations[$location])) {
		return (int) $locations[$location];
	}
	$menu = wp_get_nav_menu_object(__('Penn Footer Compliance', 'penn-onetrust'));
	$menuId = $menu ? (int) $menu->term_id : (int) wp_create_nav_menu(__('Penn Footer Compliance', 'penn-onetrust'));
	if ($menuId > 0) {
		$locations[$location] = $menuId;
		set_theme_mod('nav_menu_locations', $locations);
	}
	return $menuId;
}

function banner_injection_enabled(): bool {
	return !empty(options()['banner_injection_enabled']);
}

function footer_menu_injection_enabled(): bool {
	return !empty(options()['footer_menu_injection_enabled']);
}

function reconcile_footer_compliance_menu(): void {
	if (!footer_menu_injection_enabled()) {
		return;
	}
	$menuId = footer_compliance_menu_id();
	if ($menuId <= 0 || get_term_meta($menuId, FOOTER_MENU_INITIALIZED_META, TRUE) !== '') {
		return;
	}
	synchronize_footer_compliance_menu(network_footer_compliance_items());
	update_term_meta($menuId, FOOTER_MENU_INITIALIZED_META, '1');
}

function footer_compliance_menu_items_snapshot(int $menuId): array {
	$items = [];
	foreach (wp_get_nav_menu_items($menuId, ['post_status' => 'any']) ?: [] as $menuItem) {
		$id = footer_menu_item_key((int) $menuItem->ID);
		if ($id === '') {
			continue;
		}
		$items[$id] = [
			'title' => $menuItem->title,
			'url' => $menuItem->url,
			'classes' => implode(' ', (array) $menuItem->classes),
			'trigger_onetrust' => footer_menu_item_is_cookie((int) $menuItem->ID),
		];
	}
	return $items;
}

function synchronize_footer_compliance_menu(array $items): array {
	if (!footer_menu_injection_enabled()) {
		return ['before' => [], 'after' => []];
	}
	$menuId = footer_compliance_menu_id();
	if ($menuId <= 0) {
		return ['before' => [], 'after' => []];
	}
	$items = sanitize_network_footer_compliance_items($items);
	$before = footer_compliance_menu_items_snapshot($menuId);
	$existing = [];
	foreach (wp_get_nav_menu_items($menuId, ['post_status' => 'any']) ?: [] as $menuItem) {
		$key = footer_menu_item_key((int) $menuItem->ID);
		if ($key !== '') {
			$existing[$key] = $menuItem;
		}
	}
	$desiredIds = array_column($items, 'id');
	foreach ($existing as $key => $menuItem) {
		if (!in_array($key, $desiredIds, TRUE)) {
			wp_delete_post((int) $menuItem->ID, TRUE);
		}
	}
	foreach ($items as $position => $item) {
		$updatedId = wp_update_nav_menu_item($menuId, isset($existing[$item['id']]) ? (int) $existing[$item['id']]->ID : 0, [
			'menu-item-title' => $item['title'],
			'menu-item-url' => $item['url'],
			'menu-item-status' => 'publish',
			'menu-item-type' => 'custom',
			'menu-item-classes' => $item['classes'],
			'menu-item-position' => $position + 1,
		]);
		if (!is_wp_error($updatedId)) {
			update_post_meta((int) $updatedId, MANAGED_FOOTER_MENU_META, footer_menu_item_meta($item));
		}
	}
	return ['before' => $before, 'after' => footer_compliance_menu_items_snapshot($menuId)];
}

function footer_compliance_menu_markup(): string {
	if (!footer_menu_injection_enabled()) {
		return '';
	}
	return (string) wp_nav_menu([
		'menu' => footer_compliance_menu_id(),
		'container' => 'nav',
		'container_class' => 'penn-onetrust-footer-compliance wp-block-navigation is-vertical is-layout-flex',
		'container_aria_label' => __('Footer compliance links', 'penn-onetrust'),
		'menu_class' => 'penn-onetrust-footer-compliance-list wp-block-navigation__container is-vertical wp-block-navigation',
		'fallback_cb' => FALSE,
		'echo' => FALSE,
	]);
}

add_action('init', static function (): void {
	$scriptHandle = 'penn-onetrust-footer-compliance-block';
	wp_register_script(
		$scriptHandle,
		FALSE,
		['wp-blocks', 'wp-element', 'wp-i18n', 'wp-server-side-render'],
		'2.0.0',
		TRUE
	);
	wp_add_inline_script($scriptHandle, (string) file_get_contents(__DIR__ . '/assets/footer-compliance-block.js'));
	register_block_type('penn-onetrust/footer-compliance', [
		'api_version' => 3,
		'editor_script' => $scriptHandle,
		'render_callback' => __NAMESPACE__ . '\\footer_compliance_menu_markup',
	]);
});

function provision_current_site(): void {
	global $wpdb;
	require_once ABSPATH . 'wp-admin/includes/upgrade.php';
	dbDelta('CREATE TABLE ' . log_table() . " (
		id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
		created BIGINT UNSIGNED NOT NULL DEFAULT 0,
		user_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
		action VARCHAR(32) NOT NULL DEFAULT '',
		post_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
		post_type VARCHAR(64) NOT NULL DEFAULT '',
		embed_type VARCHAR(64) NOT NULL DEFAULT '',
		original_content LONGTEXT NULL,
		new_content LONGTEXT NULL,
		message TEXT NULL,
		PRIMARY KEY  (id),
		KEY created (created),
		KEY action (action),
		KEY post (post_id)
	) " . $wpdb->get_charset_collate() . ';');

	if (!wp_next_scheduled('penn_onetrust_purge')) {
		wp_schedule_event(time() + HOUR_IN_SECONDS, 'daily', 'penn_onetrust_purge');
	}
	if (is_multisite()) {
		$site = site_options();
		$seed = wp_parse_args(network_options()['defaults'], default_options());
		$seeded = wp_parse_args($site, $seed);
		if ($seeded !== $site) {
			update_option('penn_onetrust', $seeded, FALSE);
		}
	}
	provision_local_activity_log();
	reconcile_footer_compliance_menu();
	purge_page_cache();
}

function deprovision_current_site(bool $dropLog = FALSE): void {
	wp_clear_scheduled_hook('penn_onetrust_purge');
	if (!is_multisite()) {
		wp_clear_scheduled_hook('penn_onetrust_activity_purge');
	}
	wp_clear_scheduled_hook('penn_onetrust_process_scan');
	wp_clear_scheduled_hook('penn_onetrust_process_apply');
	purge_page_cache();
	if ($dropLog) {
		global $wpdb;
		$wpdb->query('DROP TABLE IF EXISTS ' . log_table());
	}
}

function for_each_network_site(callable $callback): void {
	$offset = 0;
	$batchSize = 100;
	do {
		$siteIds = get_sites(['fields' => 'ids', 'number' => $batchSize, 'offset' => $offset]);
		foreach ($siteIds as $siteId) {
			switch_to_blog((int) $siteId);
			try {
				$callback((int) $siteId);
			}
			finally {
				restore_current_blog();
			}
		}
		$offset += count($siteIds);
	} while (count($siteIds) === $batchSize);
}

function is_network_active(): bool {
	if (!is_multisite()) {
		return FALSE;
	}
	$active = (array) get_site_option('active_sitewide_plugins', []);
	return isset($active[plugin_basename(__FILE__)]);
}

register_activation_hook(__FILE__, function (bool $networkWide): void {
	if ($networkWide && is_multisite()) {
		provision_network_activity_log();
		for_each_network_site(static fn() => provision_current_site());
		return;
	}
	provision_current_site();
});

register_deactivation_hook(__FILE__, function (bool $networkWide): void {
	if ($networkWide && is_multisite()) {
		wp_clear_scheduled_hook('penn_onetrust_network_activity_purge');
		for_each_network_site(static fn() => deprovision_current_site());
		return;
	}
	deprovision_current_site();
});

add_action('wp_initialize_site', function (\WP_Site $site): void {
	if (is_network_active()) {
		switch_to_blog($site->blog_id);
		try {
			provision_current_site();
		}
		finally {
			restore_current_blog();
		}
	}
});

add_action('wp_uninitialize_site', function (\WP_Site $site): void {
	if (is_network_active()) {
		switch_to_blog($site->blog_id);
		try {
			deprovision_current_site(TRUE);
		}
		finally {
			restore_current_blog();
		}
	}
});

add_action('admin_init', static function (): void {
	if (is_multisite() && (int) get_site_option('penn_onetrust_network_activity_schema', 0) !== NETWORK_ACTIVITY_SCHEMA_VERSION) {
		provision_network_activity_log();
	}
	if (!is_multisite() && (int) get_option('penn_onetrust_activity_schema', 0) !== LOCAL_ACTIVITY_SCHEMA_VERSION) {
		provision_local_activity_log();
	}
});

/**
 * Daily purge of old log entries.
 */
add_action('penn_onetrust_purge', function (): void {
	global $wpdb;
	$days = (int) options()['log_retention_days'];
	if ($days > 0) {
		$wpdb->query($wpdb->prepare('DELETE FROM ' . log_table() . ' WHERE created < %d', time() - $days * DAY_IN_SECONDS));
	}
});

add_action('penn_onetrust_network_activity_purge', function (): void {
	if (!is_multisite()) {
		return;
	}
	$days = (int) network_activity_options()['retention_days'];
	if ($days > 0) {
		global $wpdb;
		$wpdb->query($wpdb->prepare('DELETE FROM ' . network_activity_log_table() . ' WHERE created < %d', time() - $days * DAY_IN_SECONDS));
	}
});

add_action('penn_onetrust_activity_purge', function (): void {
	if (is_multisite()) {
		return;
	}
	$days = (int) local_activity_options()['retention_days'];
	if ($days > 0) {
		global $wpdb;
		$wpdb->query($wpdb->prepare('DELETE FROM ' . local_activity_log_table() . ' WHERE created < %d', time() - $days * DAY_IN_SECONDS));
	}
});

/**
 * Injects the OneTrust scripts at the earliest wp_head priority.
 *
 * Ordering caveat: wp_head runs where the theme calls it; scripts hard-coded
 * in header.php above wp_head() still load first. Use the "Verify head order"
 * button on the settings page or manual injection when that applies.
 */
add_action('wp_head', function (): void {
	$options = options();
	if (!banner_injection_enabled() || $options['script_injection'] !== 'plugin' || $options['domain_script'] === '') {
		return;
	}
	if ($options['skip_admin'] && is_admin()) {
		return;
	}
	if (is_request_excluded()) {
		return;
	}
	$guid = esc_attr($options['domain_script']);
	echo "\n<!-- OneTrust Cookies Consent Notice start for this site -->\n";
	echo '<script type="text/javascript" src="https://cdn.cookielaw.org/consent/' . $guid . '/OtAutoBlock.js"></script>' . "\n";
	echo '<script src="https://cdn.cookielaw.org/scripttemplates/otSDKStub.js" type="text/javascript" charset="UTF-8" data-domain-script="' . $guid . '"></script>' . "\n";
	echo '<script type="text/javascript">function OptanonWrapper() { }</script>' . "\n";
	echo "<!-- OneTrust Cookies Consent Notice end for this site -->\n";
}, -9999);

/**
 * Render-time remediation of post content (auto-fix mode only).
 *
 * Idempotent and cheap; a safety net until (and after) the bulk fixer runs.
 */
add_filter('the_content', function (string $content): string {
	$options = options();
	if ($options['mode'] !== 'auto_fix' || !$options['render_filter'] || is_feed()) {
		return $content;
	}
	$post = get_post();
	if ($post instanceof \WP_Post && is_post_excluded($post)) {
		return $content;
	}
	$result = engine()->remediateHtml($content, ['vimeo_dnt_value' => $options['vimeo_dnt_value']]);
	return $result->getHtml();
}, 9999);

/**
 * [penn_onetrust_cookie_settings] — the university-required footer link.
 */
add_shortcode('penn_onetrust_cookie_settings', function ($atts): string {
	$options = options();
	$label = $atts['label'] ?? $options['cookie_button_label'];
	return '<button type="button" class="ot-sdk-show-settings penn-onetrust-cookie-button">' . esc_html($label) . '</button>';
});

/**
 * Optional automatic footer button.
 */
if (is_admin() || wp_doing_cron()) {
	require_once __DIR__ . '/includes/admin.php';
}

if (is_admin() && is_multisite()) {
	require_once __DIR__ . '/includes/network-admin.php';
}
