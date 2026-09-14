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

delete_option('penn_onetrust');
delete_option('penn_onetrust_last_scan');
delete_option('penn_onetrust_head_check');

global $wpdb;
$wpdb->query('DROP TABLE IF EXISTS ' . $wpdb->prefix . 'penn_onetrust_log');
