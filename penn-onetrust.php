<?php
/**
 * Plugin Name:       Penn OneTrust Implementation & Remediation
 * Plugin URI:        https://github.com/upenn/penn-onetrust-wordpress
 * Description:       Injects the OneTrust cookie consent scripts at the top of the head, audits content for embeds affected by OneTrust auto-blocking, auto-remediates where safe (Vimeo DNT, YouTube nocookie), and logs every action with rollback. Companion to the Drupal module of the same name.
 * Version:           1.0.0
 * Requires at least: 6.2
 * Requires PHP:      8.0
 * Author:            University of Pennsylvania — Web Compliance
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
		'mode'               => 'report_only', // 'report_only' | 'auto_fix'.
		'vimeo_dnt_value'    => '1',
		'skip_admin'         => true,
		'cookie_button'      => false,
		'cookie_button_label'=> 'Manage Cookies',
		'render_filter'      => true,
		'log_retention_days' => 365,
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
 */
function log_action(string $action, array $entry): int {
	global $wpdb;
	return (int) $wpdb->insert(log_table(), [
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
}

register_activation_hook(__FILE__, function (): void {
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
});

register_deactivation_hook(__FILE__, function (): void {
	wp_clear_scheduled_hook('penn_onetrust_purge');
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
add_filter('the_content', function (string $content): string {
	$options = options();
	if ($options['mode'] !== 'auto_fix' || !$options['render_filter'] || is_feed()) {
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
