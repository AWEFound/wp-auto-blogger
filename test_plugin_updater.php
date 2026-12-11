<?php
/**
 * Offline test for the self-hosted updater (GitHub Releases).
 * Run: php test_plugin_updater.php
 * Stubs WordPress + a fake GitHub API response (v2.2.0 release).
 */
define('ABSPATH', __DIR__ . '/');
define('WPAB_VERSION', '2.1.0');
define('WPAB_PATH', __DIR__ . '/wordpress-plugin/wp-auto-blogger/');
define('HOUR_IN_SECONDS', 3600);

class WP_Error {
    private $m; public function __construct($c = '', $m = '') { $this->m = $m; }
    public function get_error_message() { return $this->m; }
}
function is_wp_error($t) { return $t instanceof WP_Error; }
function wpab_get_settings() { return array('update_repo' => $GLOBALS['test_repo'] ?? 'AWEFound/wp-auto-blogger', 'update_token' => ''); }
$GLOBALS['transients'] = array();
function get_transient($k) { return $GLOBALS['transients'][$k] ?? false; }
function set_transient($k, $v, $t) { $GLOBALS['transients'][$k] = $v; return true; }
function delete_transient($k) { unset($GLOBALS['transients'][$k]); }
function delete_site_transient($k) {}
function wp_remote_get($url, $args = array()) {
    // Fake GitHub latest-release response.
    return array('code' => 200, 'body' => json_encode(array(
        'tag_name' => 'v2.2.0', 'name' => 'v2.2.0', 'html_url' => 'https://github.com/AWEFound/wp-auto-blogger/releases/tag/v2.2.0',
        'body' => 'New features.', 'published_at' => '2026-12-11T00:00:00Z',
        'assets' => array(array('name' => 'wp-auto-blogger.zip', 'browser_download_url' => 'https://github.com/AWEFound/wp-auto-blogger/releases/download/v2.2.0/wp-auto-blogger.zip')),
        'zipball_url' => 'https://api.github.com/repos/AWEFound/wp-auto-blogger/zipball/v2.2.0',
    )));
}
function wp_remote_retrieve_response_code($r) { return $r['code']; }
function wp_remote_retrieve_body($r) { return $r['body']; }
function wp_json_encode($d) { return json_encode($d); }
function get_bloginfo($k) { return '6.7'; }
function plugin_basename($f) { return 'wp-auto-blogger/wp-auto-blogger.php'; }
function trailingslashit($s) { return rtrim($s, '/') . '/'; }
function wp_kses_post($s) { return $s; }
function wpautop($s) { return $s; }
function add_filter($h, $c, $p = 10, $a = 1) {}

require __DIR__ . '/wordpress-plugin/wp-auto-blogger/includes/class-wpab-updater.php';

function check($name, $cond, $detail = '') {
    echo ($cond ? "PASS  " : "FAIL  ") . $name . ($detail ? " ($detail)" : "") . "\n";
    if (!$cond) { exit(1); }
}

$GLOBALS['test_repo'] = 'https://github.com/AWEFound/wp-auto-blogger.git';
check('updater accepts full GitHub URL', WPAB_Updater::repo() === 'AWEFound/wp-auto-blogger', WPAB_Updater::repo());
$GLOBALS['test_repo'] = 'AWEFound/wp-auto-blogger/';
check('updater trims trailing slash', WPAB_Updater::repo() === 'AWEFound/wp-auto-blogger');
unset($GLOBALS['test_repo']);

$rel = WPAB_Updater::latest_release(true);
check('updater parses release version', !is_wp_error($rel) && $rel['version'] === '2.2.0', is_wp_error($rel) ? $rel->get_error_message() : $rel['version']);
check('updater picks release zip asset', strpos($rel['package'], 'wp-auto-blogger.zip') !== false, $rel['package']);
check('updater sees update available', WPAB_Updater::is_update_available($rel));
check('updater caches release', get_transient(WPAB_Updater::CACHE_KEY) !== false);

$transient = (object) array('checked' => array('wp-auto-blogger/wp-auto-blogger.php' => '2.1.0'), 'response' => array());
$out = WPAB_Updater::check_for_update($transient);
check('updater injects Update Now entry', isset($out->response['wp-auto-blogger/wp-auto-blogger.php'])
    && $out->response['wp-auto-blogger/wp-auto-blogger.php']->new_version === '2.2.0');

$info = WPAB_Updater::plugin_info(null, 'plugin_information', (object) array('slug' => 'wp-auto-blogger'));
check('updater plugin_info returns version', is_object($info) && $info->version === '2.2.0');

$now = WPAB_Updater::check_now();
check('updater check_now reports update', !is_wp_error($now) && $now['update_available'] === true && $now['current'] === '2.1.0');

echo "\nAll updater tests passed.\n";
