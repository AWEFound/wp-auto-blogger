<?php
/**
 * Plugin Name: WP Auto-Blogger
 * Plugin URI: https://example.com/wp-auto-blogger
 * Description: Dashboard for AI SEO blogging — paste rough notes, optimise with Claude / GPT-4o, publish, schedule or draft with Yoast meta, SEO scoring, media alt-text tools, analytics, and Google + IndexNow indexing, all connected and tested from the dashboard.
 * Version: 2.2.1
 * Requires at least: 6.0
 * Requires PHP: 8.0
 * Author: Orohu Edwin Agi
 * Author URI: https://github.com/AWEFound
 * License: GPLv2 or later
 * Text Domain: wp-auto-blogger
 *
 * This is the PHP twin of the Streamlit app in the parent folder.
 * Same workflow, inside WordPress: no REST API / Application Password
 * needed — it uses wp_insert_post() directly, and Yoast meta is saved
 * with update_post_meta(), so the REST snippet is not required here.
 */

if (!defined('ABSPATH')) {
    exit;
}

define('WPAB_VERSION', '2.2.1');
define('WPAB_PATH', plugin_dir_path(__FILE__));
define('WPAB_URL', plugin_dir_url(__FILE__));

require_once WPAB_PATH . 'includes/class-wpab-seo.php';
require_once WPAB_PATH . 'includes/class-wpab-publisher.php';
require_once WPAB_PATH . 'includes/class-wpab-indexer.php';
require_once WPAB_PATH . 'includes/class-wpab-analytics.php';
require_once WPAB_PATH . 'includes/class-wpab-connections.php';
require_once WPAB_PATH . 'includes/class-wpab-updater.php';
require_once WPAB_PATH . 'includes/class-wpab-admin.php';

/**
 * Default settings, used on activation and whenever an option is missing.
 */
function wpab_default_settings() {
    return array(
        'ai_provider'     => 'anthropic', // anthropic | openai
        'anthropic_key'   => '',
        'anthropic_model' => 'claude-sonnet-4-5',
        'openai_key'      => '',
        'openai_model'    => 'gpt-4o',
        'indexnow_key'    => '',
        // Google service-account JSON: paste the JSON here, or a server
        // path to service_account.json (outside the web root if possible).
        'google_sa_json'  => '',
        'update_repo'     => '', // e.g. AWEFound/wp-auto-blogger — leave blank to disable update checks
        'update_token'    => '', // optional GitHub token, only for a private repo
    );
}

function wpab_get_settings() {
    $saved = get_option('wpab_settings', array());
    if (!is_array($saved)) {
        $saved = array();
    }
    return array_merge(wpab_default_settings(), $saved);
}

function wpab_activate() {
    if (false === get_option('wpab_settings')) {
        add_option('wpab_settings', wpab_default_settings());
    }
    // Shows a one-time "where to find it" notice after activation.
    set_transient('wpab_activation_notice', 1, 60);
}
register_activation_hook(__FILE__, 'wpab_activate');

add_action('plugins_loaded', function () {
    WPAB_Admin::init();
    WPAB_Indexer::init();
    WPAB_Updater::init();
});
