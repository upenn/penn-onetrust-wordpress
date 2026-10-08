<?php

declare(strict_types=1);

define('ABSPATH', __DIR__ . '/wordpress/');
define('MINUTE_IN_SECONDS', 60);

$GLOBALS['penn_test_options'] = [];
$GLOBALS['penn_test_scheduled_events'] = [];
$GLOBALS['wpdb'] = new class {
	public string $prefix = 'wp_';
	public string $base_prefix = 'wp_';
	public array $inserts = [];

	public function insert(string $table, array $data): int {
		$this->inserts[] = compact('table', 'data');
		return 1;
	}
};

function add_action(): void {}

function add_filter(): void {}

function add_shortcode(): void {}

function apply_filters($hook, $value) {
	return $value;
}

function register_activation_hook(): void {}

function register_deactivation_hook(): void {}

function is_admin(): bool {
	return false;
}

function is_multisite(): bool {
	return false;
}

function wp_doing_cron(): bool {
	return false;
}

function __($text): string {
	return (string) $text;
}

function get_option($key, $default = false) {
	return $GLOBALS['penn_test_options'][$key] ?? $default;
}

function wp_parse_args($args, $defaults = []): array {
	return array_merge((array) $defaults, (array) $args);
}

function update_option($key, $value): bool {
	$GLOBALS['penn_test_options'][$key] = $value;
	return true;
}

function delete_option($key): bool {
	unset($GLOBALS['penn_test_options'][$key]);
	return true;
}

function wp_clear_scheduled_hook($hook): void {
	unset($GLOBALS['penn_test_scheduled_events'][$hook]);
}

function wp_schedule_single_event($time, $hook): bool {
	$GLOBALS['penn_test_scheduled_events'][$hook] = (int) $time;
	return true;
}

function wp_strip_all_tags($text): string {
	return strip_tags((string) $text);
}

function get_current_user_id(): int {
	return 1;
}

function wp_json_encode($value): string {
	return json_encode($value, JSON_THROW_ON_ERROR);
}

function sanitize_text_field($value): string {
	return trim((string) $value);
}

function sanitize_key($value): string {
	return strtolower((string) preg_replace('/[^a-z0-9_\-]/i', '', (string) $value));
}

function esc_url_raw($value): string {
	return (string) $value;
}

function wp_generate_uuid4(): string {
	return '00000000-0000-4000-8000-000000000000';
}

require_once dirname(__DIR__) . '/plugin/penn-onetrust.php';
require_once dirname(__DIR__) . '/plugin/includes/admin.php';