<?php
/**
 * RightBlogger Uninstall
 *
 * Fired when the plugin is uninstalled.
 *
 * @package RightBlogger
 */

// If uninstall not called from WordPress, exit
if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

// Delete options
delete_option('rightblogger_connection_key');
delete_option('rightblogger_project_id');
delete_option('rightblogger_project_name');
delete_option('rightblogger_connected_at');
delete_option('rightblogger_indexnow_key');
delete_option('rightblogger_branding');
delete_option('rightblogger_studio_block_enabled');
delete_option('rightblogger_notice_dismissed');

// Delete transients. rightblogger_update_check is the self-hosted build's
// cached update check; it never exists on a wordpress.org install.
delete_transient('rightblogger_update_check');
delete_transient('rightblogger_studio_tools');
delete_transient('rightblogger_conn_status');

