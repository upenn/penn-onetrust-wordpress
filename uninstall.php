<?php
/**
 * Uninstall cleanup for the Penn OneTrust WordPress plugin.
 *
 * Deletes the stored options, the scheduled purge and the action-log table on
 * every site the plugin was installed on. The plugin never stores anything
 * else; remediated content keeps its own revision history.
 *
 * @package PennOnetrust
 */

defined('WP_UNINSTALL_PLUGIN') || exit;

/**
 * Removes everything the plugin created on the current site.
 */
function penn_onetrust_uninstall_site(): void {
	global $wpdb;
	wp_clear_scheduled_hook('penn_onetrust_purge');
	delete_option('penn_onetrust');
	delete_option('penn_onetrust_last_scan');
	delete_option('penn_onetrust_head_check');
	delete_option('penn_onetrust_db_version');
	$wpdb->query('DROP TABLE IF EXISTS ' . $wpdb->prefix . 'penn_onetrust_log');
}

if (is_multisite()) {
	foreach (get_sites(['fields' => 'ids', 'number' => 0]) as $blog_id) {
		switch_to_blog((int) $blog_id);
		penn_onetrust_uninstall_site();
		restore_current_blog();
	}
}
else {
	penn_onetrust_uninstall_site();
}
