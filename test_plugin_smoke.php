<?php
/**
 * Offline PHP smoke test for the WordPress plugin — no WordPress needed.
 *
 * Run: php test_plugin_smoke.php
 *
 * Stubs the handful of WP functions the SEO / Indexer classes touch,
 * then checks validation, FAQ schema, and the indexing rules.
 * The Admin / Publisher classes need a full WordPress install, so they
 * are lint-checked (php -l) but not executed here.
 */
define('ABSPATH', __DIR__ . '/');

class WP_Error {
    private $code; private $message;
    public function __construct($code = '', $message = '') { $this->code = $code; $this->message = $message; }
    public function get_error_message() { return $this->message; }
}
function is_wp_error($t) { return $t instanceof WP_Error; }

function get_option($key, $default = false) {
    return $default;
}
function wp_json_encode($data) {
    return json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
}
function sanitize_title($title) {
    $title = strtolower(trim($title));
    $title = preg_replace('/[^a-z0-9\s-]/', '', $title);
    $title = preg_replace('/[\s_]+/', '-', $title);
    return trim(preg_replace('/-+/', '-', $title), '-');
}
function wpab_default_settings() {
    return array('ai_provider' => 'anthropic', 'indexnow_key' => '', 'google_sa_json' => '');
}
function wpab_get_settings() {
    return wpab_default_settings();
}
function home_url($path = '') {
    return 'https://example.com' . $path;
}
function wp_parse_url($url, $component) {
    return parse_url($url, $component);
}

require __DIR__ . '/wordpress-plugin/wp-auto-blogger/includes/class-wpab-seo.php';
require __DIR__ . '/wordpress-plugin/wp-auto-blogger/includes/class-wpab-indexer.php';

function check($name, $cond, $detail = '') {
    echo ($cond ? "PASS  " : "FAIL  ") . $name . ($detail ? " ($detail)" : "") . "\n";
    if (!$cond) {
        exit(1);
    }
}

// Sample SEO result — same shape the LLM must return.
$sample = array(
    'post_title' => 'How to Start a Morning Routine That Actually Sticks',
    'slug' => 'morning-routine-that-sticks',
    'focus_keyword' => 'morning routine',
    'meta_description' => 'Build a morning routine that actually sticks with small, science-backed habits. Learn the exact steps to start tomorrow and stay consistent for good.',
    'excerpt' => 'A good morning routine is built on tiny, repeatable habits, not willpower. This guide shows you how to design one that fits your real life.',
    'html_content' => '<p>Most morning routines fail because they try to change everything at once.</p>'
        . '<div class="key-takeaways"><h2>Key Takeaways</h2><ul><li>Start small.</li></ul></div>'
        . '<h2>What Is a Morning Routine?</h2><p><strong>A short answer.</strong></p>'
        . '<h2>How Do You Start One?</h2><p><strong>Another short answer.</strong></p>'
        . '<h2>Frequently Asked Questions</h2><h3>How long does it take?</h3><p>Two to four weeks.</p>',
    'faq_schema_json_ld' => array(
        '@context' => 'https://schema.org',
        '@type' => 'FAQPage',
        'mainEntity' => array(array(
            '@type' => 'Question',
            'name' => 'How long does it take?',
            'acceptedAnswer' => array('@type' => 'Answer', 'text' => 'Two to four weeks.'),
        )),
    ),
);

$seo = WPAB_SEO::validate_and_normalize($sample);
check('php seo validates', !is_wp_error($seo) && is_array($seo));
check('php title 50-60 chars', strlen($seo['post_title']) >= 50 && strlen($seo['post_title']) <= 60, strlen($seo['post_title']) . ' chars');
check('php meta 145-155 chars', strlen($seo['meta_description']) >= 145 && strlen($seo['meta_description']) <= 155, strlen($seo['meta_description']) . ' chars');
check('php faq script appended', strpos($seo['html_content'], '<script type="application/ld+json">') !== false);

$bad = $sample;
$bad['meta_description'] = 'Too short.';
$err = WPAB_SEO::validate_and_normalize($bad);
check('php bad meta rejected', $err instanceof WP_Error);

check('php index live only', WPAB_Indexer::should_index_now('publish') && !WPAB_Indexer::should_index_now('future') && !WPAB_Indexer::should_index_now('draft'));
$skipped = WPAB_Indexer::index_for_post(array('status' => 'future', 'link' => 'https://example.com/x', 'date' => '2099-01-01 09:00:00'));
check('php scheduled skips indexing', !$skipped['indexed'] && strpos($skipped['note'], 'automatically') !== false);

echo "\nAll PHP smoke tests passed.\n";
