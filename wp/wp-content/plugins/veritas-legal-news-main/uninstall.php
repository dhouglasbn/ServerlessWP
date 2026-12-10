<?php
// WordPress defines this constant only when it uninstalls a plugin.
if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit; // stricter than ABSPATH
}

// The plugin is inactive when this runs, so its vln_ functions aren't loaded.
// Pages that use our shortcodes belong to the site owner, so we leave them alone.

global $wpdb;

$table = $wpdb->prefix . 'vln_subscribers';
$wpdb->query("DROP TABLE IF EXISTS $table");

delete_option('vln_db_version');
delete_option('vln_last_sent_date');
delete_option('vln_news_backup');
delete_transient('vln_news');
wp_clear_scheduled_hook('vln_weekly_newsletter');
