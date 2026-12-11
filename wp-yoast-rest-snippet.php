<?php
/**
 * Plugin Name: WP Auto-Blogger — Yoast REST + Scheduled Indexing
 * Description: Exposes Yoast SEO meta fields to the WordPress REST API
 *              (so the WP Auto-Blogger app can set them), and pings
 *              IndexNow + Google Indexing API when a scheduled post
 *              goes live via publish_future_post.
 * Version: 1.0.0
 * Author: WP Auto-Blogger
 *
 * INSTALL (pick one):
 *  1. WP Admin > Plugins > Add New > Upload this file as a .zip, or
 *  2. Drop it in wp-content/mu-plugins/ (must-use plugin, auto-active), or
 *  3. Paste it into the Code Snippets plugin (run everywhere).
 *
 * CONFIG (optional — define in wp-config.php, or set the matching
 * WordPress options; constants win over options):
 *  define('WP_AUTOBLOGGER_INDEXNOW_KEY', 'your-indexnow-key');
 *  define('WP_AUTOBLOGGER_GOOGLE_SA_JSON',
 *         '/path/to/service_account.json'); // outside web root if possible
 *
 *  IndexNow also needs a file named {KEY}.txt containing just the key
 *  at your site root. Google needs the service account added as an
 *  Owner in Search Console, with the Indexing API enabled in GCP.
 */

if (!defined('ABSPATH')) {
    exit;
}

// ---------------------------------------------------------------------
// 1. Expose Yoast SEO meta fields to the REST API
// ---------------------------------------------------------------------
// register_meta() with show_in_rest=true is what makes
// POST /wp-json/wp/v2/posts { "meta": { "_yoast_wpseo_title": ... } }
// actually persist. Without this, WordPress silently drops the keys.
function wp_autoblogger_register_yoast_meta() {
    $fields = array(
        '_yoast_wpseo_title',
        '_yoast_wpseo_metadesc',
        '_yoast_wpseo_focuskw',
    );
    foreach ($fields as $field) {
        register_meta('post', $field, array(
            'type'              => 'string',
            'description'       => 'Yoast SEO field managed by WP Auto-Blogger.',
            'single'            => true,
            'show_in_rest'      => true,
            'sanitize_callback' => 'sanitize_text_field',
            'auth_callback'     => function () {
                return current_user_can('edit_posts');
            },
        ));
    }
}
add_action('init', 'wp_autoblogger_register_yoast_meta');

// ---------------------------------------------------------------------
// 2. Helpers: config + indexing pings
// ---------------------------------------------------------------------
function wp_autoblogger_indexnow_key() {
    if (defined('WP_AUTOBLOGGER_INDEXNOW_KEY')) {
        return WP_AUTOBLOGGER_INDEXNOW_KEY;
    }
    return (string) get_option('wp_autoblogger_indexnow_key', '');
}

function wp_autoblogger_google_sa_path() {
    if (defined('WP_AUTOBLOGGER_GOOGLE_SA_JSON')) {
        return WP_AUTOBLOGGER_GOOGLE_SA_JSON;
    }
    return (string) get_option('wp_autoblogger_google_sa_json', '');
}

function wp_autoblogger_ping_indexnow($url) {
    $key = wp_autoblogger_indexnow_key();
    if (empty($key)) {
        error_log('[wp-autoblogger] IndexNow skipped: no key configured.');
        return false;
    }
    $host = wp_parse_url(home_url(), PHP_URL_HOST);
    $response = wp_remote_post('https://api.indexnow.org/indexnow', array(
        'timeout' => 15,
        'headers' => array('Content-Type' => 'application/json; charset=utf-8'),
        'body'    => wp_json_encode(array(
            'host'        => $host,
            'key'         => $key,
            'keyLocation' => home_url('/' . $key . '.txt'),
            'urlList'     => array($url),
        )),
    ));
    if (is_wp_error($response)) {
        error_log('[wp-autoblogger] IndexNow error: ' . $response->get_error_message());
        return false;
    }
    $code = (int) wp_remote_retrieve_response_code($response);
    if ($code !== 200 && $code !== 202) {
        error_log('[wp-autoblogger] IndexNow rejected (' . $code . '): ' . wp_remote_retrieve_body($response));
        return false;
    }
    return true;
}

function wp_autoblogger_google_access_token() {
    $path = wp_autoblogger_google_sa_path();
    if (empty($path) || !file_exists($path)) {
        error_log('[wp-autoblogger] Google indexing skipped: service-account JSON not found.');
        return false;
    }
    $sa = json_decode(file_get_contents($path), true);
    if (empty($sa['client_email']) || empty($sa['private_key'])) {
        error_log('[wp-autoblogger] Google indexing skipped: bad service-account JSON.');
        return false;
    }
    // Build a JWT (RS256) and exchange it for an OAuth access token.
    // No Google client library required — plain openssl + wp_remote_post.
    $now = time();
    $header  = rtrim(strtr(base64_encode(wp_json_encode(array('alg' => 'RS256', 'typ' => 'JWT'))), '+/', '-_'), '=');
    $payload = rtrim(strtr(base64_encode(wp_json_encode(array(
        'iss'   => $sa['client_email'],
        'scope' => 'https://www.googleapis.com/auth/indexing',
        'aud'   => 'https://oauth2.googleapis.com/token',
        'iat'   => $now,
        'exp'   => $now + 3600,
    ))), '+/', '-_'), '=');
    $unsigned = $header . '.' . $payload;
    $signature = '';
    if (!openssl_sign($unsigned, $signature, $sa['private_key'], OPENSSL_ALGO_SHA256)) {
        error_log('[wp-autoblogger] Google indexing failed: could not sign JWT.');
        return false;
    }
    $jwt = $unsigned . '.' . rtrim(strtr(base64_encode($signature), '+/', '-_'), '=');
    $response = wp_remote_post('https://oauth2.googleapis.com/token', array(
        'timeout' => 15,
        'body'    => array(
            'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
            'assertion'  => $jwt,
        ),
    ));
    if (is_wp_error($response)) {
        error_log('[wp-autoblogger] Google token error: ' . $response->get_error_message());
        return false;
    }
    $body = json_decode(wp_remote_retrieve_body($response), true);
    return !empty($body['access_token']) ? $body['access_token'] : false;
}

function wp_autoblogger_ping_google($url) {
    $token = wp_autoblogger_google_access_token();
    if (!$token) {
        return false;
    }
    $response = wp_remote_post('https://indexing.googleapis.com/v3/urlNotifications:publish', array(
        'timeout' => 15,
        'headers' => array(
            'Content-Type'  => 'application/json',
            'Authorization' => 'Bearer ' . $token,
        ),
        'body' => wp_json_encode(array('url' => $url, 'type' => 'URL_UPDATED')),
    ));
    if (is_wp_error($response)) {
        error_log('[wp-autoblogger] Google indexing error: ' . $response->get_error_message());
        return false;
    }
    $code = (int) wp_remote_retrieve_response_code($response);
    if ($code !== 200) {
        error_log('[wp-autoblogger] Google indexing rejected (' . $code . '): ' . wp_remote_retrieve_body($response));
        return false;
    }
    return true;
}

// ---------------------------------------------------------------------
// 3. When a scheduled post goes live, ping both indexers
// ---------------------------------------------------------------------
// publish_future_post fires when WP's cron publishes a post whose
// status was 'future'. Immediate publishes are handled by the Python
// app instead, so this hook only covers the scheduled case —
// pinging here avoids Google crawling a 404 before launch.
function wp_autoblogger_on_future_publish($post) {
    $post_id = is_object($post) ? (int) $post->ID : (int) $post;
    $url = get_permalink($post_id);
    if (empty($url)) {
        return;
    }
    $indexnow = wp_autoblogger_ping_indexnow($url);
    $google   = wp_autoblogger_ping_google($url);
    error_log(sprintf(
        '[wp-autoblogger] Scheduled post %d went live (%s). IndexNow: %s, Google: %s.',
        $post_id, $url, $indexnow ? 'ok' : 'failed/skipped', $google ? 'ok' : 'failed/skipped'
    ));
}
add_action('publish_future_post', 'wp_autoblogger_on_future_publish');
