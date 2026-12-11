<?php
/**
 * Self-hosted updates (new in v2.1.0) — "Update Now" in WordPress.
 *
 * WordPress only checks wordpress.org for updates by default. A plugin
 * that is not on wordpress.org never gets an "Update Now" button.
 * This class adds one, using GitHub Releases as the update server:
 *
 *   1. You tag a release in GitHub, e.g. v2.1.0 (the workflow in
 *      .github/workflows/release.yml builds wp-auto-blogger.zip and
 *      attaches it to the release automatically).
 *   2. WordPress asks this class, via the update_plugins transient,
 *      whether a newer release exists. If it does, the Plugins page
 *      shows "Update Now" — exactly like a wordpress.org plugin.
 *   3. Clicking it downloads the release zip and replaces the plugin.
 *
 * Settings (Auto-Blogger → Connections → Updates):
 *   update_repo  — "owner/repo", e.g. AWEFound/wp-auto-blogger.
 *                  Leave blank to disable update checks.
 *   update_token — optional GitHub personal access token, only needed
 *                  for a private repo (classic token, no scopes needed
 *                  for public repos; `repo` scope for private ones).
 *
 * No external library is used: two WordPress filters do the whole job.
 */
if (!defined('ABSPATH')) {
    exit;
}

class WPAB_Updater {

    const CACHE_KEY = 'wpab_update_check';
    const CACHE_TTL = 12 * HOUR_IN_SECONDS;

    public static function init() {
        add_filter('pre_set_site_transient_update_plugins', array(__CLASS__, 'check_for_update'));
        add_filter('plugins_api', array(__CLASS__, 'plugin_info'), 10, 3);
        add_filter('upgrader_post_install', array(__CLASS__, 'fix_install_folder'), 10, 3);
    }

    public static function repo() {
        $s = wpab_get_settings();
        $repo = trim((string) ($s['update_repo'] ?? ''));
        // Accept a pasted full URL as well as owner/repo.
        $repo = preg_replace('#^https?://github\.com/#i', '', $repo);
        $repo = rtrim($repo, '/');
        $repo = preg_replace('#\.git$#i', '', $repo);
        return $repo;
    }

    /** Fetch the latest GitHub release. Cached 12h; $force bypasses cache. */
    public static function latest_release($force = false) {
        $repo = self::repo();
        if ('' === $repo || false === strpos($repo, '/')) {
            return new WP_Error('wpab_update_no_repo', 'No update repo set. Add owner/repo under Auto-Blogger → Connections → Updates.');
        }
        if (!$force) {
            $cached = get_transient(self::CACHE_KEY);
            if (is_array($cached)) {
                return $cached;
            }
        }
        $s = wpab_get_settings();
        $headers = array('Accept' => 'application/vnd.github+json', 'User-Agent' => 'WP-Auto-Blogger/' . WPAB_VERSION);
        if (!empty($s['update_token'])) {
            $headers['Authorization'] = 'Bearer ' . trim($s['update_token']);
        }
        $response = wp_remote_get('https://api.github.com/repos/' . $repo . '/releases/latest', array(
            'timeout' => 20, 'headers' => $headers,
        ));
        if (is_wp_error($response)) {
            return new WP_Error('wpab_update_api', 'GitHub request failed: ' . $response->get_error_message());
        }
        $code = (int) wp_remote_retrieve_response_code($response);
        if (404 === $code) {
            return new WP_Error('wpab_update_api', 'No releases found for ' . $repo . ' — create a GitHub release first (tag it, e.g. v2.1.0).');
        }
        if (200 !== $code) {
            return new WP_Error('wpab_update_api', "GitHub returned {$code}. Check the repo name, and the token if the repo is private.");
        }
        $release = json_decode(wp_remote_retrieve_body($response), true);
        if (!is_array($release) || empty($release['tag_name'])) {
            return new WP_Error('wpab_update_api', 'GitHub returned an unexpected response.');
        }
        $info = array(
            'version' => ltrim((string) $release['tag_name'], 'v'),
            'name' => (string) ($release['name'] ?? $release['tag_name']),
            'body' => (string) ($release['body'] ?? ''),
            'url' => (string) ($release['html_url'] ?? ''),
            'package' => self::asset_url($release),
            'published_at' => (string) ($release['published_at'] ?? ''),
        );
        set_transient(self::CACHE_KEY, $info, self::CACHE_TTL);
        return $info;
    }

    /** Prefer the wp-auto-blogger.zip release asset; fall back to the source zip. */
    private static function asset_url($release) {
        foreach ((array) ($release['assets'] ?? array()) as $asset) {
            if ('wp-auto-blogger.zip' === ($asset['name'] ?? '')) {
                return (string) $asset['browser_download_url'];
            }
        }
        return (string) ($release['zipball_url'] ?? '');
    }

    public static function is_update_available($release = null) {
        if (null === $release) {
            $release = self::latest_release();
        }
        if (is_wp_error($release) || empty($release['version'])) {
            return false;
        }
        return version_compare($release['version'], WPAB_VERSION, '>');
    }

    /** The filter WordPress uses to decide whether to show "Update Now". */
    public static function check_for_update($transient) {
        if (!is_object($transient) || empty($transient->checked)) {
            return $transient;
        }
        $release = self::latest_release();
        if (is_wp_error($release) || !self::is_update_available($release)) {
            return $transient;
        }
        $plugin_file = plugin_basename(WPAB_PATH . 'wp-auto-blogger.php');
        $transient->response[$plugin_file] = (object) array(
            'slug' => 'wp-auto-blogger',
            'plugin' => $plugin_file,
            'new_version' => $release['version'],
            'url' => $release['url'],
            'package' => $release['package'],
            'tested' => get_bloginfo('version'),
            'requires_php' => '8.0',
        );
        return $transient;
    }

    /** The "View version details" popup on the Plugins page. */
    public static function plugin_info($result, $action, $args) {
        if ('plugin_information' !== $action || empty($args->slug) || 'wp-auto-blogger' !== $args->slug) {
            return $result;
        }
        $release = self::latest_release();
        if (is_wp_error($release)) {
            return $result;
        }
        return (object) array(
            'name' => 'WP Auto-Blogger',
            'slug' => 'wp-auto-blogger',
            'version' => $release['version'],
            'author' => 'Orohu Edwin Agi',
            'homepage' => $release['url'],
            'download_link' => $release['package'],
            'requires' => '6.0',
            'tested' => get_bloginfo('version'),
            'requires_php' => '8.0',
            'sections' => array(
                'description' => 'AI SEO blogging: optimise with Claude / GPT-4o, publish, schedule or draft, with SEO scoring, media tools, analytics and automatic indexing.',
                'changelog' => $release['body'] ? wp_kses_post(wpautop($release['body'])) : 'See the GitHub release notes.',
            ),
        );
    }

    /**
     * GitHub source zips extract to a folder named owner-repo-<hash>,
     * not wp-auto-blogger/. Rename it so WordPress replaces the plugin
     * in place instead of installing a second copy. Release-asset zips
     * already contain wp-auto-blogger/, so this is a no-op for them.
     */
    public static function fix_install_folder($response, $hook_extra, $result) {
        global $wp_filesystem;
        if (empty($result['destination_name'])) {
            return $response;
        }
        $dest = trailingslashit($result['destination']) . $result['destination_name'];
        if ('wp-auto-blogger' === $result['destination_name']) {
            return $response;
        }
        // Only fix folders that actually contain this plugin.
        if (!$wp_filesystem->exists($dest . '/wp-auto-blogger.php')) {
            $nested = $dest . '/wordpress-plugin/wp-auto-blogger';
            if ($wp_filesystem->exists($nested . '/wp-auto-blogger.php')) {
                $dest = $nested;
            } else {
                return $response;
            }
        }
        $target = trailingslashit($result['destination']) . 'wp-auto-blogger';
        $wp_filesystem->move($dest, $target, true);
        $result['destination_name'] = 'wp-auto-blogger';
        return $response;
    }

    /** Manual "Check for updates" — clears the cache and re-checks now. */
    public static function check_now() {
        delete_transient(self::CACHE_KEY);
        // Also clear WordPress' own update cache so the result shows at once.
        delete_site_transient('update_plugins');
        $release = self::latest_release(true);
        if (is_wp_error($release)) {
            return $release;
        }
        return array(
            'current' => WPAB_VERSION,
            'latest' => $release['version'],
            'update_available' => self::is_update_available($release),
            'url' => $release['url'],
            'notes' => $release['body'],
        );
    }
}
