<?php
/**
 * Admin pages for the Penn OneTrust WordPress companion plugin.
 *
 * @package PennOnetrust
 */

namespace PennOnetrust\Admin;

defined('ABSPATH') || exit;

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
		WHERE post_type IN (' . $placeholders_types . ")
		AND post_status NOT IN ('trash','auto-draft')
		AND (" . implode(' OR ', $where) . ')
		ORDER BY ID ASC';
	return array_map('intval', $wpdb->get_col($wpdb->prepare($sql, $params)));
}

/**
 * Writes remediated (or restored) content to a post and returns what was
 * actually stored.
 *
 * wp_update_post() expects slashed input and runs the content_save_pre
 * filters, and both bite here. Unslashed input loses every backslash (block
 * JSON, shortcode attributes). For users without unfiltered_html — every
 * non-super-admin on multisite — KSES strips <iframe> tags outright, which
 * would delete the very embeds being fixed. KSES is lifted for this one write
 * only: the markup comes from the engine, not from the request. The post is
 * then read back so the log records what WordPress really stored (other
 * save filters may still normalise the markup), which is what a later
 * rollback must compare against.
 *
 * @return string|\WP_Error
 *   The saved post_content, or the error.
 */
function update_post_content(int $post_id, string $content) {
	$kses = has_filter('content_save_pre', 'wp_filter_post_kses') !== FALSE;
	if ($kses) {
		kses_remove_filters();
	}
	$updated = wp_update_post(['ID' => $post_id, 'post_content' => wp_slash($content)], TRUE);
	if ($kses) {
		kses_init_filters();
	}
	if (is_wp_error($updated)) {
		return $updated;
	}
	$saved = get_post($post_id);
	return $saved ? (string) $saved->post_content : $content;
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
 * @return array{posts: int, changes: int, errors: int}
 */
function apply_fixes(): array {
	$engine = engine();
	$posts = 0;
	$changes = 0;
	$errors = 0;

	foreach (array_chunk(candidate_post_ids(), 50) as $chunk) {
		// Re-check on every chunk, like the Drupal batch: if someone switches
		// back to report-only mid-run, stop making changes. The option is
		// evicted from the request cache first so the read hits the database.
		wp_cache_delete('penn_onetrust', 'options');
		if (options()['mode'] !== 'auto_fix') {
			break;
		}
		foreach (get_posts(['include' => $chunk, 'post_type' => 'any', 'post_status' => 'any', 'numberposts' => -1, 'suppress_filters' => TRUE]) as $post) {
			$original = (string) $post->post_content;
			$result = $engine->remediateHtml($original, handler_options());
			if (!$result->hasChanges()) {
				continue;
			}
			$saved = update_post_content($post->ID, $result->getHtml());
			if (is_wp_error($saved)) {
				$errors++;
				continue;
			}
			$posts++;
			$changes += count($result->getChanges());
			log_action('fixed', [
				'post_id' => $post->ID,
				'post_type' => $post->post_type,
				'embed_type' => implode(', ', array_unique(array_column($result->getChanges(), 'embed_type'))),
				'original_content' => $original,
				'new_content' => $saved,
				'message' => implode("\n", array_map(static fn($c) => $c['embed_type'] . ': ' . $c['from'] . ' → ' . $c['to'], $result->getChanges())),
			]);
		}
	}
	return ['posts' => $posts, 'changes' => $changes, 'errors' => $errors];
}

/**
 * Analyses head script order in a rendered page.
 *
 * Mirrors HeadOrderVerifier::inspectHtml() in the Drupal module so both
 * platforms distinguish "another script comes first" from "OneTrust is not
 * there at all".
 *
 * @return array{ok: bool, autoblock_present: bool, first_script: string, note: string}
 */
function inspect_head(string $html): array {
	$verdict = ['ok' => FALSE, 'autoblock_present' => FALSE, 'first_script' => '', 'note' => ''];
	if (!preg_match('/<head\b/i', $html, $start, PREG_OFFSET_CAPTURE) || ($end = stripos($html, '</head>', $start[0][1])) === FALSE) {
		$verdict['note'] = 'No <head> element was found in the home page response.';
		return $verdict;
	}
	$head = substr($html, $start[0][1], $end - $start[0][1]);
	$verdict['autoblock_present'] = stripos($head, 'OtAutoBlock.js') !== FALSE;

	if (!preg_match('/<script\b[^>]*>/i', $head, $tag)) {
		$verdict['ok'] = $verdict['autoblock_present'];
		if (!$verdict['ok']) {
			$verdict['note'] = 'No scripts were found in the head; the OneTrust snippet is missing.';
		}
		return $verdict;
	}

	$verdict['first_script'] = $tag[0];
	$verdict['ok'] = stripos($tag[0], 'OtAutoBlock.js') !== FALSE;
	if (!$verdict['ok']) {
		$verdict['note'] = $verdict['autoblock_present']
			? 'Another script loads before OtAutoBlock.js, so OneTrust cannot guarantee cookies are blocked before it runs.'
			: 'OtAutoBlock.js is not in the head at all. Check the domain script ID, or paste the snippet into header.php if you use manual injection.';
	}
	return $verdict;
}

/**
 * Renders one admin action as a self-contained POST form.
 *
 * Every action here changes state (runs a scan, rewrites content, restores
 * content), so it is submitted with POST plus a nonce rather than followed as
 * a link, and the handlers read their parameters from $_POST.
 */
function action_form(string $action, string $label, array $hidden = [], string $class = 'button', string $confirm = ''): void {
	echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="penn-onetrust-action-form">';
	echo '<input type="hidden" name="action" value="penn_onetrust_' . esc_attr($action) . '">';
	wp_nonce_field('penn_onetrust_' . $action);
	foreach ($hidden as $name => $value) {
		echo '<input type="hidden" name="' . esc_attr($name) . '" value="' . esc_attr((string) $value) . '">';
	}
	printf(
		'<button type="submit" class="%s"%s>%s</button></form>',
		esc_attr($class),
		$confirm !== '' ? ' onclick="return confirm(' . esc_attr(wp_json_encode($confirm)) . ')"' : '',
		esc_html($label)
	);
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
	];

	// Same guard as the Drupal form: a malformed category would silently gate
	// embeds behind a OneTrust group that does not exist, so refuse to save it.
	if ($clean['add_consent_placeholders'] && !preg_match('/^C\d{4}$/', $clean['consent_placeholder_category'])) {
		wp_safe_redirect(add_query_arg('error', 'category', admin_url('options-general.php?page=penn-onetrust')));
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
		'compliant' => $outcome['totals']['compliant'] ?? 0,
	], admin_url('tools.php?page=penn-onetrust-audit')));
	exit;
}

/**
 * Applies fixes. Auto-fix mode is required, as on Drupal; there is no override.
 */
function handle_apply(): void {
	guard('apply');
	if (options()['mode'] !== 'auto_fix') {
		wp_safe_redirect(add_query_arg('error', 'mode', admin_url('tools.php?page=penn-onetrust-audit')));
		exit;
	}
	$outcome = apply_fixes();
	wp_safe_redirect(add_query_arg([
		'applied_posts' => $outcome['posts'],
		'applied_changes' => $outcome['changes'],
		'applied_errors' => $outcome['errors'],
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

	if ($row === NULL) {
		$reason = 'log entry #' . $id . ' does not exist or is not a fix';
	}
	elseif ($post === NULL) {
		$reason = 'the post no longer exists';
	}
	else {
		$original = json_decode((string) $row['original_content'], TRUE);
		$new = json_decode((string) $row['new_content'], TRUE);
		$saved = NULL;
		if (!is_string($original)) {
			$reason = 'this entry has no stored original';
		}
		elseif ((string) $post->post_content !== $new) {
			$reason = 'the content was edited after the fix; restore it from the post revision history instead';
		}
		elseif (is_wp_error($saved = update_post_content($post->ID, $original))) {
			$reason = 'WordPress refused the update: ' . $saved->get_error_message();
		}
		else {
			log_action('rolled_back', [
				'post_id' => $post->ID,
				'post_type' => $post->post_type,
				'embed_type' => $row['embed_type'],
				'original_content' => $new,
				'new_content' => $saved,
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
	nocache_headers();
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
	// Ask for a fresh, uncached copy; the check is about the live output.
	$response = wp_remote_get(add_query_arg('penn_onetrust_verify', time(), home_url('/')), [
		'timeout' => 15,
		'headers' => ['Cache-Control' => 'no-cache', 'Pragma' => 'no-cache'],
	]);
	if (is_wp_error($response)) {
		$verdict = ['ok' => FALSE, 'autoblock_present' => FALSE, 'first_script' => '', 'note' => 'Could not fetch the home page: ' . $response->get_error_message()];
	}
	elseif ((int) wp_remote_retrieve_response_code($response) >= 400) {
		$verdict = ['ok' => FALSE, 'autoblock_present' => FALSE, 'first_script' => '', 'note' => 'The home page responded with HTTP ' . wp_remote_retrieve_response_code($response) . '.'];
	}
	else {
		$verdict = inspect_head((string) wp_remote_retrieve_body($response));
	}
	$verdict['time'] = time();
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
	$head = get_option('penn_onetrust_head_check', []);
	$settings_url = admin_url('options-general.php?page=penn-onetrust');
	$statuses = [
		['label' => 'Mode', 'value' => $options['mode'] === 'auto_fix' ? 'Auto-fix' : 'Report only', 'state' => 'ok'],
		['label' => 'Script injection', 'value' => $options['script_injection'] === 'manual' ? 'Manual (theme header.php)' : 'By this plugin', 'state' => 'ok'],
		['label' => 'Domain script ID', 'value' => $options['domain_script'] !== '' ? $options['domain_script'] : 'Not set', 'state' => $options['domain_script'] !== '' ? 'ok' : 'error'],
	];
	if (empty($head)) {
		$statuses[] = ['label' => 'Script order', 'value' => 'Not checked yet', 'state' => 'warn'];
	}
	elseif (!empty($head['ok'])) {
		$statuses[] = ['label' => 'Script order', 'value' => 'Verified first in head (' . get_date_from_gmt(gmdate('Y-m-d H:i:s', (int) $head['time']), 'Y-m-d H:i') . ')', 'state' => 'ok'];
	}
	else {
		$statuses[] = ['label' => 'Script order', 'value' => 'Problem detected — see notice below', 'state' => 'error'];
	}

	render_header('OneTrust embed audit', 'Finds embeds affected by OneTrust auto-blocking. Safe fixes are applied only when you allow them, and every change is logged and reversible.', $statuses);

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
	if (in_array($_GET['kind'] ?? '', ['scanned', 'previewed'], TRUE)) {
		printf('<div class="notice notice-success is-dismissible"><p>%s</p></div>', esc_html(sprintf(
			'%s %d post(s): %d auto-fixable, %d need attention, %d already compliant.',
			$_GET['kind'] === 'previewed' ? 'Previewed fixes across' : 'Scanned',
			(int) ($_GET['posts'] ?? 0),
			(int) ($_GET['fixable'] ?? 0),
			(int) ($_GET['manual'] ?? 0),
			(int) ($_GET['compliant'] ?? 0)
		)));
	}
	if (isset($_GET['applied_posts'])) {
		printf('<div class="notice notice-success is-dismissible"><p>%s</p></div>', esc_html(sprintf('Applied fixes to %d post(s), %d embed change(s). Every change is in the log below.', (int) $_GET['applied_posts'], (int) ($_GET['applied_changes'] ?? 0))));
		if (!empty($_GET['applied_errors'])) {
			printf('<div class="notice notice-warning"><p>%s</p></div>', esc_html(sprintf('%d post(s) could not be updated and were left unchanged.', (int) $_GET['applied_errors'])));
		}
	}
	if (($_GET['error'] ?? '') === 'mode') {
		echo '<div class="notice notice-error"><p>Fixes were not applied: the plugin is in report-only mode. Switch modes on the settings page first.</p></div>';
	}
	if ($options['domain_script'] === '') {
		printf('<div class="penn-onetrust-notice penn-onetrust-notice--error">No OneTrust domain script ID is configured, so the consent scripts are not being injected. Add it in <a href="%s">Penn OneTrust settings</a>.</div>', esc_url($settings_url));
	}
	if (!empty($head) && empty($head['ok'])) {
		printf('<div class="penn-onetrust-notice penn-onetrust-notice--error">%s Fix: switch to manual injection in <a href="%s">settings</a> and place the snippet before all scripts in header.php, or remove hard-coded theme scripts.</div>', esc_html($head['note'] ?? 'OneTrust auto-blocking is not the first script in the page head.'), esc_url($settings_url));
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
	action_form('scan', empty($results) ? 'Run first scan' : 'Re-run scan', ['kind' => 'scan'], 'button button-primary penn-onetrust-button-primary');
	action_form('scan', 'Preview fixes', ['kind' => 'preview']);
	printf('<a class="button" href="%s">Export CSV</a>', esc_url($export_url));
	if ($options['mode'] === 'auto_fix') {
		action_form('apply', 'Apply fixes', [], 'button penn-onetrust-button-danger', 'Apply automatic fixes to all matching posts? Every change is logged and reversible.');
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
			echo '<td>';
			action_form('rollback', 'Roll back', ['log_id' => (int) $entry['id']], 'button button-small penn-onetrust-button-danger', 'Restore this content to its previous value?');
			echo '</td>';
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
	if (!empty($_GET['verified'])) {
		if (!empty($verify['ok'])) {
			echo '<div class="notice notice-success"><p>Verified: OtAutoBlock.js is the first script in the head of your home page.</p></div>';
		}
		else {
			printf(
				'<div class="notice notice-error"><p>%s%s Switch to manual mode and paste the snippet before all scripts in header.php, or remove hard-coded theme scripts.</p></div>',
				esc_html($verify['note'] ?? 'Another script loads before OtAutoBlock.js.'),
				!empty($verify['first_script']) ? ' First script found: <code>' . esc_html($verify['first_script']) . '</code>.' : ''
			);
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
	echo '<tr><th>Domain script ID</th><td><input type="text" class="regular-text" name="penn_onetrust[domain_script]" value="' . esc_attr($options['domain_script']) . '" placeholder="e.g. 019efefd-…"><p class="description">The GUID from your site’s OneTrust snippet, pre-filled with this site’s property ID (edit it if needed). The plugin never sends it anywhere except cdn.cookielaw.org. To test, add “-test” to the end of the ID (e.g. <code>019efefd-…-test</code>) — OneTrust then serves the test script and consent banner, so nothing is recorded against production consent data. Remove “-test” before launch.</p></td></tr>';
	echo '<tr><th>Injection</th><td>';
	echo '<label><input type="radio" name="penn_onetrust[script_injection]" value="plugin" ' . checked($options['script_injection'], 'plugin', FALSE) . '> Inject with this plugin (recommended)</label><br>';
	echo '<label><input type="radio" name="penn_onetrust[script_injection]" value="manual" ' . checked($options['script_injection'], 'manual', FALSE) . '> Manual — I will paste the snippet into my theme</label>';
	echo '<p class="description"><strong>Ordering guarantee and its limits:</strong> OneTrust requires OtAutoBlock.js to be the first script in the head. The plugin hooks wp_head at the earliest priority, which beats every plugin- and WordPress-added script — but it cannot beat scripts hard-coded in your theme’s header.php above wp_head(). Use “Verify head order” after enabling, or manual mode with the snippet pasted at the very top of header.php for a hard guarantee.</p>';
	echo '<p><a class="button" href="' . esc_url($verify_url) . '">Verify head order now</a></p>';
	echo '<pre class="penn-onetrust-snippet">' . esc_html($snippet) . '</pre>';
	echo '</td></tr>';
	echo '<tr><th>Skip on admin screens</th><td><label><input type="checkbox" name="penn_onetrust[skip_admin]" value="1" ' . checked((bool) $options['skip_admin'], TRUE, FALSE) . '> Do not inject on wp-admin requests</label></td></tr>';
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
