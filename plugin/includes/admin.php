<?php
/**
 * Admin pages for the Penn OneTrust WordPress companion plugin.
 *
 * @package PennOnetrust
 */

namespace PennOnetrust\Admin;

defined('ABSPATH') || exit;

use function PennOnetrust\{default_options, engine, is_post_excluded, local_activity_log_table, local_activity_options, local_activity_retention_policies, log_action, log_table, network_activity_log, network_activity_setting_changes, network_footer_compliance_items, network_managed_option_keys, network_option_is_locked, options, purge_page_cache, sanitize_network_footer_compliance_items, site_options, synchronize_footer_compliance_menu};

const CAPABILITY = 'manage_options';
const SCAN_HOST_PATTERNS = [
	'%youtube.com/%', '%youtube-nocookie.com/%', '%youtu.be/%',
	'%player.vimeo.com%', '%vimeo.com/%',
	'%google.com/maps%', '%maps.googleapis.com%', '%maps.google.com%',
	'%wistia.com%', '%wistia.net%',
	'%box.com/embed%',
];
const JOB_MAX_RETRIES = 3;

/**
 * Registers pages, actions and assets.
 */
add_action('admin_menu', function (): void {
	add_menu_page(
		'Penn OneTrust Implementation & Remediation - General Settings',
		'Penn OneTrust',
		CAPABILITY,
		'penn-onetrust',
		__NAMESPACE__ . '\render_settings_page',
		'dashicons-shield',
		80
	);
	add_submenu_page(
		'penn-onetrust',
		'Penn OneTrust Implementation & Remediation - General Settings',
		'General Settings',
		CAPABILITY,
		'penn-onetrust',
		__NAMESPACE__ . '\render_settings_page'
	);
	$auditHook = add_submenu_page(
		'penn-onetrust',
		'Penn OneTrust Implementation & Remediation - Site Audit Log',
		'Site Audit Log',
		CAPABILITY,
		'penn-onetrust-audit',
		__NAMESPACE__ . '\render_audit_page'
	);
	add_action('load-' . $auditHook, static function (): void {
		add_screen_option('per_page', [
			'label' => __('Findings per page', 'penn-onetrust'),
			'default' => 20,
			'option' => 'penn_onetrust_audit_per_page',
		]);
	});
	if (!is_multisite()) {
		add_submenu_page(
			'penn-onetrust',
			__('Penn OneTrust Implementation & Remediation - Footer Compliance Links', 'penn-onetrust'),
			__('Footer Compliance Links', 'penn-onetrust'),
			CAPABILITY,
			'penn-onetrust-footer-menu',
			__NAMESPACE__ . '\\render_footer_menu_page'
		);
		$activityHook = add_submenu_page(
			'penn-onetrust',
			__('Penn OneTrust Implementation & Remediation - Activity Log', 'penn-onetrust'),
			__('Activity Log', 'penn-onetrust'),
			CAPABILITY,
			'penn-onetrust-activity',
			__NAMESPACE__ . '\\render_activity_page'
		);
		add_action('load-' . $activityHook, static function (): void {
			add_screen_option('per_page', ['label' => __('Activity entries per page', 'penn-onetrust'), 'default' => 25, 'option' => 'penn_onetrust_activity_per_page']);
		});
		$retentionHook = add_submenu_page(
			'penn-onetrust',
			__('Penn OneTrust Implementation & Remediation - Log Retention Policies', 'penn-onetrust'),
			__('Log Retention Policies', 'penn-onetrust'),
			CAPABILITY,
			'penn-onetrust-retention',
			__NAMESPACE__ . '\\render_retention_page'
		);
		add_action('load-' . $retentionHook, static function (): void {
			add_screen_option('per_page', ['label' => __('Policies per page', 'penn-onetrust'), 'default' => 20, 'option' => 'penn_onetrust_retention_per_page']);
		});
	}
});

add_action('admin_enqueue_scripts', function (string $hook): void {
	if (str_contains($hook, 'penn-onetrust')) {
		// plugins_url() needs a file path inside the plugin folder; passing the
		// bare directory drops the folder from the URL (assets 404 -> unstyled).
		$css = dirname(__DIR__) . '/assets/admin.css';
		$version = file_exists($css) ? (string) filemtime($css) : NULL;
		wp_enqueue_style('penn-onetrust-admin', plugins_url('assets/admin.css', dirname(__DIR__) . '/penn-onetrust.php'), [], $version);
		wp_add_inline_style('penn-onetrust-admin', '.penn-onetrust-network-lock{display:inline-flex;align-items:center;gap:.5rem;position:relative;cursor:pointer}.penn-onetrust-network-lock>input{block-size:1px;inline-size:1px;margin:-1px;opacity:0;overflow:hidden;position:absolute}.penn-onetrust-network-lock__track{align-items:center;background:#8c8f94;border-radius:999px;box-sizing:border-box;display:inline-flex;height:20px;padding:2px;transition:background .15s ease;width:36px}.penn-onetrust-network-lock__thumb{background:#fff;border-radius:50%;box-shadow:0 1px 2px rgba(0,0,0,.28);height:16px;transition:transform .15s ease;width:16px}.penn-onetrust-network-lock>input:checked+.penn-onetrust-network-lock__track{background:#00a32a}.penn-onetrust-network-lock>input:checked+.penn-onetrust-network-lock__track .penn-onetrust-network-lock__thumb{transform:translateX(16px)}.penn-onetrust-network-lock>input:focus-visible+.penn-onetrust-network-lock__track{box-shadow:0 0 0 2px #fff,0 0 0 4px #2271b1}');
	}
});

/**
 * Registers the admin-post handlers.
 */
foreach (['save_settings', 'save_footer_menu', 'scan', 'apply', 'retry_job', 'rollback', 'export', 'verify', 'bulk_findings', 'finding_action', 'save_retention_policy', 'set_retention_policy', 'delete_retention_policies', 'export_activity', 'bulk_activity'] as $action) {
	add_action('admin_post_penn_onetrust_' . $action, __NAMESPACE__ . '\handle_' . $action);
}
add_filter('set-screen-option', static function ($status, string $option, $value) {
	if (in_array($option, ['penn_onetrust_audit_per_page', 'penn_onetrust_activity_per_page', 'penn_onetrust_retention_per_page'], TRUE)) {
		return max(1, min(999, (int) $value));
	}
	return $status;
}, 10, 3);
add_action('penn_onetrust_process_scan', __NAMESPACE__ . '\\process_scan_job');
add_action('penn_onetrust_process_apply', __NAMESPACE__ . '\\process_apply_job');

/**
 * Guard shared by every handler.
 */
function guard(string $action): void {
	if (!current_user_can(CAPABILITY)) {
		wp_die('You are not allowed to do that.');
	}
	check_admin_referer('penn_onetrust_' . $action);
}

function audit_url(array $args = []): string {
	return add_query_arg($args, admin_url('admin.php?page=penn-onetrust-audit'));
}

function footer_menu_url(array $args = []): string {
	return add_query_arg($args, admin_url('admin.php?page=penn-onetrust-footer-menu'));
}

/**
 * Scannable post types: posts, pages and public custom post types.
 *
 * @return string[]
 */
function scannable_post_types(): array {
	$types = ['post', 'page'];
	foreach (get_post_types(['public' => TRUE, '_builtin' => FALSE], 'objects') as $type) {
		if (!empty($type->show_ui)) {
			$types[] = $type->name;
		}
	}
	return $types;
}

/**
 * Finds candidate posts whose content matches any embed host.
 *
 * @return int[] Post IDs.
 */
function candidate_post_ids(): array {
	global $wpdb;
	$types = scannable_post_types();
	$placeholders_types = implode(',', array_fill(0, count($types), '%s'));
	$where = [];
	$params = array_values($types);
	foreach (SCAN_HOST_PATTERNS as $pattern) {
		$where[] = 'post_content LIKE %s';
		$params[] = $pattern;
	}
	$excludedIds = array_values(array_filter(array_map('intval', (array) options()['excluded_post_ids'])));
	$excludedSql = '';
	if ($excludedIds !== []) {
		$excludedSql = ' AND ID NOT IN (' . implode(',', array_fill(0, count($excludedIds), '%d')) . ')';
		$params = array_merge($params, $excludedIds);
	}
	$sql = 'SELECT ID FROM ' . $wpdb->posts . '
		WHERE post_type IN (' . $placeholders_types . ')
		AND post_status NOT IN (\'trash\',\'auto-draft\')
		AND (' . implode(' OR ', $where) . ')' . $excludedSql . '
		ORDER BY ID ASC';
	return array_map('intval', $wpdb->get_col($wpdb->prepare($sql, $params)));
}

/**
 * Posts/pages offered in the exclusion picker.
 *
 * @return \WP_Post[]
 */
function excludable_posts(): array {
	return get_posts([
		'post_type' => scannable_post_types(),
		'post_status' => ['publish', 'private', 'draft', 'pending'],
		'numberposts' => 500,
		'orderby' => 'title',
		'order' => 'ASC',
		'suppress_filters' => TRUE,
	]);
}

/**
 * Runs a scan or preview and stores the report rows.
 *
 * @return array{rows: array[], totals: array, posts: int}
 */
function run_scan(bool $preview): array {
	$options = options();
	$engine = engine();
	$rows = [];
	$totals = ['fixable' => 0, 'manual' => 0, 'compliant' => 0, 'severity' => ['breaks_content' => 0, 'may_break_workflow' => 0, 'needs_review' => 0]];
	$posts = 0;

	foreach (array_chunk(candidate_post_ids(), 50) as $chunk) {
		foreach (get_posts(['include' => $chunk, 'post_type' => 'any', 'post_status' => 'any', 'numberposts' => -1, 'suppress_filters' => TRUE]) as $post) {
			if (is_post_excluded($post)) {
				continue;
			}
			$posts++;
			if (trim((string) $post->post_content) === '') {
				continue;
			}
			// Preview changes: chain the auto-fix handlers over this content.
			$previewChanges = $preview ? $engine->remediateHtml((string) $post->post_content, ['vimeo_dnt_value' => $options['vimeo_dnt_value']])->getChanges() : [];
			$attached = FALSE;

			foreach ($engine->detect((string) $post->post_content) as $finding) {
				$totals[$finding->status] = ($totals[$finding->status] ?? 0) + 1;
				if ($finding->status === 'manual' && isset($totals['severity'][$finding->severity])) {
					$totals['severity'][$finding->severity]++;
				}
				$row = [
					'post_id' => $post->ID,
					'post_type' => $post->post_type,
					'title' => get_the_title($post),
					'embed_type' => $finding->embedType,
					'status' => $finding->status,
					'severity' => $finding->severity,
					'url' => $finding->url,
					'detail' => $finding->detail,
					'suggestion' => $finding->suggestion,
				];
				if (!$attached && $finding->isFixable() && $previewChanges !== []) {
					$row['preview_changes'] = $previewChanges;
					$attached = TRUE;
				}
				$rows[] = $row;
			}
		}
	}

	update_option('penn_onetrust_last_scan', [
		'kind' => $preview ? 'preview' : 'scan',
		'time' => time(),
		'posts' => $posts,
		'totals' => $totals,
		'rows' => array_slice($rows, 0, 5000),
		'truncated' => count($rows) > 5000,
	], FALSE);

	return ['rows' => $rows, 'totals' => $totals, 'posts' => $posts];
}

/**
 * Applies all safe fixes to candidate posts.
 *
 * @return array{posts: int, changes: int}
 */
function apply_fixes(): array {
	$options = options();
	$engine = engine();
	$posts = 0;
	$changes = 0;

	foreach (array_chunk(candidate_post_ids(), 50) as $chunk) {
		foreach (get_posts(['include' => $chunk, 'post_type' => 'any', 'post_status' => 'any', 'numberposts' => -1, 'suppress_filters' => TRUE]) as $post) {
			if (is_post_excluded($post)) {
				continue;
			}
			$original = (string) $post->post_content;
			$result = $engine->remediateHtml($original, ['vimeo_dnt_value' => $options['vimeo_dnt_value']]);
			if (!$result->hasChanges()) {
				continue;
			}
			$updated = wp_update_post([
				'ID' => $post->ID,
				'post_content' => $result->getHtml(),
			], TRUE);
			if (is_wp_error($updated)) {
				continue;
			}
			$posts++;
			$changes += count($result->getChanges());
			log_action('fixed', [
				'post_id' => $post->ID,
				'post_type' => $post->post_type,
				'embed_type' => implode(', ', array_unique(array_column($result->getChanges(), 'embed_type'))),
				'original_content' => $original,
				'new_content' => $result->getHtml(),
				'message' => implode("\n", array_map(static fn($c) => $c['embed_type'] . ': ' . $c['from'] . ' → ' . $c['to'], $result->getChanges())),
			]);
		}
	}
	return ['posts' => $posts, 'changes' => $changes];
}

function schedule_job(string $hook, int $delay = 1): void {
	wp_clear_scheduled_hook($hook);
	wp_schedule_single_event(time() + max(1, $delay), $hook);
}

function process_job_with_retries(string $option, string $hook, callable $processor): void {
	$job = (array) get_option($option, []);
	if (empty($job['ids']) || ($job['status'] ?? '') === 'failed') {
		return;
	}
	$job['status'] = 'running';
	$job['started_at'] = time();
	$job['updated_at'] = time();
	update_option($option, $job, FALSE);
	try {
		$processor();
	}
	catch (\Throwable $error) {
		$retries = (int) ($job['retries'] ?? 0);
		$job['last_error'] = [
			'message' => sanitize_text_field(wp_strip_all_tags($error->getMessage())),
			'type' => get_class($error),
			'time' => time(),
		];
		$job['updated_at'] = time();
		$jobType = $option === 'penn_onetrust_scan_job' ? 'scan' : 'apply';
		if ($retries < JOB_MAX_RETRIES) {
			$job['retries'] = $retries + 1;
			$job['status'] = 'retrying';
			update_option($option, $job, FALSE);
			schedule_job($hook, MINUTE_IN_SECONDS * $job['retries']);
			network_activity_log($jobType . '_job_retry_scheduled', sprintf(__('Retrying the %1$s job (attempt %2$d of %3$d).', 'penn-onetrust'), $jobType, $job['retries'], JOB_MAX_RETRIES), ['attempt' => $job['retries'], 'error' => $job['last_error']]);
			return;
		}
		$job['status'] = 'failed';
		$job['failed_at'] = time();
		update_option($option, $job, FALSE);
		network_activity_log($jobType . '_job_failed', sprintf(__('The %s job failed after all automatic retries.', 'penn-onetrust'), $jobType), ['attempts' => $retries, 'error' => $job['last_error']]);
	}
}

function queue_scan_job(bool $preview, array $postIds = []): void {
	$ids = candidate_post_ids();
	if ($postIds !== []) {
		$ids = array_values(array_intersect($ids, array_map('intval', $postIds)));
	}
	if ($ids === []) {
		update_option('penn_onetrust_last_scan', ['kind' => $preview ? 'preview' : 'scan', 'time' => time(), 'posts' => 0, 'totals' => ['fixable' => 0, 'manual' => 0, 'compliant' => 0, 'severity' => ['breaks_content' => 0, 'may_break_workflow' => 0, 'needs_review' => 0]], 'rows' => [], 'truncated' => FALSE], FALSE);
		network_activity_log($preview ? 'preview_requested' : 'scan_requested', __('Requested a content audit with no matching posts.', 'penn-onetrust'));
		return;
	}
	update_option('penn_onetrust_scan_job', [
		'kind' => $preview ? 'preview' : 'scan',
		'ids' => $ids,
		'offset' => 0,
		'status' => 'queued',
		'created_at' => time(),
		'updated_at' => time(),
		'retries' => 0,
		'posts' => 0,
		'rows' => [],
		'totals' => ['fixable' => 0, 'manual' => 0, 'compliant' => 0, 'severity' => ['breaks_content' => 0, 'may_break_workflow' => 0, 'needs_review' => 0]],
		'truncated' => FALSE,
	], FALSE);
	schedule_job('penn_onetrust_process_scan');
	if (count($ids) <= 50) {
		process_scan_job();
	}
	network_activity_log($preview ? 'preview_requested' : 'scan_requested', sprintf(__('Queued a content audit for %d post(s).', 'penn-onetrust'), count($ids)), ['post_count' => count($ids)]);
}

function process_scan_job_batch(): void {
	$job = (array) get_option('penn_onetrust_scan_job', []);
	if (empty($job['ids'])) {
		return;
	}
	$options = options();
	$engine = engine();
	$ids = array_slice($job['ids'], (int) $job['offset'], 50);
	foreach (get_posts(['include' => $ids, 'post_type' => 'any', 'post_status' => 'any', 'numberposts' => -1, 'suppress_filters' => TRUE]) as $post) {
		if (is_post_excluded($post)) {
			continue;
		}
		$job['posts']++;
		if (trim((string) $post->post_content) === '') {
			continue;
		}
		$previewChanges = $job['kind'] === 'preview' ? $engine->remediateHtml((string) $post->post_content, ['vimeo_dnt_value' => $options['vimeo_dnt_value']])->getChanges() : [];
		$attached = FALSE;
		foreach ($engine->detect((string) $post->post_content) as $finding) {
			$job['totals'][$finding->status] = ($job['totals'][$finding->status] ?? 0) + 1;
			if ($finding->status === 'manual' && isset($job['totals']['severity'][$finding->severity])) {
				$job['totals']['severity'][$finding->severity]++;
			}
			if (count($job['rows']) >= 5000) {
				$job['truncated'] = TRUE;
				continue;
			}
			$row = ['post_id' => $post->ID, 'post_type' => $post->post_type, 'title' => get_the_title($post), 'embed_type' => $finding->embedType, 'status' => $finding->status, 'severity' => $finding->severity, 'url' => $finding->url, 'detail' => $finding->detail, 'suggestion' => $finding->suggestion];
			if (!$attached && $finding->isFixable() && $previewChanges !== []) {
				$row['preview_changes'] = $previewChanges;
				$attached = TRUE;
			}
			$job['rows'][] = $row;
		}
	}
	$job['offset'] += count($ids);
	if ($job['offset'] < count($job['ids'])) {
		$job['status'] = 'queued';
		$job['updated_at'] = time();
		update_option('penn_onetrust_scan_job', $job, FALSE);
		schedule_job('penn_onetrust_process_scan');
		return;
	}
	update_option('penn_onetrust_last_scan', ['kind' => $job['kind'], 'time' => time(), 'posts' => $job['posts'], 'totals' => $job['totals'], 'rows' => $job['rows'], 'truncated' => $job['truncated']], FALSE);
	delete_option('penn_onetrust_scan_job');
	network_activity_log('scan_job_completed', sprintf(__('Completed the %1$s job for %2$d post(s).', 'penn-onetrust'), $job['kind'], $job['posts']), ['post_count' => $job['posts'], 'retries' => (int) ($job['retries'] ?? 0)]);
}

function process_scan_job(): void {
	process_job_with_retries('penn_onetrust_scan_job', 'penn_onetrust_process_scan', __NAMESPACE__ . '\\process_scan_job_batch');
}

function queue_apply_job(array $postIds = []): void {
	$ids = candidate_post_ids();
	if ($postIds !== []) {
		$ids = array_values(array_intersect($ids, array_map('intval', $postIds)));
	}
	if ($ids === []) {
		update_option('penn_onetrust_last_apply', ['time' => time(), 'posts' => 0, 'changes' => 0], FALSE);
		network_activity_log('fix_requested', __('Requested safe remediation with no matching posts.', 'penn-onetrust'));
		return;
	}
	update_option('penn_onetrust_apply_job', ['ids' => $ids, 'offset' => 0, 'status' => 'queued', 'created_at' => time(), 'updated_at' => time(), 'retries' => 0, 'posts' => 0, 'changes' => 0], FALSE);
	schedule_job('penn_onetrust_process_apply');
	network_activity_log('fix_requested', sprintf(__('Queued safe remediation for %d post(s).', 'penn-onetrust'), count($ids)), ['post_count' => count($ids)]);
}

function process_apply_job_batch(): void {
	$job = (array) get_option('penn_onetrust_apply_job', []);
	if (empty($job['ids'])) {
		return;
	}
	$options = options();
	$engine = engine();
	$ids = array_slice($job['ids'], (int) $job['offset'], 50);
	foreach (get_posts(['include' => $ids, 'post_type' => 'any', 'post_status' => 'any', 'numberposts' => -1, 'suppress_filters' => TRUE]) as $post) {
		if (is_post_excluded($post)) {
			continue;
		}
		$original = (string) $post->post_content;
		$result = $engine->remediateHtml($original, ['vimeo_dnt_value' => $options['vimeo_dnt_value']]);
		if (!$result->hasChanges()) {
			continue;
		}
		$updated = wp_update_post(['ID' => $post->ID, 'post_content' => $result->getHtml()], TRUE);
		if (is_wp_error($updated)) {
			throw new \RuntimeException($updated->get_error_message());
		}
		$job['posts']++;
		$job['changes'] += count($result->getChanges());
		log_action('fixed', ['post_id' => $post->ID, 'post_type' => $post->post_type, 'embed_type' => implode(', ', array_unique(array_column($result->getChanges(), 'embed_type'))), 'original_content' => $original, 'new_content' => $result->getHtml(), 'message' => implode("\n", array_map(static fn($change) => $change['embed_type'] . ': ' . $change['from'] . ' → ' . $change['to'], $result->getChanges()))]);
	}
	$job['offset'] += count($ids);
	if ($job['offset'] < count($job['ids'])) {
		$job['status'] = 'queued';
		$job['updated_at'] = time();
		update_option('penn_onetrust_apply_job', $job, FALSE);
		schedule_job('penn_onetrust_process_apply');
		return;
	}
	update_option('penn_onetrust_last_apply', ['time' => time(), 'posts' => $job['posts'], 'changes' => $job['changes']], FALSE);
	delete_option('penn_onetrust_apply_job');
	network_activity_log('apply_job_completed', sprintf(__('Completed the safe remediation job for %1$d post(s) and %2$d change(s).', 'penn-onetrust'), $job['posts'], $job['changes']), ['post_count' => $job['posts'], 'change_count' => $job['changes'], 'retries' => (int) ($job['retries'] ?? 0)]);
}

function process_apply_job(): void {
	process_job_with_retries('penn_onetrust_apply_job', 'penn_onetrust_process_apply', __NAMESPACE__ . '\\process_apply_job_batch');
}

// ---------------------------------------------------------------------------
// admin-post handlers.
// ---------------------------------------------------------------------------

/**
 * Saves settings.
 */
function handle_save_settings(): void {
	guard('save_settings');
	$before = site_options();
	$defaults = \PennOnetrust\default_options();
	$incoming = wp_unslash($_POST['penn_onetrust'] ?? []);
	$clean = [
		'domain_script' => trim(sanitize_text_field($incoming['domain_script'] ?? '')),
		'script_injection' => in_array($incoming['script_injection'] ?? '', ['plugin', 'manual'], TRUE) ? $incoming['script_injection'] : 'plugin',
		'banner_injection_enabled' => !empty($incoming['banner_injection_enabled']),
		'footer_menu_injection_enabled' => !empty($incoming['footer_menu_injection_enabled']),
		'mode' => in_array($incoming['mode'] ?? '', ['report_only', 'auto_fix'], TRUE) ? $incoming['mode'] : 'report_only',
		'vimeo_dnt_value' => in_array($incoming['vimeo_dnt_value'] ?? '', ['1', 'true'], TRUE) ? $incoming['vimeo_dnt_value'] : '1',
		'skip_admin' => !empty($incoming['skip_admin']),
		'cookie_button_label' => sanitize_text_field($incoming['cookie_button_label'] ?? $defaults['cookie_button_label']),
		'render_filter' => !empty($incoming['render_filter']),
		'log_retention_days' => max(0, (int) ($incoming['log_retention_days'] ?? $defaults['log_retention_days'])),
		'excluded_paths' => array_values(array_filter(array_map(
			static fn($path) => sanitize_text_field(trim((string) $path)),
			preg_split('/\r\n|\r|\n/', (string) ($incoming['excluded_paths'] ?? ''))
		))),
		'excluded_post_ids' => array_values(array_unique(array_filter(array_map('intval', (array) ($incoming['excluded_post_ids'] ?? []))))),
	];
	foreach (network_managed_option_keys() as $key) {
		if (network_option_is_locked($key)) {
			unset($clean[$key]);
		}
	}
	update_option('penn_onetrust', $clean, FALSE);
	$changes = network_activity_setting_changes($before, $clean);
	if ($changes !== []) {
		network_activity_log('site_settings_changed', __('Updated Penn OneTrust site settings.', 'penn-onetrust'), $changes);
	}
	if (is_multisite() && !empty($clean['footer_menu_injection_enabled']) && empty($before['footer_menu_injection_enabled'])) {
		\PennOnetrust\synchronize_footer_compliance_menu(\PennOnetrust\network_footer_compliance_items());
	}
	else {
		\PennOnetrust\reconcile_footer_compliance_menu();
	}
	purge_page_cache();
	wp_safe_redirect(add_query_arg('updated', '1', admin_url('options-general.php?page=penn-onetrust')));
	exit;
}

function handle_save_footer_menu(): void {
	guard('save_footer_menu');
	if (is_multisite()) {
		wp_die(__('Network footer links are managed in Network Admin.', 'penn-onetrust'));
	}
	$before = network_footer_compliance_items();
	$submitted = (array) wp_unslash($_POST['penn_onetrust_footer_menu_items'] ?? []);
	$submitted = array_values(array_filter($submitted, static fn($item) => empty($item['remove'])));
	$items = sanitize_network_footer_compliance_items($submitted);
	update_site_option(\PennOnetrust\NETWORK_FOOTER_MENU_ITEMS_OPTION, $items);
	synchronize_footer_compliance_menu($items);
	purge_page_cache();
	network_activity_log('footer_menu_updated', __('Updated the footer compliance links.', 'penn-onetrust'), ['items' => ['from' => $before, 'to' => $items]]);
	wp_safe_redirect(footer_menu_url(['updated' => 1]));
	exit;
}

/**
 * Runs a scan or preview.
 */
function handle_scan(): void {
	guard('scan');
	$preview = ($_REQUEST['kind'] ?? 'scan') === 'preview';
	queue_scan_job($preview);
	$job = (array) get_option('penn_onetrust_scan_job', []);
	if ($job === []) {
		$results = (array) get_option('penn_onetrust_last_scan', []);
		$totals = (array) ($results['totals'] ?? []);
		wp_safe_redirect(audit_url([
			$preview ? 'previewed' : 'scanned' => 1,
			'posts' => (int) ($results['posts'] ?? 0),
			'fixable' => (int) ($totals['fixable'] ?? 0),
			'manual' => (int) ($totals['manual'] ?? 0),
		]));
		exit;
	}
	wp_safe_redirect(audit_url([
		'queued' => $preview ? 'preview' : 'scan',
	]));
	exit;
}

/**
 * Applies fixes (auto-fix mode or explicit override).
 */
function handle_apply(): void {
	guard('apply');
	$options = options();
	if ($options['mode'] !== 'auto_fix' && empty($_POST['force'])) {
		wp_safe_redirect(audit_url(['error' => 'mode']));
		exit;
	}
	queue_apply_job();
	wp_safe_redirect(audit_url(['queued' => 'apply']));
	exit;
}

function handle_retry_job(): void {
	guard('retry_job');
	$jobType = sanitize_key($_POST['job_type'] ?? '');
	$jobs = [
		'scan' => ['option' => 'penn_onetrust_scan_job', 'hook' => 'penn_onetrust_process_scan'],
		'apply' => ['option' => 'penn_onetrust_apply_job', 'hook' => 'penn_onetrust_process_apply'],
	];
	if (!isset($jobs[$jobType])) {
		wp_safe_redirect(audit_url(['error' => 'invalid_job']));
		exit;
	}
	$job = (array) get_option($jobs[$jobType]['option'], []);
	if (($job['status'] ?? '') !== 'failed') {
		wp_safe_redirect(audit_url(['error' => 'job_not_failed']));
		exit;
	}
	$job['status'] = 'queued';
	$job['retries'] = 0;
	$job['updated_at'] = time();
	$job['manual_retries'] = (int) ($job['manual_retries'] ?? 0) + 1;
	update_option($jobs[$jobType]['option'], $job, FALSE);
	schedule_job($jobs[$jobType]['hook']);
	network_activity_log($jobType . '_job_manually_retried', sprintf(__('Manually retried the failed %s job.', 'penn-onetrust'), $jobType), ['manual_retries' => $job['manual_retries'], 'last_error' => $job['last_error'] ?? []]);
	wp_safe_redirect(audit_url(['job_retried' => $jobType]));
	exit;
}

/**
 * Rolls back one logged change.
 */
function handle_rollback(): void {
	guard('rollback');
	global $wpdb;
	$id = (int) ($_POST['log_id'] ?? 0);
	$row = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . log_table() . ' WHERE id = %d AND action = %s', $id, 'fixed'), ARRAY_A);
	$post = $row ? get_post((int) $row['post_id']) : NULL;
	$reason = NULL;

	if ($row === NULL || $post === NULL) {
		$reason = 'the post no longer exists';
	}
	else {
		$original = json_decode((string) $row['original_content'], TRUE);
		$new = json_decode((string) $row['new_content'], TRUE);
		if (!is_string($original)) {
			$reason = 'this entry has no stored original';
		}
		elseif ((string) $post->post_content !== $new) {
			$reason = 'the content was edited after the fix; restore it from the post revision history instead';
		}
		else {
			$updated = wp_update_post(['ID' => $post->ID, 'post_content' => $original], TRUE);
			if (is_wp_error($updated)) {
				$reason = $updated->get_error_message();
			}
			else {
			log_action('rolled_back', [
				'post_id' => $post->ID,
				'post_type' => $post->post_type,
				'embed_type' => $row['embed_type'],
				'original_content' => $new,
				'new_content' => $original,
				'message' => 'Rolled back log entry #' . $id . ': ' . $row['message'],
			]);
			}
		}
	}
	network_activity_log($reason ? 'rollback_failed' : 'rollback_completed', $reason ? sprintf(__('Could not roll back log entry #%d: %s', 'penn-onetrust'), $id, $reason) : sprintf(__('Rolled back remediation log entry #%d.', 'penn-onetrust'), $id), ['log_id' => $id]);
	wp_safe_redirect(audit_url($reason ? ['rollback_error' => rawurlencode($reason)] : ['rolled_back' => 1]));
	exit;
}

/**
 * Streams the CSV export.
 */
function handle_export(): void {
	guard('export');
	$results = get_option('penn_onetrust_last_scan', []);
	network_activity_log('audit_exported', __('Exported the current audit findings as CSV.', 'penn-onetrust'), ['finding_count' => count((array) ($results['rows'] ?? []))]);
	export_findings_report((array) ($results['rows'] ?? []));
}

function handle_bulk_findings(): void {
	guard('bulk_findings');
	process_selected_findings_action(sanitize_key($_POST['penn_onetrust_findings_bulk_action'] ?? ''), selected_finding_rows());
}

function handle_finding_action(): void {
	guard('finding_action');
	process_selected_findings_action(sanitize_key($_REQUEST['operation'] ?? ''), selected_finding_rows());
}

function process_selected_findings_action(string $action, array $rows): void {
	if ($rows === []) {
		wp_safe_redirect(audit_url(['error' => 'no_findings']));
		exit;
	}
	if (!in_array($action, ['scan', 'apply', 'export'], TRUE)) {
		wp_safe_redirect(audit_url(['error' => 'invalid_action']));
		exit;
	}
	if ($action === 'export') {
		network_activity_log('audit_exported', __('Exported selected audit findings as CSV.', 'penn-onetrust'), ['finding_count' => count($rows)]);
		export_findings_report($rows);
	}
	$postIds = array_values(array_unique(array_map('intval', array_column($rows, 'post_id'))));
	if ($action === 'scan') {
		queue_scan_job(FALSE, $postIds);
		wp_safe_redirect(audit_url(['queued' => 'scan', 'selected' => count($postIds)]));
		exit;
	}
	queue_apply_job($postIds);
	wp_safe_redirect(audit_url(['queued' => 'apply', 'selected' => count($postIds)]));
	exit;
}

function csv_cell($value): string {
	$value = (string) $value;
	return preg_match('/^[=+\-@]/', $value) ? "'" . $value : $value;
}

function remediation_guidance(): array {
	return [
		'fixable' => __('Safe automatic fixes rewrite YouTube embeds to youtube-nocookie.com and add the configured DNT parameter to Vimeo embeds. The original content and each change are recorded in the action log.', 'penn-onetrust'),
		'manual' => __('Google Maps, Wistia, Box, unsupported providers, and embeds that may affect forms or transactions are never changed automatically. Review the provider guidance and update the embed or consent configuration manually.', 'penn-onetrust'),
	];
}

function selected_finding_rows(): array {
	$requested = (array) ($_REQUEST['finding_indexes'] ?? []);
	if (isset($_REQUEST['finding_index'])) {
		$requested[] = $_REQUEST['finding_index'];
	}
	$indexes = array_values(array_unique(array_filter(array_map('intval', $requested), static fn(int $index): bool => $index >= 0)));
	$rows = (array) (get_option('penn_onetrust_last_scan', [])['rows'] ?? []);
	$selected = [];
	foreach ($indexes as $index) {
		if (isset($rows[$index]) && is_array($rows[$index])) {
			$selected[] = $rows[$index];
		}
	}
	return $selected;
}

function finding_action_url(string $operation, int $index): string {
	return wp_nonce_url(add_query_arg([
		'action' => 'penn_onetrust_finding_action',
		'operation' => $operation,
		'finding_index' => $index,
	], admin_url('admin-post.php')), 'penn_onetrust_finding_action');
}

function export_findings_report(array $rows): void {
	$guidance = remediation_guidance();
	nocache_headers();
	header('Content-Type: text/csv; charset=utf-8');
	header('Content-Disposition: attachment; filename="penn-onetrust-embed-audit.csv"');
	$out = fopen('php://output', 'w');
	fputcsv($out, ['post_id', 'post_type', 'title', 'embed_type', 'status', 'severity', 'url', 'detail', 'suggestion', 'automatic_remediation', 'manual_review_guidance'], ',', '"', '');
	foreach ($rows as $row) {
		$automatic = ($row['status'] ?? '') === 'fixable' ? $guidance['fixable'] : __('No automatic change will be made for this finding.', 'penn-onetrust');
		fputcsv($out, array_map(__NAMESPACE__ . '\\csv_cell', [
			$row['post_id'] ?? '',
			$row['post_type'] ?? '',
			$row['title'] ?? '',
			$row['embed_type'] ?? '',
			$row['status'] ?? '',
			$row['severity'] ?? '',
			$row['url'] ?? '',
			$row['detail'] ?? '',
			$row['suggestion'] ?? '',
			$automatic,
			$guidance['manual'],
		]), ',', '"', '');
	}
	fclose($out);
	exit;
}

if (!class_exists('\WP_List_Table')) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

class AuditFindingsListTable extends \WP_List_Table {
	private array $rows;
	private bool $canFix;

	public function __construct(array $rows, bool $canFix) {
		parent::__construct(['singular' => 'finding', 'plural' => 'findings', 'ajax' => FALSE]);
		$this->rows = $rows;
		$this->canFix = $canFix;
	}

	public function get_columns(): array {
		return [
			'cb' => '<input type="checkbox" />',
			'embed_type' => __('Embed', 'penn-onetrust'),
			'status' => __('Status', 'penn-onetrust'),
			'where' => __('Where', 'penn-onetrust'),
			'finding' => __('URL / detail', 'penn-onetrust'),
		];
	}

	protected function get_sortable_columns(): array {
		return [
			'embed_type' => ['embed_type', FALSE],
			'status' => ['status', FALSE],
			'where' => ['where', FALSE],
		];
	}

	protected function get_bulk_actions(): array {
		$actions = [
			'scan' => __('Re-scan selected content', 'penn-onetrust'),
			'export' => __('Export selected findings (CSV)', 'penn-onetrust'),
		];
		if ($this->canFix) {
			$actions['apply'] = __('Fix selected findings for me', 'penn-onetrust');
		}
		return $actions;
	}

	protected function display_tablenav($which): void {
		echo '<div class="tablenav ' . esc_attr($which) . '">';
		echo '<div class="alignleft actions bulkactions">';
		echo '<label for="penn-onetrust-findings-bulk-action-' . esc_attr($which) . '" class="screen-reader-text">' . esc_html__('Select bulk action', 'penn-onetrust') . '</label>';
		echo '<select name="penn_onetrust_findings_bulk_action" id="penn-onetrust-findings-bulk-action-' . esc_attr($which) . '"><option value="">' . esc_html__('Bulk actions', 'penn-onetrust') . '</option>';
			foreach ($this->get_bulk_actions() as $action => $label) {
				printf('<option value="%s">%s</option>', esc_attr($action), esc_html($label));
			}
		echo '</select>';
		submit_button(__('Apply', 'penn-onetrust'), 'action', 'penn_onetrust_apply_bulk_' . $which, FALSE);
		echo '</div>';
		$this->pagination($which);
		echo '<br class="clear" /></div>';
	}

	public function column_cb($row): string {
		return sprintf('<input type="checkbox" name="finding_indexes[]" value="%d" />', (int) $row['_index']);
	}

	public function column_embed_type($row): string {
		$actions = [
			'edit' => sprintf('<a href="%s">%s</a>', esc_url(get_edit_post_link((int) $row['post_id'])), esc_html__('Fix it yourself', 'penn-onetrust')),
			'scan' => sprintf('<a href="%s">%s</a>', esc_url(finding_action_url('scan', (int) $row['_index'])), esc_html__('Re-scan', 'penn-onetrust')),
			'export' => sprintf('<a href="%s">%s</a>', esc_url(finding_action_url('export', (int) $row['_index'])), esc_html__('Export CSV', 'penn-onetrust')),
		];
		if ($this->canFix && ($row['status'] ?? '') === 'fixable') {
			$actions['apply'] = sprintf('<a href="%s">%s</a>', esc_url(finding_action_url('apply', (int) $row['_index'])), esc_html__('Fix it for me', 'penn-onetrust'));
		}
		return sprintf('<strong>%s</strong>%s', esc_html($row['embed_type']), $this->row_actions($actions));
	}

	public function column_status($row): string {
		$labels = ['fixable' => __('Auto-fix available', 'penn-onetrust'), 'manual' => __('Needs attention', 'penn-onetrust'), 'compliant' => __('Already compliant', 'penn-onetrust')];
		$severity = ['breaks_content' => __('Breaks embedded content', 'penn-onetrust'), 'may_break_workflow' => __('May break a form or transaction', 'penn-onetrust'), 'needs_review' => __('Needs review', 'penn-onetrust')];
		$output = sprintf('<span class="penn-onetrust-chip penn-onetrust-chip--%s">%s</span>', esc_attr($row['status']), esc_html($labels[$row['status']] ?? $row['status']));
		if (!empty($row['severity']) && isset($severity[$row['severity']])) {
			$output .= sprintf('<div class="penn-onetrust-severity"><span class="penn-onetrust-chip penn-onetrust-chip--severity-%s">%s</span></div>', esc_attr($row['severity']), esc_html($severity[$row['severity']]));
		}
		return $output;
	}

	public function column_where($row): string {
		$edit = get_edit_post_link((int) $row['post_id']);
		return sprintf('%1$s<br><span class="penn-onetrust-where-meta">%2$s #%3$d%4$s</span>', esc_html($row['title'] ?: __('(no title)', 'penn-onetrust')), esc_html($row['post_type']), (int) $row['post_id'], $edit ? ' &middot; <a href="' . esc_url($edit) . '">' . esc_html__('Edit', 'penn-onetrust') . '</a>' : '');
	}

	public function column_finding($row): string {
		$output = '<span class="penn-onetrust-url">' . esc_html($row['url']) . '</span>';
		if (!empty($row['detail'])) {
			$output .= '<div class="penn-onetrust-detail">' . esc_html($row['detail']) . '</div>';
		}
		if (!empty($row['suggestion'])) {
			$output .= '<div class="penn-onetrust-suggestion">' . esc_html($row['suggestion']) . '</div>';
		}
		if (!empty($row['preview_changes'])) {
			$output .= '<details class="penn-onetrust-preview"><summary>' . esc_html__('Planned change', 'penn-onetrust') . '</summary><ul>';
			foreach ($row['preview_changes'] as $change) {
				$output .= '<li>' . esc_html($change['from']) . ' &rarr; ' . esc_html($change['to']) . '</li>';
			}
			$output .= '</ul></details>';
		}
		return $output;
	}

	public function no_items(): void {
		esc_html_e('No findings match the current search.', 'penn-onetrust');
	}

	public function prepare_items(): void {
		$this->_column_headers = [$this->get_columns(), [], $this->get_sortable_columns()];
		$search = sanitize_text_field(wp_unslash($_REQUEST['s'] ?? ''));
		$orderby = sanitize_key($_REQUEST['orderby'] ?? 'embed_type');
		$order = strtoupper(sanitize_key($_REQUEST['order'] ?? 'asc')) === 'DESC' ? 'DESC' : 'ASC';
		$rows = array_map(static function (array $row, int $index): array {
			$row['_index'] = $index;
			return $row;
		}, $this->rows, array_keys($this->rows));
		$rows = array_values(array_filter($rows, static function (array $row) use ($search): bool {
			return $search === '' || str_contains(strtolower(implode(' ', [$row['embed_type'], $row['status'], $row['title'], $row['url'], $row['detail']])), strtolower($search));
		}));
		usort($rows, static function (array $left, array $right) use ($orderby, $order): int {
			$comparison = match ($orderby) {
				'status' => strcasecmp($left['status'], $right['status']),
				'where' => strcasecmp($left['title'], $right['title']),
				default => strcasecmp($left['embed_type'], $right['embed_type']),
			};
			return $order === 'DESC' ? -$comparison : $comparison;
		});
		$perPage = $this->get_items_per_page('penn_onetrust_audit_per_page', 20);
		$this->items = array_slice($rows, ($this->get_pagenum() - 1) * $perPage, $perPage);
		$this->set_pagination_args(['total_items' => count($rows), 'per_page' => $perPage]);
	}
}

/**
 * Verifies the head script order on the site's home page.
 */
function handle_verify(): void {
	guard('verify');
	$response = wp_remote_get(home_url('/'), ['timeout' => 15]);
	$verdict = ['ok' => FALSE, 'first_script' => '', 'time' => time()];
	if (is_wp_error($response)) {
		$verdict['note'] = 'Could not fetch the home page: ' . $response->get_error_message();
	}
	else {
		$html = (string) wp_remote_retrieve_body($response);
		$head = preg_match('/<head\b.*<\/head>/is', $html, $m) ? $m[0] : '';
		if ($head !== '' && preg_match('/<script\b[^>]*>/i', $head, $tag)) {
			$verdict['first_script'] = $tag[0];
			$verdict['ok'] = stripos($tag[0], 'OtAutoBlock.js') !== FALSE;
		}
		else {
			$verdict['note'] = 'No scripts found in the head; the OneTrust snippet may be missing.';
		}
	}
	update_option('penn_onetrust_head_check', $verdict, FALSE);
	network_activity_log('head_order_verified', $verdict['ok'] ? __('Verified that the OneTrust script is first in the page head.', 'penn-onetrust') : __('Verified the page-head script order and found an issue.', 'penn-onetrust'), ['passed' => $verdict['ok']]);
	wp_safe_redirect(add_query_arg('verified', '1', admin_url('options-general.php?page=penn-onetrust')));
	exit;
}

// ---------------------------------------------------------------------------
# Rendering.
# ---------------------------------------------------------------------------

/**
 * Shared branded header for plugin pages.
 */
function render_header(string $title, string $subtitle, array $statuses = []): void {
	echo '<div class="penn-onetrust"><header class="penn-onetrust-hero"><div class="penn-onetrust-hero__main">';
	echo '<p class="penn-onetrust-hero__eyebrow">University of Pennsylvania</p>';
	echo '<h1 class="penn-onetrust-hero__title">' . esc_html($title) . '</h1>';
	echo '<p class="penn-onetrust-hero__sub">' . esc_html($subtitle) . '</p>';
	echo '</div></header>';
	if ($statuses) {
		echo '<div class="penn-onetrust-status">';
		foreach ($statuses as $status) {
			printf(
				'<div class="penn-onetrust-status__item penn-onetrust-status__item--%1$s"><span class="penn-onetrust-status__label">%2$s</span><span class="penn-onetrust-status__value">%3$s</span></div>',
				esc_attr($status['state']),
				esc_html($status['label']),
				esc_html($status['value'])
			);
		}
		echo '</div>';
	}
}

function render_footer_menu_item_row(int $index, array $item): void {
	$name = 'penn_onetrust_footer_menu_items[' . $index . ']';
	$title = (string) ($item['title'] ?? '');
	$url = (string) ($item['url'] ?? '');
	$classes = (string) ($item['classes'] ?? '');
	$trigger = !empty($item['trigger_onetrust']);
	echo '<tr>';
	echo '<td class="column-primary"><strong data-footer-display="title">' . esc_html($title) . '</strong><div class="row-actions"><span class="edit"><a href="#" class="penn-onetrust-edit-footer-menu-item">' . esc_html__('Edit', 'penn-onetrust') . '</a> | </span><span class="delete"><a href="#" class="penn-onetrust-delete-footer-menu-item">' . esc_html__('Delete', 'penn-onetrust') . '</a></span></div>';
	echo '<input type="hidden" data-footer-field="id" name="' . esc_attr($name . '[id]') . '" value="' . esc_attr($item['id'] ?? '') . '"><input type="hidden" data-footer-field="title" name="' . esc_attr($name . '[title]') . '" value="' . esc_attr($title) . '"><input type="hidden" data-footer-field="url" name="' . esc_attr($name . '[url]') . '" value="' . esc_attr($url) . '"><input type="hidden" data-footer-field="trigger_onetrust" name="' . esc_attr($name . '[trigger_onetrust]') . '" value="' . ($trigger ? '1' : '0') . '"><input type="hidden" data-footer-field="classes" name="' . esc_attr($name . '[classes]') . '" value="' . esc_attr($classes) . '"></td>';
	echo '<td data-footer-display="url">' . esc_html($url) . '</td>';
	echo '<td data-footer-display="classes">' . esc_html($classes) . '</td>';
	echo '</tr>';
}

function render_footer_menu_page(): void {
	if (is_multisite()) {
		wp_die(__('Network footer links are managed in Network Admin.', 'penn-onetrust'));
	}
	$items = network_footer_compliance_items();
	echo '<div class="wrap"><h1 class="wp-heading-inline">' . esc_html__('Footer Compliance Links', 'penn-onetrust') . '</h1><button type="button" class="page-title-action" id="penn-onetrust-add-footer-menu-item">' . esc_html__('Add New Link', 'penn-onetrust') . '</button><hr class="wp-header-end">';
	if (!empty($_GET['updated'])) {
		echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__('Footer compliance links saved.', 'penn-onetrust') . '</p></div>';
	}
	echo '<p>' . esc_html__('Manage the links rendered by the Footer Compliance Links block. Open OneTrust settings is independent of the URL, so URLs including # are kept exactly as entered.', 'penn-onetrust') . '</p>';
	echo '<form id="penn-onetrust-footer-menu-form" method="post" action="' . esc_url(admin_url('admin-post.php?action=penn_onetrust_save_footer_menu')) . '">';
	wp_nonce_field('penn_onetrust_save_footer_menu');
	echo '<table class="wp-list-table widefat fixed striped table-view-list" id="penn-onetrust-footer-menu-items"><thead><tr><th scope="col" class="manage-column column-primary">' . esc_html__('Link', 'penn-onetrust') . '</th><th scope="col" class="manage-column">' . esc_html__('URL', 'penn-onetrust') . '</th><th scope="col" class="manage-column">' . esc_html__('CSS Classes', 'penn-onetrust') . '</th></tr></thead><tbody>';
	foreach ($items as $index => $item) {
		render_footer_menu_item_row((int) $index, $item);
	}
	echo '</tbody></table>';
	submit_button(__('Save changes', 'penn-onetrust'));
	echo '</form>';
	echo '<dialog id="penn-onetrust-footer-menu-editor" class="penn-onetrust-footer-menu-dialog" aria-labelledby="penn-onetrust-footer-menu-editor-title"><form id="penn-onetrust-footer-menu-editor-form"><div class="penn-onetrust-footer-menu-dialog__content"><h2 id="penn-onetrust-footer-menu-editor-title">' . esc_html__('Add Footer Link', 'penn-onetrust') . '</h2><p><label for="penn-onetrust-footer-title">' . esc_html__('Link text', 'penn-onetrust') . '</label><input id="penn-onetrust-footer-title" class="regular-text" type="text" name="title" required></p><p><label for="penn-onetrust-footer-url">' . esc_html__('URL', 'penn-onetrust') . '</label><input id="penn-onetrust-footer-url" class="regular-text" type="text" name="url"></p><input type="checkbox" name="trigger_onetrust" value="1" style="display:none" aria-hidden="true" tabindex="-1"><p><label for="penn-onetrust-footer-classes">' . esc_html__('CSS Classes', 'penn-onetrust') . '</label><input id="penn-onetrust-footer-classes" class="regular-text" type="text" name="classes"></p><p class="submit"><button type="button" class="button" id="penn-onetrust-cancel-footer-menu-editor">' . esc_html__('Cancel', 'penn-onetrust') . '</button> <button type="submit" class="button button-primary" id="penn-onetrust-save-footer-menu-editor">' . esc_html__('Add Link', 'penn-onetrust') . '</button></p></div></form></dialog>';
	echo '<dialog id="penn-onetrust-footer-menu-delete-dialog" class="penn-onetrust-footer-menu-dialog" aria-labelledby="penn-onetrust-footer-menu-delete-title"><div class="penn-onetrust-footer-menu-dialog__content"><h2 id="penn-onetrust-footer-menu-delete-title">' . esc_html__('Delete footer link?', 'penn-onetrust') . '</h2><p>' . esc_html__('This removes the link when you save changes.', 'penn-onetrust') . '</p><p class="submit"><button type="button" class="button" id="penn-onetrust-cancel-footer-menu-delete">' . esc_html__('Cancel', 'penn-onetrust') . '</button> <button type="button" class="button button-link-delete" id="penn-onetrust-confirm-footer-menu-delete">' . esc_html__('Delete Link', 'penn-onetrust') . '</button></p></div></dialog>';
	echo '<template id="penn-onetrust-footer-menu-row-template"><tr><td class="column-primary"><strong data-footer-display="title"></strong><div class="row-actions"><span class="edit"><a href="#" class="penn-onetrust-edit-footer-menu-item">' . esc_html__('Edit', 'penn-onetrust') . '</a> | </span><span class="delete"><a href="#" class="penn-onetrust-delete-footer-menu-item">' . esc_html__('Delete', 'penn-onetrust') . '</a></span></div><input type="hidden" data-footer-field="id" name="penn_onetrust_footer_menu_items[__index__][id]" value=""><input type="hidden" data-footer-field="title" name="penn_onetrust_footer_menu_items[__index__][title]" value=""><input type="hidden" data-footer-field="url" name="penn_onetrust_footer_menu_items[__index__][url]" value=""><input type="hidden" data-footer-field="trigger_onetrust" name="penn_onetrust_footer_menu_items[__index__][trigger_onetrust]" value="0"><input type="hidden" data-footer-field="classes" name="penn_onetrust_footer_menu_items[__index__][classes]" value=""></td><td data-footer-display="url"></td><td data-footer-display="classes"></td></tr></template>';
	echo '<script>document.addEventListener("DOMContentLoaded",function(){var table=document.querySelector("#penn-onetrust-footer-menu-items"),editor=document.querySelector("#penn-onetrust-footer-menu-editor"),editorForm=document.querySelector("#penn-onetrust-footer-menu-editor-form"),deleteDialog=document.querySelector("#penn-onetrust-footer-menu-delete-dialog"),activeRow=null,pendingDelete=null,nextIndex=table.querySelectorAll("tbody tr").length;function value(row,field){return row.querySelector("[data-footer-field=\""+field+"\"]").value}function set(row,field,newValue){row.querySelector("[data-footer-field=\""+field+"\"]").value=newValue;var display=row.querySelector("[data-footer-display=\""+(field==="trigger_onetrust"?"trigger":field)+"\"]");if(display){display.textContent=field==="trigger_onetrust"?(newValue==="1"?"Enabled":"Not enabled"):newValue}}function openEditor(row){activeRow=row;editorForm.reset();if(row){editor.querySelector("h2").textContent="Edit Footer Link";editorForm.querySelector("[type=submit]").textContent="Save Link";editorForm.elements.title.value=value(row,"title");editorForm.elements.url.value=value(row,"url");editorForm.elements.classes.value=value(row,"classes");editorForm.elements.trigger_onetrust.checked=value(row,"trigger_onetrust")==="1"}else{editor.querySelector("h2").textContent="Add Footer Link";editorForm.querySelector("[type=submit]").textContent="Add Link"}editor.showModal();editorForm.elements.title.focus()}document.addEventListener("click",function(event){var add=event.target.closest("#penn-onetrust-add-footer-menu-item"),edit=event.target.closest(".penn-onetrust-edit-footer-menu-item"),remove=event.target.closest(".penn-onetrust-delete-footer-menu-item");if(add){openEditor(null)}if(edit){event.preventDefault();openEditor(edit.closest("tr"))}if(remove){event.preventDefault();pendingDelete=remove.closest("tr");deleteDialog.showModal()}});editorForm.addEventListener("submit",function(event){event.preventDefault();if(!editorForm.reportValidity()){return}var row=activeRow;if(!row){var fragment=document.querySelector("#penn-onetrust-footer-menu-row-template").content.cloneNode(true);row=fragment.querySelector("tr");row.innerHTML=row.innerHTML.replaceAll("__index__",String(nextIndex++));table.querySelector("tbody").appendChild(row)}set(row,"title",editorForm.elements.title.value);set(row,"url",editorForm.elements.url.value);set(row,"classes",editorForm.elements.classes.value);set(row,"trigger_onetrust",editorForm.elements.trigger_onetrust.checked?"1":"0");editor.close()});document.querySelector("#penn-onetrust-cancel-footer-menu-editor").addEventListener("click",function(){editor.close()});document.querySelector("#penn-onetrust-cancel-footer-menu-delete").addEventListener("click",function(){deleteDialog.close()});document.querySelector("#penn-onetrust-confirm-footer-menu-delete").addEventListener("click",function(){if(pendingDelete){pendingDelete.remove()}deleteDialog.close()})});</script>';
	echo '</div>';
}

function render_failed_job_notice(string $jobType, array $job): void {
	$error = (array) ($job['last_error'] ?? []);
	$message = (string) ($error['message'] ?? __('No error details were recorded.', 'penn-onetrust'));
	$label = $jobType === 'apply' ? __('Safe remediation', 'penn-onetrust') : (($job['kind'] ?? 'scan') === 'preview' ? __('Fix preview', 'penn-onetrust') : __('Scan', 'penn-onetrust'));
	echo '<div class="notice notice-error"><p><strong>' . esc_html($label) . '</strong> ' . esc_html__('failed after three automatic retries.', 'penn-onetrust') . ' ' . esc_html($message) . '</p>';
	echo '<form method="post" action="' . esc_url(admin_url('admin-post.php?action=penn_onetrust_retry_job')) . '">';
	wp_nonce_field('penn_onetrust_retry_job');
	echo '<input type="hidden" name="job_type" value="' . esc_attr($jobType) . '"><button type="submit" class="button">' . esc_html__('Retry job', 'penn-onetrust') . '</button></form></div>';
}

/**
 * Renders the audit page (Tools → OneTrust audit).
 */
function render_audit_page(): void {
	$options = options();
	$results = get_option('penn_onetrust_last_scan', []);
	$rows = (array) ($results['rows'] ?? []);
	$table = new AuditFindingsListTable($rows, TRUE);
	$table->prepare_items();
	$scanJob = (array) get_option('penn_onetrust_scan_job', []);
	$applyJob = (array) get_option('penn_onetrust_apply_job', []);
	$totals = $results['totals'] ?? ['fixable' => 0, 'manual' => 0, 'compliant' => 0];
	$statuses = [
		['label' => 'Mode', 'value' => $options['mode'] === 'auto_fix' ? 'Auto-fix' : 'Manual Fix', 'state' => 'ok'],
		['label' => 'Script injection', 'value' => $options['script_injection'] === 'manual' ? 'Manual (theme header.php)' : 'By this plugin', 'state' => 'ok'],
		['label' => 'Domain script ID', 'value' => $options['domain_script'] !== '' ? $options['domain_script'] : 'Not set', 'state' => $options['domain_script'] !== '' ? 'ok' : 'error'],
	];

	render_header('Penn OneTrust Implementation & Remediation - Site Audit Log', 'Finds embeds affected by OneTrust auto-blocking. Safe fixes are applied only when you allow them, and every change is logged and reversible.', $statuses);

	echo '<div class="penn-onetrust-cards">';
	foreach ([
		['Auto-fixable', $totals['fixable'] ?? 0, 'blue'],
		['Breaks embedded content', $totals['severity']['breaks_content'] ?? 0, 'red'],
		['May break a form or transaction', $totals['severity']['may_break_workflow'] ?? 0, 'gold'],
		['Needs review (provider unclear)', $totals['severity']['needs_review'] ?? 0, 'gray'],
	] as [$label, $value, $tone]) {
		printf('<div class="penn-onetrust-card penn-onetrust-card--%3$s"><span class="penn-onetrust-card__value">%2$s</span><span class="penn-onetrust-card__label">%1$s</span></div>', esc_html($label), (int) $value, esc_attr($tone));
	}
	echo '</div>';
	echo '<div class="penn-onetrust-panel"><form method="post" action="' . esc_url(admin_url('admin-post.php?action=penn_onetrust_scan')) . '">';
	wp_nonce_field('penn_onetrust_scan');
	echo '<button type="submit" class="button button-primary" name="kind" value="scan">' . esc_html__('Run scan', 'penn-onetrust') . '</button> ';
	echo '<button type="submit" class="button" name="kind" value="preview">' . esc_html__('Preview safe fixes', 'penn-onetrust') . '</button>';
	echo '</form></div>';

	// Notices.
	if (!empty($_GET['scanned']) || !empty($_GET['previewed'])) {
		printf('<div class="notice notice-success is-dismissible"><p>%s</p></div>', esc_html(sprintf('Scanned %d post(s): %d auto-fixable, %d need attention.', (int) ($_GET['posts'] ?? 0), (int) ($_GET['fixable'] ?? 0), (int) ($_GET['manual'] ?? 0))));
	}
	if (!empty($_GET['queued'])) {
		$kind = $_GET['queued'] === 'apply' ? 'Fixes' : ($_GET['queued'] === 'preview' ? 'Fix preview' : 'Scan');
		$selection = !empty($_GET['selected']) ? sprintf(' for %d selected post(s)', (int) $_GET['selected']) : '';
		printf('<div class="notice notice-success is-dismissible"><p>%s has been queued%s and will process 50 posts per background task.</p></div>', esc_html($kind), esc_html($selection));
	}
	if (($scanJob['status'] ?? '') === 'failed') {
		render_failed_job_notice('scan', $scanJob);
	}
	elseif ($scanJob !== []) {
		printf('<div class="notice notice-info"><p>%s is in progress: %d of %d candidate posts processed.</p></div>', esc_html(($scanJob['kind'] ?? 'scan') === 'preview' ? 'Fix preview' : 'Scan'), (int) ($scanJob['offset'] ?? 0), count($scanJob['ids'] ?? []));
	}
	if (($applyJob['status'] ?? '') === 'failed') {
		render_failed_job_notice('apply', $applyJob);
	}
	elseif ($applyJob !== []) {
		printf('<div class="notice notice-info"><p>Fixes are in progress: %d of %d candidate posts processed.</p></div>', (int) ($applyJob['offset'] ?? 0), count($applyJob['ids'] ?? []));
	}
	if (!empty($_GET['job_retried'])) {
		printf('<div class="notice notice-success is-dismissible"><p>%s</p></div>', esc_html(sprintf(__('%s job requeued from its last checkpoint.', 'penn-onetrust'), $_GET['job_retried'] === 'apply' ? __('Safe remediation', 'penn-onetrust') : __('Scan', 'penn-onetrust'))));
	}
	if (isset($_GET['applied_posts'])) {
		printf('<div class="notice notice-success is-dismissible"><p>%s</p></div>', esc_html(sprintf('Applied fixes to %d post(s), %d embed change(s). Every change is in the log below.', (int) $_GET['applied_posts'], (int) ($_GET['applied_changes'] ?? 0))));
	}
	if (($_GET['error'] ?? '') === 'no_findings') {
		echo '<div class="notice notice-warning is-dismissible"><p>' . esc_html__('Select at least one finding before choosing an action.', 'penn-onetrust') . '</p></div>';
	}
	if (($_GET['error'] ?? '') === 'invalid_action') {
		echo '<div class="notice notice-error"><p>' . esc_html__('Choose a valid audit action.', 'penn-onetrust') . '</p></div>';
	}
	if (!empty($_GET['rolled_back'])) {
		echo '<div class="notice notice-success is-dismissible"><p>Change rolled back. The restore itself is also logged.</p></div>';
	}
	if (!empty($_GET['rollback_error'])) {
		printf('<div class="notice notice-warning"><p>Could not roll back: %s.</p></div>', esc_html($_GET['rollback_error']));
	}
	if ($options['mode'] === 'report_only') {
		echo '<div class="penn-onetrust-notice penn-onetrust-notice--info">Manual Fix mode does not change content automatically. Select eligible findings and choose “Fix selected findings for me,” or use “Fix it yourself” on an individual finding.</div>';
	}

	if ($rows === []) {
		echo '<div class="penn-onetrust-empty">' . esc_html(empty($results) ? 'No scan has been run yet. Click “Run first scan” to audit your content.' : 'The last scan found no affected embeds.') . '</div>';
	}
	else {
		echo '<div class="penn-onetrust-panel">';
		echo '<form method="get"><input type="hidden" name="page" value="penn-onetrust-audit">';
		$table->search_box(__('Search findings', 'penn-onetrust'), 'penn-onetrust-findings');
		echo '</form>';
		echo '<form method="post" action="' . esc_url(admin_url('admin-post.php?action=penn_onetrust_bulk_findings')) . '">';
		wp_nonce_field('penn_onetrust_bulk_findings');
		$table->display();
		echo '</form>';
		if (!empty($results['truncated'])) {
			echo '<p class="penn-onetrust-meta">Showing the first ' . count($rows) . ' findings; export the CSV for the complete list.</p>';
		}
		echo '</div>';
		$guidance = remediation_guidance();
		echo '<h2>' . esc_html__('Remediation guidance', 'penn-onetrust') . '</h2><p><strong>' . esc_html__('Auto-fixable findings:', 'penn-onetrust') . '</strong> ' . esc_html($guidance['fixable']) . '</p><p><strong>' . esc_html__('Findings needing attention:', 'penn-onetrust') . '</strong> ' . esc_html($guidance['manual']) . '</p>';
	}

	render_log_table();
	echo '</div>';
}

/**
 * Renders the action log with rollback buttons.
 */
function render_log_table(): void {
	global $wpdb;
	$entries = $wpdb->get_results('SELECT * FROM ' . log_table() . ' ORDER BY id DESC LIMIT 100', ARRAY_A);
	echo '<h2 class="penn-onetrust-log-title">Action log (latest 100)</h2>';
	if (!$entries) {
		echo '<div class="penn-onetrust-empty">Nothing has been logged yet. Actions appear here once fixes are applied or rolled back.</div>';
		return;
	}
	$action_labels = ['fixed' => 'Fixed', 'rolled_back' => 'Rolled back'];
	echo '<div class="penn-onetrust-panel">';
	echo '<table class="widefat striped penn-onetrust-table penn-onetrust-table--log"><thead><tr><th>When</th><th>Action</th><th>Where</th><th>What changed</th><th></th></tr></thead><tbody>';
	foreach ($entries as $entry) {
		printf('<tr><td>%s</td>', esc_html(get_date_from_gmt(gmdate('Y-m-d H:i:s', (int) $entry['created']), 'Y-m-d H:i')));
		printf('<td><span class="penn-onetrust-chip penn-onetrust-chip--%s">%s</span></td>', esc_attr($entry['action']), esc_html($action_labels[$entry['action']] ?? $entry['action']));
		printf('<td>%s #%d</td>', esc_html($entry['post_type']), (int) $entry['post_id']);
		printf('<td><span class="penn-onetrust-log-message">%s</span></td>', nl2br(esc_html($entry['message'])));
		if ($entry['action'] === 'fixed') {
			$url = wp_nonce_url(admin_url('admin-post.php?action=penn_onetrust_rollback&log_id=' . (int) $entry['id']), 'penn_onetrust_rollback');
			printf('<td><a class="button button-small penn-onetrust-button-danger" href="%s" onclick="return confirm(\'Restore this content to its previous value?\')">Roll back</a></td>', esc_url($url));
		}
		else {
			echo '<td></td>';
		}
		echo '</tr>';
	}
	echo '</tbody></table></div>';
}

/**
 * Renders the settings page.
 */
function render_settings_page(): void {
	$options = options();
	$verify = get_option('penn_onetrust_head_check', []);
	$lockNote = '<p class="description">Set by the network administrator.</p>';
	$disabled = static fn(string $key): string => network_option_is_locked($key) ? ' disabled="disabled"' : '';
	$footerNote = is_multisite()
		? 'Network administrators define managed footer links in Network Admin &rarr; Penn OneTrust &rarr; Footer Compliance Menu. A network sync can replace those managed links while preserving other site-local menu items. The <code>[penn_onetrust_cookie_settings]</code> shortcode and Penn Footer Compliance block remain available for custom layouts.'
		: 'Edit, remove, and reorder the initialized Penn compliance links in <a href="' . esc_url(admin_url('nav-menus.php')) . '">Appearance &rarr; Menus</a>. The plugin initializes the menu once and does not overwrite menu-editor changes. The <code>[penn_onetrust_cookie_settings]</code> shortcode and Penn Footer Compliance block remain available for custom layouts.';
	$activityRetentionNote = is_multisite()
		? 'Controls this site&apos;s rollback audit log. 0 keeps entries forever; network Activity Log retention is managed in Network Admin.'
		: 'Controls this site&apos;s rollback audit log. 0 keeps entries forever; operational Activity Log retention is configured on the Log Retention Policies page.';
	render_header('Penn OneTrust Implementation & Remediation - General Settings', 'OneTrust consent, embed remediation, compliance navigation, and audit controls for this site.');

	if (!empty($_GET['updated'])) {
		echo '<div class="notice notice-success is-dismissible"><p>Settings saved.</p></div>';
	}
	if (!empty($_GET['verified'])) {
		if (!empty($verify['ok'])) {
			echo '<div class="notice notice-success"><p>Verified: OtAutoBlock.js is the first script in the head of your home page.</p></div>';
		}
		else {
			printf('<div class="notice notice-error"><p>%s</p></div>', esc_html(($verify['note'] ?? 'Another script loads before OtAutoBlock.js.') . ($verify['first_script'] ?? '') . ' — switch to manual mode and paste the snippet before all scripts in header.php, or remove hard-coded theme scripts.'));
		}
	}
	if ($options['domain_script'] === '') {
		echo '<div class="notice notice-warning"><p>No OneTrust domain script ID is set, so the consent scripts are not being injected. Paste it below.</p></div>';
	}

	$form_url = wp_nonce_url(admin_url('admin-post.php?action=penn_onetrust_save_settings'), 'penn_onetrust_save_settings');
	$verify_url = wp_nonce_url(admin_url('admin-post.php?action=penn_onetrust_verify'), 'penn_onetrust_verify');
	$guid = $options['domain_script'] !== '' ? $options['domain_script'] : 'YOUR-DOMAIN-SCRIPT-ID';
	$snippet = "<!-- OneTrust Cookies Consent Notice start for this site -->\n"
		. '<script type="text/javascript" src="https://cdn.cookielaw.org/consent/' . $guid . '/OtAutoBlock.js"></script>' . "\n"
		. '<script src="https://cdn.cookielaw.org/scripttemplates/otSDKStub.js" type="text/javascript" charset="UTF-8" data-domain-script="' . $guid . '"></script>' . "\n"
		. '<script type="text/javascript">function OptanonWrapper() { }</script>' . "\n"
		. '<!-- OneTrust Cookies Consent Notice end for this site -->';

	echo '<form method="post" action="' . esc_url($form_url) . '" class="penn-onetrust-form">';
	echo '<details open class="penn-onetrust-form-section"><summary>OneTrust consent scripts</summary>';
	echo '<table class="form-table">';
	echo '<tr><th>Domain script ID</th><td><input type="text" class="regular-text" name="penn_onetrust[domain_script]" value="' . esc_attr($options['domain_script']) . '" placeholder="e.g. 019efefd-…"' . $disabled('domain_script') . '><p class="description">The GUID from your site’s OneTrust snippet, pre-filled with this site’s property ID (edit it if needed). The plugin never sends it anywhere except cdn.cookielaw.org. To test, add “-test” to the end of the ID (e.g. <code>019efefd-…-test</code>) — OneTrust then serves the test script and consent banner, so nothing is recorded against production consent data. Remove “-test” before launch.</p>' . (network_option_is_locked('domain_script') ? $lockNote : '') . '</td></tr>';
	echo '<tr><th>Injection</th><td>';
	echo '<label><input type="radio" name="penn_onetrust[script_injection]" value="plugin" ' . checked($options['script_injection'], 'plugin', FALSE) . $disabled('script_injection') . '> Inject with this plugin (recommended)</label><br>';
	echo '<label><input type="radio" name="penn_onetrust[script_injection]" value="manual" ' . checked($options['script_injection'], 'manual', FALSE) . $disabled('script_injection') . '> Manual — I will paste the snippet into my theme</label>' . (network_option_is_locked('script_injection') ? $lockNote : '');
	echo '<p><label><input type="checkbox" name="penn_onetrust[banner_injection_enabled]" value="1" ' . checked((bool) $options['banner_injection_enabled'], TRUE, FALSE) . '> ' . esc_html__('Enable OneTrust banner injection for this site', 'penn-onetrust') . '</label></p>';
	echo '<p class="description"><strong>Ordering guarantee and its limits:</strong> OneTrust requires OtAutoBlock.js to be the first script in the head. The plugin hooks wp_head at the earliest priority, which beats every plugin- and WordPress-added script — but it cannot beat scripts hard-coded in your theme’s header.php above wp_head(). Use “Verify head order” after enabling, or manual mode with the snippet pasted at the very top of header.php for a hard guarantee.</p>';
	echo '<p><a class="button" href="' . esc_url($verify_url) . '">Verify head order now</a></p>';
	echo '<pre class="penn-onetrust-snippet">' . esc_html($snippet) . '</pre>';
	echo '</td></tr>';
	echo '<tr><th>Skip on admin screens</th><td><label><input type="checkbox" name="penn_onetrust[skip_admin]" value="1" ' . checked((bool) $options['skip_admin'], TRUE, FALSE) . $disabled('skip_admin') . '> Do not inject on wp-admin requests</label>' . (network_option_is_locked('skip_admin') ? $lockNote : '') . '</td></tr>';
	echo '</table></details>';

	echo '<details open class="penn-onetrust-form-section"><summary>Embed remediation</summary><table class="form-table">';
	echo '<tr><th>Mode</th><td>';
	echo '<label><input type="radio" name="penn_onetrust[mode]" value="report_only" ' . checked($options['mode'], 'report_only', FALSE) . $disabled('mode') . '> Manual Fix — audit and notify; a user may explicitly choose “Fix it for me” for selected eligible findings, or “Fix it yourself” in the editor</label><br>';
	echo '<label><input type="radio" name="penn_onetrust[mode]" value="auto_fix" ' . checked($options['mode'], 'auto_fix', FALSE) . $disabled('mode') . '> Auto-fix — enable unattended Vimeo and YouTube remediation, including render-time fixes</label>' . (network_option_is_locked('mode') ? $lockNote : '');
	echo '<p class="description">Start in Manual Fix mode, review the audit, then choose the remediation level that fits the site. Every plugin-made rewrite is logged and reversible.</p></td></tr>';
	echo '<tr><th>Vimeo DNT value</th><td><select name="penn_onetrust[vimeo_dnt_value]"' . $disabled('vimeo_dnt_value') . '><option value="1" ' . selected($options['vimeo_dnt_value'], '1', FALSE) . '>dnt=1 (Vimeo’s documented form)</option><option value="true" ' . selected($options['vimeo_dnt_value'], 'true', FALSE) . '>dnt=true</option></select>' . (network_option_is_locked('vimeo_dnt_value') ? $lockNote : '') . '</td></tr>';
	echo '<tr><th>Filter content at render time</th><td><label><input type="checkbox" name="penn_onetrust[render_filter]" value="1" ' . checked((bool) $options['render_filter'], TRUE, FALSE) . $disabled('render_filter') . '> Rewrite post content as it renders (auto-fix mode only) — a safety net in addition to bulk fixes</label>' . (network_option_is_locked('render_filter') ? $lockNote : '') . '</td></tr>';
	echo '</table></details>';

	echo '<details class="penn-onetrust-form-section"><summary>Footer menu and log retention</summary><table class="form-table">';
	echo '<tr><th>Footer compliance links</th><td><label><input type="checkbox" name="penn_onetrust[footer_menu_injection_enabled]" value="1" ' . checked((bool) $options['footer_menu_injection_enabled'], TRUE, FALSE) . '> ' . esc_html__('Enable footer compliance menu injection for this site', 'penn-onetrust') . '</label><p class="description">' . $footerNote . ' Disabling this setting stops plugin-managed footer menu provisioning and synchronization without removing an existing menu.</p></td></tr>';
	echo '<tr><th>Shortcode button label</th><td><input type="text" class="regular-text" name="penn_onetrust[cookie_button_label]" value="' . esc_attr($options['cookie_button_label']) . '"' . $disabled('cookie_button_label') . '><p class="description">The footer menu label is managed in Appearance &rarr; Menus.</p>' . (network_option_is_locked('cookie_button_label') ? $lockNote : '') . '</td></tr>';
	echo '<tr><th>Site audit log retention (days)</th><td><input type="number" min="0" max="3650" name="penn_onetrust[log_retention_days]" value="' . esc_attr((string) $options['log_retention_days']) . '"' . $disabled('log_retention_days') . '><p class="description">' . $activityRetentionNote . '</p>' . (network_option_is_locked('log_retention_days') ? $lockNote : '') . '</td></tr>';
	echo '</table></details>';

	echo '<details class="penn-onetrust-form-section"><summary>Exclusions</summary><table class="form-table">';
	echo '<tr><th>Excluded paths</th><td><textarea class="large-text code" rows="5" name="penn_onetrust[excluded_paths]" placeholder="/careers/&#10;/landing/*">' . esc_textarea(implode("\n", (array) $options['excluded_paths'])) . '</textarea><p class="description">One site-relative path per line. Add <code>*</code> at the end to exclude a path and everything below it. Excluded pages do not receive the OneTrust script and are skipped by scans and remediation.</p></td></tr>';
	echo '<tr><th>Excluded pages/posts</th><td><select multiple size="8" class="regular-text" name="penn_onetrust[excluded_post_ids][]">';
	foreach (excludable_posts() as $post) {
		printf('<option value="%1$d" %2$s>%3$s (%4$s #%1$d)</option>', $post->ID, selected(in_array($post->ID, (array) $options['excluded_post_ids'], TRUE), TRUE, FALSE), esc_html(get_the_title($post) ?: '(no title)'), esc_html($post->post_type));
	}
	echo '</select><p class="description">Use Ctrl/Cmd or Shift to select multiple. These entries are skipped even if their paths change.</p></td></tr>';
	echo '</table></details>';

	submit_button('Save settings');
	echo '</form></div>';
}

function local_activity_access(): void {
	if (is_multisite() || !current_user_can(CAPABILITY)) {
		wp_die(__('You are not allowed to manage this site activity log.', 'penn-onetrust'));
	}
}

function local_activity_guard(string $action): void {
	local_activity_access();
	check_admin_referer('penn_onetrust_' . $action);
}

function activity_url(array $args = []): string {
	return add_query_arg($args, admin_url('admin.php?page=penn-onetrust-activity'));
}

function retention_url(array $args = []): string {
	return add_query_arg($args, admin_url('admin.php?page=penn-onetrust-retention'));
}

function local_activity_filters(): array {
	$from = sanitize_text_field(wp_unslash($_REQUEST['activity_from'] ?? ''));
	$to = sanitize_text_field(wp_unslash($_REQUEST['activity_to'] ?? ''));
	return [
		'from' => preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) ? $from : '',
		'to' => preg_match('/^\d{4}-\d{2}-\d{2}$/', $to) ? $to : '',
		'actor' => max(0, (int) ($_REQUEST['activity_actor'] ?? 0)),
		'action' => sanitize_key($_REQUEST['activity_action'] ?? ''),
		'search' => sanitize_text_field(wp_unslash($_REQUEST['s'] ?? '')),
	];
}

function local_activity_query_conditions(array $filters): array {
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
	if ($filters['action'] !== '') {
		$clauses[] = 'action = %s';
		$args[] = $filters['action'];
	}
	if ($filters['search'] !== '') {
		$clauses[] = '(action LIKE %s OR summary LIKE %s)';
		$like = '%' . $wpdb->esc_like($filters['search']) . '%';
		$args = [...$args, $like, $like];
	}
	return [$clauses === [] ? '' : ' WHERE ' . implode(' AND ', $clauses), $args];
}

function local_activity_entries(array $filters, array $entryIds = []): array {
	global $wpdb;
	[$where, $args] = local_activity_query_conditions($filters);
	if ($entryIds !== []) {
		$where .= $where === '' ? ' WHERE ' : ' AND ';
		$where .= 'id IN (' . implode(',', array_fill(0, count($entryIds), '%d')) . ')';
		$args = [...$args, ...$entryIds];
	}
	$sql = 'SELECT * FROM ' . local_activity_log_table() . $where . ' ORDER BY created DESC';
	return $args === [] ? $wpdb->get_results($sql) : $wpdb->get_results($wpdb->prepare($sql, ...$args));
}

function local_activity_detail_lines(array $details, string $prefix = ''): array {
	$lines = [];
	foreach ($details as $key => $value) {
		$label = ($prefix === '' ? '' : $prefix . ' - ') . ucwords(str_replace('_', ' ', (string) $key));
		if (is_array($value) && array_key_exists('from', $value) && array_key_exists('to', $value)) {
			$from = is_scalar($value['from']) || $value['from'] === NULL ? (string) ($value['from'] ?? __('Not set', 'penn-onetrust')) : (string) wp_json_encode($value['from']);
			$to = is_scalar($value['to']) || $value['to'] === NULL ? (string) ($value['to'] ?? __('Not set', 'penn-onetrust')) : (string) wp_json_encode($value['to']);
			$lines[] = sprintf(__('%1$s: Before: %2$s; After: %3$s', 'penn-onetrust'), $label, $from, $to);
		}
		elseif (is_array($value)) {
			$lines = [...$lines, ...local_activity_detail_lines($value, $label)];
		}
		else {
			$lines[] = sprintf(__('%1$s: %2$s', 'penn-onetrust'), $label, $value === NULL ? __('Not set', 'penn-onetrust') : (string) $value);
		}
	}
	return $lines;
}

function local_activity_details_html($entry): string {
	$details = json_decode((string) ($entry->details ?? ''), TRUE);
	$lines = is_array($details) ? local_activity_detail_lines($details) : [];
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

function export_local_activity_entries(array $entries): void {
	nocache_headers();
	header('Content-Type: text/csv; charset=utf-8');
	header('Content-Disposition: attachment; filename=penn-onetrust-activity-' . gmdate('Y-m-d') . '.csv');
	$output = fopen('php://output', 'w');
	fputcsv($output, [__('Time', 'penn-onetrust'), __('Actor', 'penn-onetrust'), __('Action', 'penn-onetrust'), __('Details', 'penn-onetrust')]);
	foreach ($entries as $entry) {
		$user = get_userdata((int) $entry->user_id);
		$details = json_decode((string) ($entry->details ?? ''), TRUE);
		$lines = is_array($details) ? local_activity_detail_lines($details) : [];
		$values = [wp_date('Y-m-d H:i:s', (int) $entry->created), $user ? $user->display_name . ' (' . $user->user_login . ')' : __('System', 'penn-onetrust'), (string) $entry->action, implode("\n", [(string) $entry->summary, ...$lines])];
		fputcsv($output, array_map(static fn($value): string => preg_match('/^[=+\-@]/', (string) $value) ? "'" . $value : (string) $value, $values));
	}
	fclose($output);
	exit;
}

class LocalActivityListTable extends \WP_List_Table {
	private array $filters;

	public function __construct(array $filters) {
		parent::__construct(['singular' => 'activity entry', 'plural' => 'activity entries', 'ajax' => FALSE]);
		$this->filters = $filters;
	}

	public function get_columns(): array { return ['cb' => '<input type="checkbox" />', 'created' => __('Time', 'penn-onetrust'), 'actor' => __('Actor', 'penn-onetrust'), 'action' => __('Action', 'penn-onetrust'), 'summary' => __('Details', 'penn-onetrust')]; }
	protected function get_sortable_columns(): array { return ['created' => ['created', TRUE], 'actor' => ['user_id', FALSE], 'action' => ['action', FALSE]]; }
	protected function display_tablenav($which): void {
		echo '<div class="tablenav ' . esc_attr($which) . '"><div class="alignleft actions bulkactions"><select name="penn_onetrust_activity_bulk_action"><option value="">' . esc_html__('Bulk actions', 'penn-onetrust') . '</option><option value="export">' . esc_html__('Export selected logs (CSV)', 'penn-onetrust') . '</option></select>';
		submit_button(__('Apply', 'penn-onetrust'), 'action', 'penn_onetrust_apply_activity_bulk', FALSE);
		echo '</div>';
		$this->pagination($which);
		echo '<br class="clear" /></div>';
	}
	public function column_cb($entry): string { return sprintf('<input type="checkbox" name="activity_ids[]" value="%d" />', (int) $entry->id); }
	public function column_created($entry): string { return esc_html(wp_date('Y-m-d H:i:s', (int) $entry->created)); }
	public function column_actor($entry): string { $user = get_userdata((int) $entry->user_id); return esc_html($user ? $user->display_name . ' (' . $user->user_login . ')' : __('System', 'penn-onetrust')); }
	public function column_action($entry): string { return esc_html(ucwords(str_replace('_', ' ', (string) $entry->action))); }
	public function column_summary($entry): string { return local_activity_details_html($entry); }
	public function no_items(): void { esc_html_e('No plugin activity matches the current filter.', 'penn-onetrust'); }
	public function prepare_items(): void {
		global $wpdb;
		$this->_column_headers = [$this->get_columns(), [], $this->get_sortable_columns()];
		$orderby = in_array(sanitize_key($_REQUEST['orderby'] ?? ''), ['created', 'user_id', 'action'], TRUE) ? sanitize_key($_REQUEST['orderby']) : 'created';
		$order = strtoupper(sanitize_key($_REQUEST['order'] ?? 'desc')) === 'ASC' ? 'ASC' : 'DESC';
		[$where, $args] = local_activity_query_conditions($this->filters);
		$countSql = 'SELECT COUNT(*) FROM ' . local_activity_log_table() . $where;
		$total = (int) $wpdb->get_var($args === [] ? $countSql : $wpdb->prepare($countSql, ...$args));
		$perPage = $this->get_items_per_page('penn_onetrust_activity_per_page', 25);
		$listSql = 'SELECT * FROM ' . local_activity_log_table() . $where . ' ORDER BY ' . $orderby . ' ' . $order . ' LIMIT %d OFFSET %d';
		$listArgs = [...$args, $perPage, ($this->get_pagenum() - 1) * $perPage];
		$this->items = $wpdb->get_results($wpdb->prepare($listSql, ...$listArgs));
		$this->set_pagination_args(['total_items' => $total, 'per_page' => $perPage]);
	}
}

function render_activity_page(): void {
	local_activity_access();
	$filters = local_activity_filters();
	$table = new LocalActivityListTable($filters);
	$table->prepare_items();
	$exportArgs = array_filter($_REQUEST, static fn($key): bool => in_array($key, ['activity_from', 'activity_to', 'activity_actor', 'activity_action', 's'], TRUE), ARRAY_FILTER_USE_KEY);
	$exportUrl = wp_nonce_url(add_query_arg([...$exportArgs, 'action' => 'penn_onetrust_export_activity'], admin_url('admin-post.php')), 'penn_onetrust_export_activity');
	echo '<div class="wrap"><h1>' . esc_html__('Penn OneTrust Implementation & Remediation - Activity Log', 'penn-onetrust') . '</h1><p>' . esc_html__('Review activity on this site, then filter or export the records needed for review.', 'penn-onetrust') . '</p><p><a class="button" href="' . esc_url(retention_url()) . '">' . esc_html__('Manage log retention policies', 'penn-onetrust') . '</a> <a class="button" href="' . esc_url($exportUrl) . '">' . esc_html__('Export filtered logs (CSV)', 'penn-onetrust') . '</a></p>';
	echo '<form method="get"><input type="hidden" name="page" value="penn-onetrust-activity"><div class="tablenav top"><div class="alignleft actions">';
	printf('<input type="date" name="activity_from" value="%s"> <input type="date" name="activity_to" value="%s"> <select name="activity_actor"><option value="0">%s</option>', esc_attr($filters['from']), esc_attr($filters['to']), esc_html__('All actors', 'penn-onetrust'));
	global $wpdb;
	foreach (array_map('intval', $wpdb->get_col('SELECT DISTINCT user_id FROM ' . local_activity_log_table() . ' ORDER BY user_id')) as $userId) { $user = get_userdata($userId); printf('<option value="%d" %s>%s</option>', $userId, selected($filters['actor'], $userId, FALSE), esc_html($user ? $user->display_name : __('System', 'penn-onetrust'))); }
	echo '</select> <select name="activity_action"><option value="">' . esc_html__('All actions', 'penn-onetrust') . '</option>';
	foreach ($wpdb->get_col('SELECT DISTINCT action FROM ' . local_activity_log_table() . ' ORDER BY action') as $action) { printf('<option value="%s" %s>%s</option>', esc_attr($action), selected($filters['action'], $action, FALSE), esc_html(ucwords(str_replace('_', ' ', $action)))); }
	echo '</select> ';
	submit_button(__('Filter', 'penn-onetrust'), 'secondary', 'filter_action', FALSE);
	echo '</div></div>';
	$table->search_box(__('Search activity', 'penn-onetrust'), 'penn-onetrust-activity');
	echo '</form><form method="post" action="' . esc_url(admin_url('admin-post.php?action=penn_onetrust_bulk_activity')) . '">';
	wp_nonce_field('penn_onetrust_bulk_activity');
	$table->display();
	echo '</form></div>';
}

function render_retention_page(): void {
	local_activity_access();
	$policies = local_activity_retention_policies();
	echo '<div class="wrap"><h1 class="wp-heading-inline">' . esc_html__('Penn OneTrust Implementation & Remediation - Log Retention Policies', 'penn-onetrust') . '</h1> <button type="button" class="page-title-action" id="penn-onetrust-add-retention-policy">' . esc_html__('Add New Policy', 'penn-onetrust') . '</button><hr class="wp-header-end">';
	if (!empty($_GET['updated'])) { echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__('Retention policy saved.', 'penn-onetrust') . '</p></div>'; }
	if (!empty($_GET['deleted'])) { echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__('Selected custom retention policies deleted.', 'penn-onetrust') . '</p></div>'; }
	echo '<p>' . esc_html__('Standard presets cannot be changed or deleted. Add custom policies for this site, then set one active for its operational Activity Log. These policies do not affect the separate rollback audit log.', 'penn-onetrust') . '</p>';
	echo '<table class="wp-list-table widefat fixed striped table-view-list"><thead><tr><th scope="col" class="manage-column column-primary">' . esc_html__('Policy', 'penn-onetrust') . '</th><th scope="col" class="manage-column">' . esc_html__('Status', 'penn-onetrust') . '</th><th scope="col" class="manage-column">' . esc_html__('Retention', 'penn-onetrust') . '</th><th scope="col" class="manage-column">' . esc_html__('Type', 'penn-onetrust') . '</th></tr></thead><tbody>';
	foreach ($policies as $policy) {
		$active = local_activity_options()['policy_id'] === $policy['id'];
		$activateUrl = wp_nonce_url(admin_url('admin-post.php?action=penn_onetrust_set_retention_policy&policy_id=' . rawurlencode($policy['id'])), 'penn_onetrust_set_retention_policy');
		$actions = $active ? '' : '<a href="' . esc_url($activateUrl) . '">' . esc_html__('Set active', 'penn-onetrust') . '</a>';
		if ($policy['source'] === 'custom') {
			$actions .= ($actions === '' ? '' : ' | ') . '<a href="#" class="penn-onetrust-edit-retention-policy" data-policy-id="' . esc_attr($policy['id']) . '" data-policy-name="' . esc_attr($policy['name']) . '" data-policy-days="' . esc_attr((string) $policy['days']) . '">' . esc_html__('Edit', 'penn-onetrust') . '</a>';
			if (!$active) { $actions .= ' | <a href="#" class="penn-onetrust-delete-retention-policy" data-policy-id="' . esc_attr($policy['id']) . '" data-policy-name="' . esc_attr($policy['name']) . '">' . esc_html__('Delete', 'penn-onetrust') . '</a>'; }
		}
		echo '<tr><td class="column-primary"><strong>' . esc_html($policy['name']) . '</strong><div class="row-actions"><span>' . $actions . '</span></div></td><td>' . esc_html($active ? __('Active', 'penn-onetrust') : __('Inactive', 'penn-onetrust')) . '</td><td>' . esc_html((int) $policy['days'] === 0 ? __('Indefinitely', 'penn-onetrust') : sprintf(_n('%d day', '%d days', (int) $policy['days'], 'penn-onetrust'), (int) $policy['days'])) . '</td><td>' . esc_html($policy['source'] === 'preset' ? __('Standard preset', 'penn-onetrust') : __('Custom', 'penn-onetrust')) . '</td></tr>';
	}
	echo '</tbody></table>';
	echo '<dialog id="penn-onetrust-retention-policy-dialog" class="penn-onetrust-retention-policy-dialog" aria-labelledby="penn-onetrust-retention-policy-dialog-title"><form method="post" action="' . esc_url(admin_url('admin-post.php?action=penn_onetrust_save_retention_policy')) . '"><div class="penn-onetrust-retention-policy-dialog__content"><h2 id="penn-onetrust-retention-policy-dialog-title">' . esc_html__('Add Retention Policy', 'penn-onetrust') . '</h2>';
	wp_nonce_field('penn_onetrust_save_retention_policy');
	echo '<input type="hidden" name="policy_id" value=""><p><label for="penn-onetrust-retention-policy-name">' . esc_html__('Policy name', 'penn-onetrust') . '</label><input id="penn-onetrust-retention-policy-name" class="regular-text" type="text" name="policy_name" required></p><p><label for="penn-onetrust-retention-policy-days">' . esc_html__('Retention days', 'penn-onetrust') . '</label><input id="penn-onetrust-retention-policy-days" type="number" min="1" max="36500" name="retention_days" value="365"></p><p><label><input type="checkbox" name="retain_indefinitely" value="1"> ' . esc_html__('Retain indefinitely', 'penn-onetrust') . '</label></p><p class="submit"><button type="button" class="button" data-retention-dialog-cancel>' . esc_html__('Cancel', 'penn-onetrust') . '</button> <button type="submit" class="button button-primary" data-retention-dialog-submit>' . esc_html__('Add Policy', 'penn-onetrust') . '</button></p></div></form></dialog>';
	echo '<dialog id="penn-onetrust-delete-retention-policy-dialog" class="penn-onetrust-retention-policy-dialog" aria-labelledby="penn-onetrust-delete-retention-policy-dialog-title"><form method="post" action="' . esc_url(admin_url('admin-post.php?action=penn_onetrust_delete_retention_policies')) . '"><div class="penn-onetrust-retention-policy-dialog__content"><h2 id="penn-onetrust-delete-retention-policy-dialog-title">' . esc_html__('Delete retention policy?', 'penn-onetrust') . '</h2><p data-retention-delete-message></p>';
	wp_nonce_field('penn_onetrust_delete_retention_policies');
	echo '<input type="hidden" name="policy_ids[]" value=""><p class="submit"><button type="button" class="button" data-retention-dialog-cancel>' . esc_html__('Cancel', 'penn-onetrust') . '</button> <button type="submit" class="button button-link-delete">' . esc_html__('Delete Policy', 'penn-onetrust') . '</button></p></div></form></dialog>';
	echo '<script>document.addEventListener("DOMContentLoaded",function(){var editor=document.querySelector("#penn-onetrust-retention-policy-dialog"),deleteDialog=document.querySelector("#penn-onetrust-delete-retention-policy-dialog"),editorForm=editor.querySelector("form"),deleteForm=deleteDialog.querySelector("form");function openEditor(trigger){editorForm.reset();var editing=!!trigger;editor.querySelector("h2").textContent=editing?"Edit Retention Policy":"Add Retention Policy";editor.querySelector("[data-retention-dialog-submit]").textContent=editing?"Save Policy":"Add Policy";editorForm.elements.policy_id.value=editing?trigger.dataset.policyId:"";editorForm.elements.policy_name.value=editing?trigger.dataset.policyName:"";editorForm.elements.retention_days.value=editing?trigger.dataset.policyDays:"365";editorForm.elements.retain_indefinitely.checked=editing&&trigger.dataset.policyDays==="0";editor.showModal();editorForm.elements.policy_name.focus()}document.addEventListener("click",function(event){var add=event.target.closest("#penn-onetrust-add-retention-policy"),edit=event.target.closest(".penn-onetrust-edit-retention-policy"),remove=event.target.closest(".penn-onetrust-delete-retention-policy"),cancel=event.target.closest("[data-retention-dialog-cancel]");if(add){openEditor(null)}if(edit){event.preventDefault();openEditor(edit)}if(remove){event.preventDefault();deleteForm.elements["policy_ids[]"].value=remove.dataset.policyId;deleteDialog.querySelector("[data-retention-delete-message]").textContent="This will permanently delete "+remove.dataset.policyName+".";deleteDialog.showModal()}if(cancel){cancel.closest("dialog").close()}})});</script>';
	echo '</div>';
}

function handle_save_retention_policy(): void {
	local_activity_guard('save_retention_policy');
	$policies = local_activity_retention_policies();
	$policyId = sanitize_key($_POST['policy_id'] ?? '');
	$name = sanitize_text_field(wp_unslash($_POST['policy_name'] ?? ''));
	if ($name === '') { wp_safe_redirect(retention_url(['edit_policy' => $policyId ?: 'new'])); exit; }
	$days = !empty($_POST['retain_indefinitely']) ? 0 : max(1, min(36500, (int) ($_POST['retention_days'] ?? 365)));
	$updated = FALSE;
	foreach ($policies as &$policy) {
		if ($policy['id'] === $policyId && $policy['source'] === 'custom') { $policy['name'] = $name; $policy['days'] = $days; $updated = TRUE; break; }
	}
	unset($policy);
	if (!$updated) { $policyId = 'policy_' . substr(md5(wp_generate_uuid4()), 0, 16); $policies[] = ['id' => $policyId, 'name' => $name, 'days' => $days, 'source' => 'custom']; }
	update_option('penn_onetrust_activity_retention_policies', $policies, FALSE);
	network_activity_log($updated ? 'retention_policy_updated' : 'retention_policy_created', sprintf($updated ? __('Updated retention policy "%s".', 'penn-onetrust') : __('Created retention policy "%s".', 'penn-onetrust'), $name), ['policy_id' => $policyId]);
	wp_safe_redirect(retention_url(['updated' => 1]));
	exit;
}

function handle_set_retention_policy(): void {
	local_activity_guard('set_retention_policy');
	$policyId = sanitize_key($_REQUEST['policy_id'] ?? '');
	foreach (local_activity_retention_policies() as $policy) {
		if ($policy['id'] === $policyId) { $before = local_activity_options(); $after = ['policy_id' => $policyId, 'retention_days' => (int) $policy['days']]; update_option('penn_onetrust_activity', $after, FALSE); network_activity_log('activity_retention_changed', sprintf(__('Set "%s" as the active activity-log retention policy.', 'penn-onetrust'), $policy['name']), network_activity_setting_changes($before, $after)); break; }
	}
	wp_safe_redirect(retention_url(['updated' => 1]));
	exit;
}

function handle_delete_retention_policies(): void {
	local_activity_guard('delete_retention_policies');
	$policyIds = array_values(array_unique(array_filter(array_map('sanitize_key', (array) ($_POST['policy_ids'] ?? [])))));
	$activeId = local_activity_options()['policy_id'];
	$policies = local_activity_retention_policies();
	$deleted = array_filter($policies, static fn(array $policy): bool => in_array($policy['id'], $policyIds, TRUE) && $policy['source'] === 'custom' && $policy['id'] !== $activeId);
	if ($deleted !== []) { $policies = array_values(array_filter($policies, static fn(array $policy): bool => !in_array($policy['id'], array_column($deleted, 'id'), TRUE))); update_option('penn_onetrust_activity_retention_policies', $policies, FALSE); network_activity_log('retention_policies_deleted', sprintf(__('Deleted %d custom retention policy record(s).', 'penn-onetrust'), count($deleted)), ['policy_ids' => array_column($deleted, 'id')]); }
	wp_safe_redirect(retention_url(['deleted' => count($deleted)]));
	exit;
}

function handle_export_activity(): void {
	local_activity_guard('export_activity');
	$filters = local_activity_filters();
	network_activity_log('activity_logs_exported', __('Exported filtered activity-log records as CSV.', 'penn-onetrust'), $filters);
	export_local_activity_entries(local_activity_entries($filters));
}

function handle_bulk_activity(): void {
	local_activity_guard('bulk_activity');
	if (sanitize_key($_POST['penn_onetrust_activity_bulk_action'] ?? '') !== 'export') { wp_safe_redirect(activity_url()); exit; }
	$entryIds = array_values(array_unique(array_filter(array_map('intval', (array) ($_POST['activity_ids'] ?? [])))));
	if ($entryIds === []) { wp_safe_redirect(activity_url(['error' => 'no_activity'])); exit; }
	network_activity_log('activity_logs_exported', sprintf(__('Exported %d selected activity-log record(s) as CSV.', 'penn-onetrust'), count($entryIds)), ['entry_ids' => $entryIds]);
	export_local_activity_entries(local_activity_entries(['from' => '', 'to' => '', 'actor' => 0, 'action' => '', 'search' => ''], $entryIds));
}
