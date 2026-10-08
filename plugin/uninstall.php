<?php
/**
 * Uninstall cleanup for the Penn OneTrust WordPress plugin.
 *
 * Deletes the stored options and the action-log table. The plugin never
 * stores anything else; remediated content keeps its own revision history.
 *
 * @package PennOnetrust
 */

defined('WP_UNINSTALL_PLUGIN') || exit;

function penn_onetrust_uninstall_current_site(): void {
	delete_option('penn_onetrust');
	delete_option('penn_onetrust_last_scan');
	delete_option('penn_onetrust_head_check');
	delete_option('penn_onetrust_scan_job');
	delete_option('penn_onetrust_apply_job');
	delete_option('penn_onetrust_last_apply');
	delete_option('penn_onetrust_activity');
	delete_option('penn_onetrust_activity_schema');
	delete_option('penn_onetrust_activity_retention_policies');

	global $wpdb;
	$wpdb->query('DROP TABLE IF EXISTS ' . $wpdb->prefix . 'penn_onetrust_log');
	$wpdb->query('DROP TABLE IF EXISTS ' . $wpdb->prefix . 'penn_onetrust_activity');
}

if (!is_multisite()) {
	penn_onetrust_uninstall_current_site();
	return;
}

$offset = 0;
$batchSize = 100;
do {
	$siteIds = get_sites(['fields' => 'ids', 'number' => $batchSize, 'offset' => $offset]);
	foreach ($siteIds as $siteId) {
		switch_to_blog((int) $siteId);
		try {
			penn_onetrust_uninstall_current_site();
		}
		finally {
			restore_current_blog();
		}
	}
	$offset += count($siteIds);
} while (count($siteIds) === $batchSize);

delete_site_option('penn_onetrust_network');
delete_site_option('penn_onetrust_network_activity');
delete_site_option('penn_onetrust_network_activity_schema');
delete_site_option('penn_onetrust_log_retention_policies');
delete_site_transient('penn_onetrust_network_rollup');

global $wpdb;
$wpdb->query('DROP TABLE IF EXISTS ' . $wpdb->base_prefix . 'penn_onetrust_network_activity');
