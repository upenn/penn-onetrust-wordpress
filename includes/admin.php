<?php
/**
 * Admin pages for the Penn OneTrust WordPress companion plugin.
 *
 * @package PennOnetrust
 */

namespace PennOnetrust\Admin;

defined('ABSPATH') || exit;

use PennOnetrust\BannerSuppressor;
use function PennOnetrust\{default_options, engine, handler_options, log_action, log_table, options};

const CAPABILITY = 'manage_options';

/**
 * SQL prefilter for posts worth handing to the engine.
 *
 * The provider patterns catch bare URLs and oEmbed-style content for the five
 * auto-fixable providers. The generic '<iframe' pattern is what makes the
 * catalog handler useful: every provider it knows about (reCAPTCHA, Google
 * Forms, Qualtrics, Eventbrite…) and every unrecognized external frame is an
 * iframe, and without this pattern those findings were only ever discovered in
 * posts that happened to also contain a YouTube/Vimeo/Maps/Wistia/Box URL.
 * Consent placeholders are iframe-only, so they depend on it entirely.
 * The optanon pattern lets a re-scan see already-gated embeds and report them
 * as compliant rather than missing them.
 *
 * Drupal's Scanner has no host prefilter at all — it queries every entity with
 * a scannable field — so this list is the one place the two platforms differ in
 * scan coverage.
 */
const SCAN_HOST_PATTERNS = [
	'%youtube.com/%', '%youtube-nocookie.com/%', '%youtu.be/%',
	'%player.vimeo.com%', '%vimeo.com/%',
	'%google.com/maps%', '%maps.googleapis.com%', '%maps.google.com%',
	'%wistia.com%', '%wistia.net%',
	'%box.com/embed%',
	'%<iframe%',
	'%optanon-category-%',
];

/**
 * Registers pages, actions and assets.
 */
add_action('admin_menu', function (): void {
	add_management_page(
		'OneTrust embed audit',
		'OneTrust audit',
		CAPABILITY,
		'penn-onetrust-audit',
		__NAMESPACE__ . '\render_audit_page'
	);
	add_options_page(
		'Penn OneTrust',
		'Penn OneTrust',
		CAPABILITY,
		'penn-onetrust',
		__NAMESPACE__ . '\render_settings_page'
	);
});

add_action('admin_enqueue_scripts', function (string $hook): void {
	if (str_contains($hook, 'penn-onetrust')) {
		// plugins_url() needs a file path inside the plugin folder; passing the
		// bare directory drops the folder from the URL (assets 404 -> unstyled).
		$css = dirname(__DIR__) . '/assets/admin.css';
		wp_enqueue_style('penn-onetrust-admin', plugins_url('assets/admin.css', dirname(__DIR__) . '/penn-onetrust.php'), [], (string) filemtime($css));
	}
});

/**
 * Registers the admin-post handlers.
 */
foreach (['save_settings', 'scan', 'apply', 'rollback', 'export', 'verify'] as $action) {
	add_action('admin_post_penn_onetrust_' . $action, __NAMESPACE__ . '\handle_' . $action);
}

/**
 * Guard shared by every handler.
 */
function guard(string $action): void {
	if (!current_user_can(CAPABILITY)) {
		wp_die('You are not allowed to do that.');
	}
	check_admin_referer('penn_onetrust_' . $action);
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
	$sql = 'SELECT ID FROM ' . $wpdb->posts . '
		WHERE post_type IN (' . $placeholders_types . ')
		AND post_status NOT IN ("trash","auto-draft")
		AND (' . implode(' OR ', $where) . ')
		ORDER BY ID ASC';
	return array_map('intval', $wpdb->get_col($wpdb->prepare($sql, $params)));
}

/**
 * Runs a scan or preview and stores the report rows.
 *
 * @return array{rows: array[], totals: array, posts: int}
 */
function run_scan(bool $preview): array {
	$engine = engine();
	$rows = [];
	$totals = ['fixable' => 0, 'manual' => 0, 'compliant' => 0, 'severity' => ['breaks_content' => 0, 'may_break_workflow' => 0, 'needs_review' => 0]];
	$posts = 0;

	foreach (array_chunk(candidate_post_ids(), 50) as $chunk) {
		foreach (get_posts(['include' => $chunk, 'post_type' => 'any', 'post_status' => 'any', 'numberposts' => -1, 'suppress_filters' => TRUE]) as $post) {
			$posts++;
			if (trim((string) $post->post_content) === '') {
				continue;
			}
			// Preview changes: chain the auto-fix handlers over this content.
			$previewChanges = $preview ? $engine->remediateHtml((string) $post->post_content, handler_options())->getChanges() : [];
			$attached = FALSE;

			foreach ($engine->detect((string) $post->post_content) as $finding) {
				$totals[$finding->status] = ($totals[$finding->status] ?? 0) + 1;
			$totals['severity'][$finding->severity] = ($totals['severity'][$finding->severity] ?? 0) + 1;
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
	$engine = engine();
	$posts = 0;
	$changes = 0;

	foreach (array_chunk(candidate_post_ids(), 50) as $chunk) {
		foreach (get_posts(['include' => $chunk, 'post_type' => 'any', 'post_status' => 'any', 'numberposts' => -1, 'suppress_filters' => TRUE]) as $post) {
			$original = (string) $post->post_content;
			$result = $engine->remediateHtml($original, handler_options());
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

// ---------------------------------------------------------------------------
// admin-post handlers.
// ---------------------------------------------------------------------------

/**
 * Saves settings.
 */
function handle_save_settings(): void {
	guard('save_settings');
	$defaults = \PennOnetrust\default_options();
	$incoming = wp_unslash($_POST['penn_onetrust'] ?? []);
	$clean = [
		'domain_script' => trim(sanitize_text_field($incoming['domain_script'] ?? '')),
		'script_injection' => in_array($incoming['script_injection'] ?? '', ['plugin', 'manual'], TRUE) ? $incoming['script_injection'] : 'plugin',
		'mode' => in_array($incoming['mode'] ?? '', ['report_only', 'auto_fix'], TRUE) ? $incoming['mode'] : 'report_only',
		'vimeo_dnt_value' => in_array($incoming['vimeo_dnt_value'] ?? '', ['1', 'true'], TRUE) ? $incoming['vimeo_dnt_value'] : '1',
		'skip_admin' => !empty($incoming['skip_admin']),
		'cookie_button' => !empty($incoming['cookie_button']),
		'cookie_button_label' => sanitize_text_field($incoming['cookie_button_label'] ?? $defaults['cookie_button_label']),
		'render_filter' => !empty($incoming['render_filter']),
		'log_retention_days' => max(0, (int) ($incoming['log_retention_days'] ?? $defaults['log_retention_days'])),
		'add_consent_placeholders' => !empty($incoming['add_consent_placeholders']),
		'consent_placeholder_category' => strtoupper(trim(sanitize_text_field($incoming['consent_placeholder_category'] ?? ''))),
		'consent_placeholder_heading' => sanitize_text_field($incoming['consent_placeholder_heading'] ?? $defaults['consent_placeholder_heading']),
		'consent_placeholder_message' => sanitize_textarea_field($incoming['consent_placeholder_message'] ?? $defaults['consent_placeholder_message']),
		'consent_placeholder_button_label' => sanitize_text_field($incoming['consent_placeholder_button_label'] ?? $defaults['consent_placeholder_button_label']),
		'suppress_banner' => !empty($incoming['suppress_banner']),
		'suppress_banner_hosts' => trim(sanitize_textarea_field($incoming['suppress_banner_hosts'] ?? '')),
	];

	// Same guard as the Drupal form: a malformed category would silently gate
	// embeds behind a OneTrust group that does not exist, so refuse to save it.
	if ($clean['add_consent_placeholders'] && !preg_match('/^C\d{4}$/', $clean['consent_placeholder_category'])) {
		wp_safe_redirect(add_query_arg('error', 'category', admin_url('options-general.php?page=penn-onetrust')));
		exit;
	}
	// Same guard as the Drupal form: suppression switched on with no hostnames
	// would be a silent no-op, so require at least one pattern or turn it off.
	if ($clean['suppress_banner'] && BannerSuppressor::parsePatterns($clean['suppress_banner_hosts']) === []) {
		wp_safe_redirect(add_query_arg('error', 'suppress_hosts', admin_url('options-general.php?page=penn-onetrust')));
		exit;
	}
	if ($clean['consent_placeholder_category'] === '') {
		$clean['consent_placeholder_category'] = $defaults['consent_placeholder_category'];
	}

	update_option('penn_onetrust', $clean, FALSE);
	wp_safe_redirect(add_query_arg('updated', '1', admin_url('options-general.php?page=penn-onetrust')));
	exit;
}

/**
 * Runs a scan or preview.
 */
function handle_scan(): void {
	guard('scan');
	$preview = ($_POST['kind'] ?? 'scan') === 'preview';
	$outcome = run_scan($preview);
	wp_safe_redirect(add_query_arg([
		'kind' => $preview ? 'previewed' : 'scanned',
		'posts' => $outcome['posts'],
		'fixable' => $outcome['totals']['fixable'] ?? 0,
		'manual' => $outcome['totals']['manual'] ?? 0,
	], admin_url('tools.php?page=penn-onetrust-audit')));
	exit;
}

/**
 * Applies fixes (auto-fix mode or explicit override).
 */
function handle_apply(): void {
	guard('apply');
	$options = options();
	if ($options['mode'] !== 'auto_fix' && empty($_POST['force'])) {
		wp_safe_redirect(add_query_arg('error', 'mode', admin_url('tools.php?page=penn-onetrust-audit')));
		exit;
	}
	$outcome = apply_fixes();
	wp_safe_redirect(add_query_arg([
		'applied_posts' => $outcome['posts'],
		'applied_changes' => $outcome['changes'],
	], admin_url('tools.php?page=penn-onetrust-audit')));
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
			wp_update_post(['ID' => $post->ID, 'post_content' => $original], TRUE);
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
	wp_safe_redirect(add_query_arg($reason ? ['rollback_error' => rawurlencode($reason)] : ['rolled_back' => 1], admin_url('tools.php?page=penn-onetrust-audit')));
	exit;
}

/**
 * Streams the CSV export.
 */
function handle_export(): void {
	guard('export');
	$results = get_option('penn_onetrust_last_scan', []);
	header('Content-Type: text/csv; charset=utf-8');
	header('Content-Disposition: attachment; filename="penn-onetrust-embed-audit.csv"');
	$out = fopen('php://output', 'w');
	// Explicit separators keep PHP 8.4+ from logging a deprecation.
	fputcsv($out, ['post_id', 'post_type', 'title', 'embed_type', 'status', 'severity', 'url', 'detail', 'suggestion'], ',', '"', '');
	foreach ($results['rows'] ?? [] as $row) {
		fputcsv($out, [$row['post_id'], $row['post_type'], $row['title'], $row['embed_type'], $row['status'], $row['severity'] ?? '', $row['url'], $row['detail'], $row['suggestion']], ',', '"', '');
	}
	fclose($out);
	exit;
}

/**
 * Verifies the head script order on the site's home page.
 */
function handle_verify(): void {
	guard('verify');
	$options = options();
	$verdict = ['ok' => FALSE, 'first_script' => '', 'time' => time()];
	// On suppressed hosts the scripts are deliberately absent; that is not
	// an ordering problem to report. home_url() is what gets fetched below,
	// so match suppression against that host, not the admin request's.
	$home_host = (string) wp_parse_url(home_url(), PHP_URL_HOST);
	if ($options['suppress_banner'] && BannerSuppressor::hostMatches($home_host, (string) $options['suppress_banner_hosts'])) {
		$verdict['ok'] = TRUE;
		$verdict['note'] = 'The banner is suppressed on ' . $home_host . ' (non-production hostname), so the OneTrust scripts are intentionally not injected.';
	}
	else {
		$response = wp_remote_get(home_url('/'), ['timeout' => 15]);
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
	}
	update_option('penn_onetrust_head_check', $verdict, FALSE);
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

/**
 * Renders the audit page (Tools → OneTrust audit).
 */
function render_audit_page(): void {
	$options = options();
	$results = get_option('penn_onetrust_last_scan', []);
	$totals = $results['totals'] ?? ['fixable' => 0, 'manual' => 0, 'compliant' => 0];
	$statuses = [
		['label' => 'Mode', 'value' => $options['mode'] === 'auto_fix' ? 'Auto-fix' : 'Report only', 'state' => 'ok'],
		['label' => 'Script injection', 'value' => $options['script_injection'] === 'manual' ? 'Manual (theme header.php)' : 'By this plugin', 'state' => 'ok'],
		['label' => 'Domain script ID', 'value' => $options['domain_script'] !== '' ? $options['domain_script'] : 'Not set', 'state' => $options['domain_script'] !== '' ? 'ok' : 'error'],
	];

	render_header('OneTrust embed audit', 'Finds embeds affected by OneTrust auto-blocking. Safe fixes are applied only when you allow them, and every change is logged and reversible.', $statuses);

	$scan_url = wp_nonce_url(admin_url('admin-post.php?action=penn_onetrust_scan&kind=scan'), 'penn_onetrust_scan');
	$preview_url = wp_nonce_url(admin_url('admin-post.php?action=penn_onetrust_scan&kind=preview'), 'penn_onetrust_scan');
	$apply_url = wp_nonce_url(admin_url('admin-post.php?action=penn_onetrust_apply'), 'penn_onetrust_apply');
	$export_url = wp_nonce_url(admin_url('admin-post.php?action=penn_onetrust_export'), 'penn_onetrust_export');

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

	// Notices.
	if (!empty($_GET['scanned']) || !empty($_GET['previewed'])) {
		printf('<div class="notice notice-success is-dismissible"><p>%s</p></div>', esc_html(sprintf('Scanned %d post(s): %d auto-fixable, %d need attention.', (int) ($_GET['posts'] ?? 0), (int) ($_GET['fixable'] ?? 0), (int) ($_GET['manual'] ?? 0))));
	}
	if (isset($_GET['applied_posts'])) {
		printf('<div class="notice notice-success is-dismissible"><p>%s</p></div>', esc_html(sprintf('Applied fixes to %d post(s), %d embed change(s). Every change is in the log below.', (int) $_GET['applied_posts'], (int) ($_GET['applied_changes'] ?? 0))));
	}
	if (($_GET['error'] ?? '') === 'mode') {
		echo '<div class="notice notice-error"><p>Fixes were not applied: the plugin is in report-only mode. Switch modes on the settings page first.</p></div>';
	}
	if (!empty($_GET['rolled_back'])) {
		echo '<div class="notice notice-success is-dismissible"><p>Change rolled back. The restore itself is also logged.</p></div>';
	}
	if (!empty($_GET['rollback_error'])) {
		printf('<div class="notice notice-warning"><p>Could not roll back: %s.</p></div>', esc_html($_GET['rollback_error']));
	}
	if ($options['mode'] === 'report_only') {
		echo '<div class="penn-onetrust-notice penn-onetrust-notice--info">The plugin is in report-only mode: nothing is being modified. Review this report, then switch to auto-fix on the settings page.</div>';
	}

	echo '<div class="penn-onetrust-actions">';
	printf('<a class="button button-primary penn-onetrust-button-primary" href="%s">%s</a>', esc_url($scan_url), esc_html(empty($results) ? 'Run first scan' : 'Re-run scan'));
	printf('<a class="button" href="%s">Preview fixes</a>', esc_url($preview_url));
	printf('<a class="button" href="%s">Export CSV</a>', esc_url($export_url));
	if ($options['mode'] === 'auto_fix') {
		printf('<a class="button penn-onetrust-button-danger" href="%s" onclick="return confirm(\'Apply automatic fixes to all matching posts? Every change is logged and reversible.\')">Apply fixes</a>', esc_url($apply_url));
	}
	echo '</div>';

	// Findings.
	$rows = $results['rows'] ?? [];
	if ($rows === []) {
		echo '<div class="penn-onetrust-empty">' . esc_html(empty($results) ? 'No scan has been run yet. Click “Run first scan” to audit your content.' : 'The last scan found no affected embeds.') . '</div>';
	}
	else {
		$status_labels = ['fixable' => 'Auto-fix available', 'manual' => 'Needs attention', 'compliant' => 'Already compliant'];
		echo '<div class="penn-onetrust-panel">';
		echo '<table class="widefat striped penn-onetrust-table"><thead><tr><th>Embed</th><th>Status</th><th>Where</th><th>URL / detail</th></tr></thead><tbody>';
		foreach ($rows as $row) {
			$edit = get_edit_post_link((int) $row['post_id']);
			printf('<tr><td><strong>%s</strong></td>', esc_html($row['embed_type']));
			printf('<td><span class="penn-onetrust-chip penn-onetrust-chip--%s">%s</span>', esc_attr($row['status']), esc_html($status_labels[$row['status']] ?? $row['status']));
			$severity_labels = ['breaks_content' => 'Breaks embedded content', 'may_break_workflow' => 'May break a form or transaction', 'needs_review' => 'Needs review'];
			if (!empty($row['severity']) && isset($severity_labels[$row['severity']])) {
				printf('<div class="penn-onetrust-severity"><span class="penn-onetrust-chip penn-onetrust-chip--severity-%s">%s</span></div>', esc_attr($row['severity']), esc_html($severity_labels[$row['severity']]));
			}
			echo '</td>';
			printf('<td>%s<br><span class="penn-onetrust-where-meta">%s #%d%s</span></td>',
				esc_html($row['title'] ?: '(no title)'),
				esc_html($row['post_type']),
				(int) $row['post_id'],
				$edit ? ' · <a href="' . esc_url($edit) . '">Edit</a>' : ''
			);
			echo '<td><span class="penn-onetrust-url">' . esc_html($row['url']) . '</span>';
			if (!empty($row['detail'])) {
				echo '<div class="penn-onetrust-detail">' . esc_html($row['detail']) . '</div>';
			}
			if (!empty($row['suggestion'])) {
				echo '<div class="penn-onetrust-suggestion">' . esc_html($row['suggestion']) . '</div>';
			}
			if (!empty($row['preview_changes'])) {
				echo '<details class="penn-onetrust-preview"><summary>Planned change</summary><ul>';
				foreach ($row['preview_changes'] as $change) {
					echo '<li>' . esc_html($change['from']) . ' → ' . esc_html($change['to']) . '</li>';
				}
				echo '</ul></details>';
			}
			echo '</td></tr>';
		}
		echo '</tbody></table>';
		if (!empty($results['truncated'])) {
			echo '<p class="penn-onetrust-meta">Showing the first ' . count($rows) . ' findings; export the CSV for the complete list.</p>';
		}
		echo '</div>';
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
	render_header('Penn OneTrust', 'OneTrust script injection and embed remediation for this site.');

	if (!empty($_GET['updated'])) {
		echo '<div class="notice notice-success is-dismissible"><p>Settings saved.</p></div>';
	}
	if (($_GET['error'] ?? '') === 'category') {
		echo '<div class="notice notice-error"><p><strong>Nothing was saved.</strong> Enter a OneTrust category ID in the format <code>C0004</code>, then submit the form again. Any other edits on this page still need to be re-entered.</p></div>';
	}
	if (($_GET['error'] ?? '') === 'suppress_hosts') {
		echo '<div class="notice notice-error"><p><strong>Nothing was saved.</strong> List at least one hostname to suppress the banner on, or turn the option off. Any other edits on this page still need to be re-entered.</p></div>';
	}
	if (!empty($_GET['verified'])) {
		if (!empty($verify['ok'])) {
			printf('<div class="notice notice-success"><p>%s</p></div>', esc_html($verify['note'] ?? 'Verified: OtAutoBlock.js is the first script in the head of your home page.'));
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
	echo '<tr><th>Domain script ID</th><td><input type="text" class="regular-text" name="penn_onetrust[domain_script]" value="' . esc_attr($options['domain_script']) . '" placeholder="e.g. 019efefd-…"><p class="description">Pre-filled with the university-wide OneTrust ID, which every site on the upenn.edu domain shares. Change it only if OneTrust has issued your site its own ID. The plugin never sends it anywhere except cdn.cookielaw.org. To test, add “-test” to the end of the ID (e.g. <code>019efefd-…-test</code>) — OneTrust then serves the test script and consent banner, so nothing is recorded against production consent data. Remove “-test” before launch.</p></td></tr>';
	echo '<tr><th>Injection</th><td>';
	echo '<label><input type="radio" name="penn_onetrust[script_injection]" value="plugin" ' . checked($options['script_injection'], 'plugin', FALSE) . '> Inject with this plugin (recommended)</label><br>';
	echo '<label><input type="radio" name="penn_onetrust[script_injection]" value="manual" ' . checked($options['script_injection'], 'manual', FALSE) . '> Manual — I will paste the snippet into my theme</label>';
	echo '<p class="description"><strong>Ordering guarantee and its limits:</strong> OneTrust requires OtAutoBlock.js to be the first script in the head. The plugin hooks wp_head at the earliest priority, which beats every plugin- and WordPress-added script — but it cannot beat scripts hard-coded in your theme’s header.php above wp_head(). Use “Verify head order” after enabling, or manual mode with the snippet pasted at the very top of header.php for a hard guarantee.</p>';
	echo '<p><a class="button" href="' . esc_url($verify_url) . '">Verify head order now</a></p>';
	echo '<pre class="penn-onetrust-snippet">' . esc_html($snippet) . '</pre>';
	echo '</td></tr>';
	echo '<tr><th>Skip on admin screens</th><td><label><input type="checkbox" name="penn_onetrust[skip_admin]" value="1" ' . checked((bool) $options['skip_admin'], TRUE, FALSE) . '> Do not inject on wp-admin requests</label></td></tr>';
	echo '<tr><th>Non-production sites</th><td><label><input type="checkbox" name="penn_onetrust[suppress_banner]" value="1" ' . checked((bool) $options['suppress_banner'], TRUE, FALSE) . '> Hide the banner on non-production hostnames</label>';
	echo '<p class="description">On the hostnames listed below, the OneTrust scripts are not injected at all: no banner, no auto-blocking, and blocked-content placeholders load their embeds unconditionally. Meant for development and staging sites where the persistent banner gets in the way of testing. Applies to plugin injection only — in manual mode, remove the snippet from your theme on those sites instead.</p>';
	echo '<p class="description"><label for="penn-onetrust-suppress-hosts">Non-production hostnames — one per line; lines starting with # are ignored:</label><br><textarea id="penn-onetrust-suppress-hosts" class="large-text" rows="5" name="penn_onetrust[suppress_banner_hosts]">' . esc_textarea($options['suppress_banner_hosts']) . '</textarea>';
	echo 'A pattern like <code>*.staging.example.com</code> matches subdomains only, never the bare domain. On Pantheon, enter dev/test/multidev platform domains exactly (e.g. <code>dev-my-site.pantheonsite.io</code>) rather than a wildcard, which would also match your live environment. Because settings are normally deployed unchanged to every environment, list only hostnames that do not serve production — never your production hostname.</p></td></tr>';
	echo '</table></details>';

	echo '<details open class="penn-onetrust-form-section"><summary>Embed remediation</summary><table class="form-table">';
	echo '<tr><th>Mode</th><td>';
	echo '<label><input type="radio" name="penn_onetrust[mode]" value="report_only" ' . checked($options['mode'], 'report_only', FALSE) . '> Report only — audit and notify, never modify content</label><br>';
	echo '<label><input type="radio" name="penn_onetrust[mode]" value="auto_fix" ' . checked($options['mode'], 'auto_fix', FALSE) . '> Auto-fix — rewrite Vimeo and YouTube embeds and enable bulk fixes</label>';
	echo '<p class="description">Start in report-only mode, review the audit (Tools → OneTrust audit), then switch. All automatic rewrites are logged and reversible.</p></td></tr>';
	echo '<tr><th>Vimeo DNT value</th><td><select name="penn_onetrust[vimeo_dnt_value]"><option value="1" ' . selected($options['vimeo_dnt_value'], '1', FALSE) . '>dnt=1 (Vimeo’s documented form)</option><option value="true" ' . selected($options['vimeo_dnt_value'], 'true', FALSE) . '>dnt=true</option></select></td></tr>';
	echo '<tr><th>Filter content at render time</th><td><label><input type="checkbox" name="penn_onetrust[render_filter]" value="1" ' . checked((bool) $options['render_filter'], TRUE, FALSE) . '> Rewrite post content as it renders (auto-fix mode only) — a safety net in addition to bulk fixes</label></td></tr>';
	echo '</table></details>';

	echo '<details class="penn-onetrust-form-section"' . ($options['add_consent_placeholders'] ? ' open' : '') . '><summary>Blocked-content placeholders</summary><table class="form-table">';
	echo '<tr><th>Placeholders</th><td><label><input type="checkbox" name="penn_onetrust[add_consent_placeholders]" value="1" ' . checked((bool) $options['add_consent_placeholders'], TRUE, FALSE) . '> Add placeholders for iframe embeds that OneTrust will block</label>';
	echo '<p class="description">When auto-fix mode is enabled and fixes are applied, manual iframe embeds in the “Breaks embedded content” and “May break a form or transaction” buckets are wrapped in a visitor-facing placeholder and loaded only after the selected OneTrust category is active. UserWay accessibility widgets are skipped and should be exempt from blocking instead.</p></td></tr>';
	echo '<tr><th>OneTrust category ID</th><td><input type="text" class="small-text" maxlength="5" name="penn_onetrust[consent_placeholder_category]" value="' . esc_attr($options['consent_placeholder_category']) . '"><p class="description">Usually <code>C0004</code> for targeting/marketing cookies. Use the category ID configured in your OneTrust template.</p></td></tr>';
	echo '<tr><th>Placeholder heading</th><td><input type="text" class="regular-text" name="penn_onetrust[consent_placeholder_heading]" value="' . esc_attr($options['consent_placeholder_heading']) . '"></td></tr>';
	echo '<tr><th>Placeholder message</th><td><textarea class="large-text" rows="2" name="penn_onetrust[consent_placeholder_message]">' . esc_textarea($options['consent_placeholder_message']) . '</textarea></td></tr>';
	echo '<tr><th>Preference button label</th><td><input type="text" class="regular-text" name="penn_onetrust[consent_placeholder_button_label]" value="' . esc_attr($options['consent_placeholder_button_label']) . '"></td></tr>';
	echo '</table></details>';

	echo '<details class="penn-onetrust-form-section"><summary>Footer link and log</summary><table class="form-table">';
	echo '<tr><th>“Manage Cookies” button</th><td><label><input type="checkbox" name="penn_onetrust[cookie_button]" value="1" ' . checked((bool) $options['cookie_button'], TRUE, FALSE) . '> Print the university-required button in the footer</label><p class="description">Or place the shortcode <code>[penn_onetrust_cookie_settings]</code> in any menu, widget or footer.</p></td></tr>';
	echo '<tr><th>Button label</th><td><input type="text" class="regular-text" name="penn_onetrust[cookie_button_label]" value="' . esc_attr($options['cookie_button_label']) . '"></td></tr>';
	echo '<tr><th>Keep log entries (days)</th><td><input type="number" min="0" max="3650" name="penn_onetrust[log_retention_days]" value="' . esc_attr((string) $options['log_retention_days']) . '"><p class="description">0 keeps them forever. WordPress revisions provide an additional safety net for rolled-back content.</p></td></tr>';
	echo '</table></details>';

	submit_button('Save settings');
	echo '</form></div>';
}
