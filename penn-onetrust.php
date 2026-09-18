<?php
/**
 * Plugin Name:       Penn OneTrust Implementation & Remediation
 * Plugin URI:        https://github.com/upenn/penn-onetrust-wordpress
 * Description:       Injects the OneTrust cookie consent scripts at the top of the head, audits content for embeds affected by OneTrust auto-blocking, auto-remediates where safe (Vimeo DNT, YouTube nocookie), optionally wraps blocked iframes in consent placeholders, and logs every action with rollback. Companion to the Drupal module of the same name.
 * Version:           1.1.1
 * Requires at least: 6.2
 * Requires PHP:      8.0
 * Author:            University of Pennsylvania
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 *
 * WordPress companion to the Penn OneTrust Implementation & Remediation
 * Drupal module. The embed detection/remediation engine in includes/embed is
 * vendored verbatim from the Drupal module so both platforms behave
 * identically.
 *
 * SCRIPT ORDERING (important): WordPress cannot guarantee a hook-based
 * injection is the literal first element of <head>; anything hard-coded in
 * the theme's header.php before wp_head() wins. The plugin hooks wp_head at
 * the earliest priority and offers a verification check; for a hard
 * guarantee use manual mode and paste the snippet directly into header.php.
 */

namespace PennOnetrust;

defined('ABSPATH') || exit;

/**
 * Property ID ("domain script ID") pre-populated in the settings field on
 * activation — the university-wide OneTrust property (as served on
 * www.upenn.edu). Override with the 'penn_onetrust_default_domain_script'
 * filter if a site ever needs a different one. Appending "-test" to the ID
 * in the settings field loads OneTrust's test script instead of production.
 */
const DEFAULT_DOMAIN_SCRIPT = '019efefd-a67f-723b-a8f3-c265c8af6b83';

/**
 * Bump when the log table schema changes; install_site() re-runs dbDelta on
 * any site whose stored version differs.
 */
const DB_VERSION = '1';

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
require_once __DIR__ . '/includes/embed/ConsentPlaceholder.php';
require_once __DIR__ . '/includes/embed/EmbedEngine.php';

/**
 * Default option values. Nothing site- or account-specific ships here.
 */
function default_options(): array {
	return [
		'domain_script'      => apply_filters('penn_onetrust_default_domain_script', DEFAULT_DOMAIN_SCRIPT),
		'script_injection'   => 'plugin', // 'plugin' | 'manual'.
		'mode'               => 'report_only', // 'report_only' | 'auto_fix'.
		'vimeo_dnt_value'    => '1',
		'skip_admin'         => true,
		'cookie_button'      => false,
		'cookie_button_label'=> 'Manage Cookies',
		'render_filter'      => true,
		'log_retention_days' => 365,
		'add_consent_placeholders'         => false,
		'consent_placeholder_category'     => 'C0004',
		'consent_placeholder_heading'      => 'Content blocked by cookie preferences',
		'consent_placeholder_message'      => 'Update your cookie preferences to view this embedded content.',
		'consent_placeholder_button_label' => 'Manage cookie preferences',
	];
}

/**
 * The options the embed engine needs, in the shape its handlers expect.
 *
 * Mirrors Scanner::handlerOptions() / Remediator::handlerOptions() in the
 * Drupal module so both platforms feed the shared engine identically.
 */
function handler_options(): array {
	$options = options();
	return [
		'vimeo_dnt_value' => (string) $options['vimeo_dnt_value'],
		'add_consent_placeholders' => (bool) $options['add_consent_placeholders'],
		'consent_placeholder_category' => (string) $options['consent_placeholder_category'],
		'consent_placeholder_heading' => (string) $options['consent_placeholder_heading'],
		'consent_placeholder_message' => (string) $options['consent_placeholder_message'],
		'consent_placeholder_button_label' => (string) $options['consent_placeholder_button_label'],
	];
}

/**
 * The plugin options, merged with defaults.
 */
function options(): array {
	return wp_parse_args(get_option('penn_onetrust', []), default_options());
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
 *
 * @return int The log entry ID, or 0 when the insert failed.
 */
function log_action(string $action, array $entry): int {
	global $wpdb;
	$inserted = $wpdb->insert(log_table(), [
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
	return $inserted ? (int) $wpdb->insert_id : 0;
}

/**
 * Creates the log table and schedules the purge for the current site.
 *
 * Idempotent: dbDelta only alters what differs, and the cron event is only
 * scheduled when absent. Runs from the activation hook and from admin_init
 * (see below) so every site ends up with a table, including subsites created
 * after a network activation and installs updated by replacing the files.
 */
function install_site(): void {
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
	update_option('penn_onetrust_db_version', DB_VERSION, FALSE);
}

/**
 * Runs a callback once per site on a network-wide (de)activation, or once on
 * the current site otherwise.
 */
function for_each_site(bool $network_wide, callable $callback): void {
	if ($network_wide && is_multisite()) {
		foreach (get_sites(['fields' => 'ids', 'number' => 0]) as $blog_id) {
			switch_to_blog((int) $blog_id);
			$callback();
			restore_current_blog();
		}
		return;
	}
	$callback();
}

register_activation_hook(__FILE__, function ($network_wide = FALSE): void {
	for_each_site((bool) $network_wide, __NAMESPACE__ . '\install_site');
});

register_deactivation_hook(__FILE__, function ($network_wide = FALSE): void {
	for_each_site((bool) $network_wide, static function (): void {
		wp_clear_scheduled_hook('penn_onetrust_purge');
	});
});

/**
 * Self-heals the install on the current site.
 *
 * A network activation runs the activation hook on the main site only, and
 * replacing the plugin files never runs it at all. Without a table, every
 * fix would still be applied but silently go unlogged and be impossible to
 * roll back, so the table is (re)created the first time an admin screen loads.
 */
add_action('admin_init', function (): void {
	if (get_option('penn_onetrust_db_version') !== DB_VERSION) {
		install_site();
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

/**
 * Injects the OneTrust scripts at the earliest wp_head priority.
 *
 * Ordering caveat: wp_head runs where the theme calls it; scripts hard-coded
 * in header.php above wp_head() still load first. Use the "Verify head order"
 * button on the settings page or manual injection when that applies.
 */
add_action('wp_head', function (): void {
	$options = options();
	if ($options['script_injection'] !== 'plugin' || $options['domain_script'] === '') {
		return;
	}
	if ($options['skip_admin'] && is_admin()) {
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
add_filter('the_content', function ($content) {
	// Some plugins pass NULL or non-strings through the_content; a typed
	// parameter here would turn that into a fatal error on the front end.
	if (!is_string($content) || $content === '') {
		return $content;
	}
	$options = options();
	if ($options['mode'] !== 'auto_fix' || !$options['render_filter'] || is_feed()) {
		return $content;
	}
	$result = engine()->remediateHtml($content, handler_options());
	return $result->getHtml();
}, 9999);

/**
 * Front-end assets for OneTrust consent placeholders.
 *
 * Enqueued whenever the plugin is active rather than only while the setting is
 * on: once fixes have been applied, the gated markup lives in post content, so
 * turning the setting off must not strip the script that restores the iframe
 * src after consent — that would leave the embeds permanently blank. Matches
 * the Drupal module, which attaches its library on the same reasoning. The
 * script itself no-ops when there is nothing gated on the page.
 */
add_action('wp_enqueue_scripts', function (): void {
	$options = options();
	$base = dirname(__FILE__);
	$js = $base . '/assets/placeholders.js';
	$css = $base . '/assets/placeholders.css';

	wp_enqueue_style(
		'penn-onetrust-placeholders',
		plugins_url('assets/placeholders.css', __FILE__),
		[],
		is_file($css) ? (string) filemtime($css) : FALSE
	);
	wp_enqueue_script(
		'penn-onetrust-placeholders',
		plugins_url('assets/placeholders.js', __FILE__),
		[],
		is_file($js) ? (string) filemtime($js) : FALSE,
		FALSE
	);
	wp_add_inline_script(
		'penn-onetrust-placeholders',
		'window.pennOnetrustPlaceholders = ' . wp_json_encode([
			'enabled' => (bool) $options['add_consent_placeholders'],
			'category' => (string) ($options['consent_placeholder_category'] ?: 'C0004'),
			'heading' => (string) ($options['consent_placeholder_heading'] ?: 'Content blocked by cookie preferences'),
			'message' => (string) ($options['consent_placeholder_message'] ?: 'Update your cookie preferences to view this embedded content.'),
			'buttonLabel' => (string) ($options['consent_placeholder_button_label'] ?: 'Manage cookie preferences'),
		]) . ';',
		'before'
	);
});

/**
 * [penn_onetrust_cookie_settings] — the university-required footer link.
 */
add_shortcode('penn_onetrust_cookie_settings', function ($atts): string {
	$options = options();
	$atts = shortcode_atts(['label' => $options['cookie_button_label']], $atts, 'penn_onetrust_cookie_settings');
	$label = trim((string) $atts['label']) !== '' ? $atts['label'] : 'Manage Cookies';
	return '<button type="button" class="ot-sdk-show-settings penn-onetrust-cookie-button">' . esc_html($label) . '</button>';
});

/**
 * Optional automatic footer button.
 */
add_action('wp_footer', function (): void {
	$options = options();
	if (!$options['cookie_button'] || $options['cookie_button_label'] === '') {
		return;
	}
	echo '<button type="button" class="ot-sdk-show-settings penn-onetrust-cookie-button">' . esc_html($options['cookie_button_label']) . '</button>';
});

/**
 * Minimal footer button styling, overridable by the theme.
 */
add_action('wp_enqueue_scripts', function (): void {
	if (!options()['cookie_button']) {
		return;
	}
	wp_register_style('penn-onetrust-cookie-button', FALSE);
	wp_enqueue_style('penn-onetrust-cookie-button');
	wp_add_inline_style('penn-onetrust-cookie-button', '.penn-onetrust-cookie-button{background:none;border:0;padding:0;color:#011f5b;text-decoration:underline;cursor:pointer;font:inherit}.penn-onetrust-cookie-button:hover{color:#990000}');
});

if (is_admin()) {
	require_once __DIR__ . '/includes/admin.php';
}
