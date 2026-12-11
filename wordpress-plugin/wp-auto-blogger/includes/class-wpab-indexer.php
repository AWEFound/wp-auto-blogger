<?php
/**
 * Smart search indexing (PHP twin of indexer.py + the snippet's hook).
 *
 * Live posts only: Google Indexing API (URL_UPDATED) + IndexNow.
 * Scheduled / draft posts ping nothing — publish_future_post fires
 * when WordPress publishes them, and pings both then.
 */
if (!defined('ABSPATH')) {
    exit;
}

class WPAB_Indexer {

    public static function init() {
        add_action('publish_future_post', array(__CLASS__, 'on_future_publish'));
    }

    public static function should_index_now($status) {
        return 'publish' === $status;
    }

    public static function scheduled_note($date = '') {
        $when = $date ? " at {$date}" : '';
        return "Indexing skipped for now — this post is not live yet, so Google would crawl a 404. "
            . "WordPress will ping IndexNow + Google automatically when it publishes{$when} "
            . '(publish_future_post hook in this plugin).';
    }

    public static function submit_indexnow($url) {
        $key = trim((string) (wpab_get_settings()['indexnow_key'] ?? ''));
        if ('' === $key) {
            return array('provider' => 'IndexNow', 'ok' => false, 'status' => 'skipped', 'detail' => 'INDEXNOW_KEY not set in Settings — skipping IndexNow.');
        }
        $host = wp_parse_url(home_url(), PHP_URL_HOST);
        $response = wp_remote_post('https://api.indexnow.org/indexnow', array(
            'timeout' => 20,
            'headers' => array('Content-Type' => 'application/json; charset=utf-8'),
            'body'    => wp_json_encode(array(
                'host'        => $host,
                'key'         => $key,
                'keyLocation' => home_url('/' . $key . '.txt'),
                'urlList'     => array($url),
            )),
        ));
        if (is_wp_error($response)) {
            return array('provider' => 'IndexNow', 'ok' => false, 'status' => 'error', 'detail' => 'IndexNow request failed: ' . $response->get_error_message());
        }
        $code = (int) wp_remote_retrieve_response_code($response);
        $ok = in_array($code, array(200, 202), true);
        return array(
            'provider' => 'IndexNow',
            'ok'       => $ok,
            'status'   => $code,
            'detail'   => $ok ? 'URL submitted to IndexNow.' : "IndexNow rejected it ({$code}): " . substr(wp_remote_retrieve_body($response), 0, 200),
        );
    }

    /** Service-account JSON: settings value may be raw JSON or a file path. */
    public static function google_service_account() {
        $raw = trim((string) (wpab_get_settings()['google_sa_json'] ?? ''));
        if ('' === $raw) {
            return null;
        }
        if (0 === strpos($raw, '{')) { // str_starts_with() is PHP 8 only; keep PHP 7.4 hosts working
            $sa = json_decode($raw, true);
            return is_array($sa) ? $sa : null;
        }
        if (file_exists($raw)) {
            $sa = json_decode(file_get_contents($raw), true);
            return is_array($sa) ? $sa : null;
        }
        return null;
    }

    public static function google_access_token() {
        $sa = self::google_service_account();
        if (empty($sa['client_email']) || empty($sa['private_key'])) {
            return false;
        }
        $now = time();
        $b64 = function ($data) {
            return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
        };
        $header = $b64(wp_json_encode(array('alg' => 'RS256', 'typ' => 'JWT')));
        $payload = $b64(wp_json_encode(array(
            'iss'   => $sa['client_email'],
            'scope' => 'https://www.googleapis.com/auth/indexing',
            'aud'   => 'https://oauth2.googleapis.com/token',
            'iat'   => $now,
            'exp'   => $now + 3600,
        )));
        $unsigned = $header . '.' . $payload;
        $signature = '';
        if (!openssl_sign($unsigned, $signature, $sa['private_key'], OPENSSL_ALGO_SHA256)) {
            return false;
        }
        $jwt = $unsigned . '.' . $b64($signature);
        $response = wp_remote_post('https://oauth2.googleapis.com/token', array(
            'timeout' => 20,
            'body'    => array('grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer', 'assertion' => $jwt),
        ));
        if (is_wp_error($response)) {
            return false;
        }
        $body = json_decode(wp_remote_retrieve_body($response), true);
        return !empty($body['access_token']) ? $body['access_token'] : false;
    }

    public static function submit_google($url) {
        $token = self::google_access_token();
        if (!$token) {
            return array(
                'provider' => 'Google Indexing API',
                'ok'       => false,
                'status'   => 'skipped',
                'detail'   => 'Service-account JSON not configured / invalid — skipping Google. Add it under Settings > Auto-Blogger.',
            );
        }
        $response = wp_remote_post('https://indexing.googleapis.com/v3/urlNotifications:publish', array(
            'timeout' => 20,
            'headers' => array('Content-Type' => 'application/json', 'Authorization' => 'Bearer ' . $token),
            'body'    => wp_json_encode(array('url' => $url, 'type' => 'URL_UPDATED')),
        ));
        if (is_wp_error($response)) {
            return array('provider' => 'Google Indexing API', 'ok' => false, 'status' => 'error', 'detail' => 'Google request failed: ' . $response->get_error_message());
        }
        $code = (int) wp_remote_retrieve_response_code($response);
        $ok = 200 === $code;
        return array(
            'provider' => 'Google Indexing API',
            'ok'       => $ok,
            'status'   => $code,
            'detail'   => $ok ? 'Google accepted it.' : "Google rejected it ({$code}): " . substr(wp_remote_retrieve_body($response), 0, 300),
        );
    }

    /** Decide + run indexing for a just-created post array. */
    public static function index_for_post($post) {
        $status = strtolower((string) ($post['status'] ?? ''));
        if (!self::should_index_now($status)) {
            return array('indexed' => false, 'note' => self::scheduled_note($post['date'] ?? ''), 'results' => array());
        }
        $url = $post['link'] ?? '';
        if (!$url) {
            return array('indexed' => false, 'note' => 'No post URL returned — indexing skipped.', 'results' => array());
        }
        $results = array(self::submit_google($url), self::submit_indexnow($url));
        $ok_count = count(array_filter($results, function ($r) { return !empty($r['ok']); }));
        $note = $ok_count
            ? "Indexing submitted for {$url} — {$ok_count}/" . count($results) . ' provider(s) accepted it.'
            : "Indexing attempted for {$url}, but no provider accepted it — check the details below.";
        self::log_result((int) ($post['id'] ?? 0), $url, $results);
        return array('indexed' => $ok_count > 0, 'note' => $note, 'results' => $results);
    }

    /** Append an indexing attempt to the log option (max 50) + post meta. */
    public static function log_result($post_id, $url, $results) {
        $log = get_option('wpab_index_log', array());
        if (!is_array($log)) {
            $log = array();
        }
        array_unshift($log, array(
            'post_id' => (int) $post_id, 'url' => $url,
            'at' => current_time('mysql'), 'results' => $results,
        ));
        update_option('wpab_index_log', array_slice($log, 0, 50));
        if ($post_id) {
            $ok = (bool) count(array_filter($results, function ($r) { return !empty($r['ok']); }));
            update_post_meta($post_id, '_wpab_index_status', $ok ? 'indexed' : 'failed');
            update_post_meta($post_id, '_wpab_indexed_at', current_time('mysql'));
        }
    }

    /** Fires when WP cron publishes a scheduled post. */
    public static function on_future_publish($post) {
        $post_id = is_object($post) ? (int) $post->ID : (int) $post;
        $url = get_permalink($post_id);
        if (!$url) {
            return;
        }
        $indexnow = self::submit_indexnow($url);
        $google = self::submit_google($url);
        self::log_result($post_id, $url, array($google, $indexnow));
        error_log(sprintf(
            '[wp-auto-blogger] Scheduled post %d went live (%s). IndexNow: %s, Google: %s.',
            $post_id, $url,
            !empty($indexnow['ok']) ? 'ok' : 'failed/skipped',
            !empty($google['ok']) ? 'ok' : 'failed/skipped'
        ));
    }
}
