<?php
/**
 * Fired on plugin uninstall: remove settings and any leftover transients.
 */
if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

delete_option('wpab_settings');
delete_option('wpab_index_log');
delete_option('wpab_connection_tests');

global $wpdb;
$wpdb->query(
    "DELETE FROM {$wpdb->options} WHERE option_name LIKE '_transient_wpab_%' OR option_name LIKE '_transient_timeout_wpab_%'"
);
