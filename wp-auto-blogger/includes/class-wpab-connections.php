<?php
/**
 * API connections (new in v2.0.0) — everything the plugin needs to
 * connect to, testable from the dashboard.
 *
 * - Anthropic / OpenAI: a minimal 1-token API call proves the key works.
 * - IndexNow: key set + the {KEY}.txt file reachable at the site root.
 * - Google Indexing API: service-account JSON present + a token exchange.
 * - Yoast SEO: plugin active? (meta is saved either way, Yoast just
 *   reads it if present.)
 * Test results are stored in wpab_connection_tests with a timestamp.
 */
if (!defined('ABSPATH')) {
    exit;
}

class WPAB_Connections {

    public static function yoast_active() {
        return function_exists('wpseo_init') || defined('WPSEO_VERSION') || is_plugin_active('wordpress-seo/wp-seo.php');
    }

    public static function test_anthropic() {
        $s = wpab_get_settings();
        if (empty($s['anthropic_key'])) {
            return array('ok' => false, 'detail' => 'No Anthropic API key saved. Add one under Connections.');
        }
        $r = wp_remote_post('https://api.anthropic.com/v1/messages', array(
            'timeout' => 30,
            'headers' => array(
                'Content-Type' => 'application/json',
                'x-api-key' => $s['anthropic_key'],
                'anthropic-version' => '2023-06-01',
            ),
            'body' => wp_json_encode(array(
                'model' => $s['anthropic_model'] ?: 'claude-sonnet-4-5',
                'max_tokens' => 1,
                'messages' => array(array('role' => 'user', 'content' => 'Hi')),
            )),
        ));
        if (is_wp_error($r)) {
            return array('ok' => false, 'detail' => 'Request failed: ' . $r->get_error_message());
        }
        $code = (int) wp_remote_retrieve_response_code($r);
        if (200 === $code) {
            return array('ok' => true, 'detail' => 'Connected — Anthropic accepted the key (model: ' . ($s['anthropic_model'] ?: 'claude-sonnet-4-5') . ').');
        }
        $body = json_decode(wp_remote_retrieve_body($r), true);
        $msg = $body['error']['message'] ?? wp_remote_retrieve_body($r);
        return array('ok' => false, 'detail' => "Anthropic rejected the key ({$code}): " . substr((string) $msg, 0, 200));
    }

    public static function test_openai() {
        $s = wpab_get_settings();
        if (empty($s['openai_key'])) {
            return array('ok' => false, 'detail' => 'No OpenAI API key saved. Add one under Connections.');
        }
        $r = wp_remote_get('https://api.openai.com/v1/models', array(
            'timeout' => 30,
            'headers' => array('Authorization' => 'Bearer ' . $s['openai_key']),
        ));
        if (is_wp_error($r)) {
            return array('ok' => false, 'detail' => 'Request failed: ' . $r->get_error_message());
        }
        $code = (int) wp_remote_retrieve_response_code($r);
        return 200 === $code
            ? array('ok' => true, 'detail' => 'Connected — OpenAI accepted the key.')
            : array('ok' => false, 'detail' => "OpenAI rejected the key ({$code}). Check the key and try again.");
    }

    public static function test_indexnow() {
        $s = wpab_get_settings();
        $key = trim((string) ($s['indexnow_key'] ?? ''));
        if ('' === $key) {
            return array('ok' => false, 'detail' => 'No IndexNow key saved. Add one under Connections.');
        }
        $r = wp_remote_get(home_url('/' . $key . '.txt'), array('timeout' => 15));
        if (is_wp_error($r)) {
            return array('ok' => false, 'detail' => 'Key file not reachable: ' . $r->get_error_message());
        }
        $code = (int) wp_remote_retrieve_response_code($r);
        $body = trim((string) wp_remote_retrieve_body($r));
        if (200 === $code && $body === $key) {
            return array('ok' => true, 'detail' => "Connected — {$key}.txt is live at the site root and matches the key.");
        }
        if (200 === $code) {
            return array('ok' => false, 'detail' => 'Key file exists but its content does not match the saved key.');
        }
        return array('ok' => false, 'detail' => "Key file not found ({$code}). Create {$key}.txt containing just the key at the site root.");
    }

    public static function test_google() {
        $sa = WPAB_Indexer::google_service_account();
        if (empty($sa['client_email'])) {
            return array('ok' => false, 'detail' => 'No Google service-account JSON saved. Add it under Connections.');
        }
        $token = WPAB_Indexer::google_access_token();
        if (!$token) {
            return array('ok' => false, 'detail' => 'Service-account JSON is present but Google would not issue a token. Check the JSON, that the Indexing API is enabled, and that the service account is an Owner in Search Console.');
        }
        return array('ok' => true, 'detail' => 'Connected — Google issued an access token for ' . $sa['client_email'] . '.');
    }

    public static function test_yoast() {
        if (self::yoast_active()) {
            return array('ok' => true, 'detail' => 'Yoast SEO is active — it will read the title / meta / focus keyword this plugin saves.');
        }
        return array('ok' => false, 'detail' => 'Yoast SEO is not active. The plugin still saves the meta fields, but install Yoast SEO to use them on the front end.');
    }

    /** Run a named test and remember the result + time. */
    public static function run_test($provider) {
        $map = array(
            'anthropic' => array(__CLASS__, 'test_anthropic'),
            'openai' => array(__CLASS__, 'test_openai'),
            'indexnow' => array(__CLASS__, 'test_indexnow'),
            'google' => array(__CLASS__, 'test_google'),
            'yoast' => array(__CLASS__, 'test_yoast'),
        );
        if (!isset($map[$provider])) {
            return array('ok' => false, 'detail' => 'Unknown connection: ' . $provider);
        }
        $result = call_user_func($map[$provider]);
        $tests = get_option('wpab_connection_tests', array());
        if (!is_array($tests)) {
            $tests = array();
        }
        $tests[$provider] = array('ok' => (bool) $result['ok'], 'detail' => $result['detail'], 'at' => current_time('mysql'));
        update_option('wpab_connection_tests', $tests);
        return $result;
    }

    /** All connections with saved test state, for the dashboard. */
    public static function all_statuses() {
        $s = wpab_get_settings();
        $tests = get_option('wpab_connection_tests', array());
        if (!is_array($tests)) {
            $tests = array();
        }
        $configured = function ($provider) use ($s, $tests) {
            if (isset($tests[$provider])) {
                return $tests[$provider];
            }
            return array('ok' => null, 'detail' => 'Not tested yet — click Test.', 'at' => '');
        };
        return array(
            'anthropic' => array(
                'label' => 'Anthropic (Claude)', 'configured' => !empty($s['anthropic_key']),
                'model' => $s['anthropic_model'], 'test' => $configured('anthropic'),
            ),
            'openai' => array(
                'label' => 'OpenAI (GPT-4o)', 'configured' => !empty($s['openai_key']),
                'model' => $s['openai_model'], 'test' => $configured('openai'),
            ),
            'indexnow' => array(
                'label' => 'IndexNow', 'configured' => !empty($s['indexnow_key']),
                'model' => '', 'test' => $configured('indexnow'),
            ),
            'google' => array(
                'label' => 'Google Indexing API', 'configured' => !empty(WPAB_Indexer::google_service_account()),
                'model' => '', 'test' => $configured('google'),
            ),
            'yoast' => array(
                'label' => 'Yoast SEO', 'configured' => self::yoast_active(),
                'model' => '', 'test' => $configured('yoast'),
            ),
        );
    }
}
