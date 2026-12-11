<?php
/**
 * Analytics + SEO scoring (new in v2.0.0).
 *
 * Everything is computed from data already on the site — no external
 * analytics service needed. Posts created by this plugin are marked
 * with post meta _wpab_generated = 1 at publish time.
 */
if (!defined('ABSPATH')) {
    exit;
}

class WPAB_Analytics {

    /** Count plugin-created posts by status. */
    public static function counts() {
        $counts = array('publish' => 0, 'future' => 0, 'draft' => 0, 'total' => 0);
        $q = new WP_Query(array(
            'post_type'      => 'post',
            'post_status'    => array('publish', 'future', 'draft', 'pending'),
            'posts_per_page' => -1,
            'fields'         => 'ids',
            'meta_key'       => '_wpab_generated',
            'meta_value'     => '1',
            'no_found_rows'  => true,
        ));
        foreach ($q->posts as $id) {
            $st = get_post_status($id);
            if (isset($counts[$st])) {
                $counts[$st]++;
            }
            $counts['total']++;
        }
        return $counts;
    }

    /** Plugin posts per month, last 6 months: [{label, count}]. */
    public static function per_month() {
        global $wpdb;
        $rows = $wpdb->get_results(
            "SELECT DATE_FORMAT(p.post_date, '%Y-%m') AS m, COUNT(*) AS c
             FROM {$wpdb->posts} p
             INNER JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID AND pm.meta_key = '_wpab_generated' AND pm.meta_value = '1'
             WHERE p.post_type = 'post' AND p.post_date >= DATE_SUB(CURDATE(), INTERVAL 6 MONTH)
             GROUP BY m ORDER BY m ASC"
        );
        $out = array();
        foreach ((array) $rows as $r) {
            $out[] = array('label' => $r->m, 'count' => (int) $r->c);
        }
        return $out;
    }

    /** Indexing log summary from the wpab_index_log option. */
    public static function indexing_summary() {
        $log = get_option('wpab_index_log', array());
        if (!is_array($log)) {
            $log = array();
        }
        $ok = 0;
        $total = 0;
        foreach ($log as $entry) {
            foreach ((array) ($entry['results'] ?? array()) as $r) {
                $total++;
                if (!empty($r['ok'])) {
                    $ok++;
                }
            }
        }
        return array('entries' => count($log), 'pings' => $total, 'ok' => $ok, 'rate' => $total ? round(100 * $ok / $total) : null);
    }

    /** Most-used focus keywords on plugin posts. */
    public static function top_keywords($limit = 10) {
        $posts = get_posts(array(
            'post_type' => 'post', 'post_status' => array('publish', 'future', 'draft'),
            'posts_per_page' => 100, 'meta_key' => '_wpab_generated', 'meta_value' => '1',
        ));
        $freq = array();
        foreach ($posts as $p) {
            $kw = trim((string) get_post_meta($p->ID, '_yoast_wpseo_focuskw', true));
            if ($kw) {
                $freq[$kw] = ($freq[$kw] ?? 0) + 1;
            }
        }
        arsort($freq);
        return array_slice($freq, 0, (int) $limit, true);
    }

    /**
     * SEO score 0-100 for a post, with a pass/fail checklist.
     * Checks every SEO element the plugin produces: title, meta,
     * focus keyword placement, slug, excerpt, internal links, FAQ
     * schema, key-takeaways box, headings, word count, featured image.
     */
    public static function seo_score($post_id) {
        $post = get_post($post_id);
        if (!$post) {
            return null;
        }
        $title = get_the_title($post_id);
        $meta = (string) get_post_meta($post_id, '_yoast_wpseo_metadesc', true);
        $kw = strtolower(trim((string) get_post_meta($post_id, '_yoast_wpseo_focuskw', true)));
        $content = (string) $post->post_content;
        $plain = wp_strip_all_tags($content);
        $words = str_word_count($plain);
        $checks = array();

        $add = function ($label, $pass, $detail = '') use (&$checks) {
            $checks[] = array('label' => $label, 'pass' => (bool) $pass, 'detail' => $detail);
        };

        $add('Title 50–60 characters', strlen($title) >= 50 && strlen($title) <= 60, strlen($title) . ' chars');
        $add('Meta description 145–155 characters', strlen($meta) >= 145 && strlen($meta) <= 155, strlen($meta) . ' chars');
        $add('Focus keyword set', '' !== $kw, $kw ?: 'none');
        if ('' !== $kw) {
            $add('Focus keyword in title', false !== stripos($title, $kw));
            $add('Focus keyword in meta description', false !== stripos($meta, $kw));
            $add('Focus keyword in first paragraph', false !== stripos(substr($plain, 0, 500), $kw));
        }
        $slug_words = count(array_filter(explode('-', $post->post_name)));
        $add('Slug 3–5 words', $slug_words >= 3 && $slug_words <= 5, $post->post_name);
        $add('Excerpt present', '' !== trim((string) $post->post_excerpt));
        $internal = preg_match_all('/<a[^>]+href=["\']' . preg_quote(home_url(), '/') . '[^"\']*["\']/i', $content);
        $add('At least 2 internal links', $internal >= 2, $internal . ' found');
        $add('FAQ schema (JSON-LD) present', false !== stripos($content, 'application/ld+json') && false !== stripos($content, 'FAQPage'));
        $add('Key Takeaways box present', false !== strpos($content, 'key-takeaways'));
        $h2 = substr_count(strtolower($content), '<h2');
        $add('At least 2 question-based H2 sections', $h2 >= 2, $h2 . ' H2s');
        $add('At least 300 words', $words >= 300, $words . ' words');
        $thumb = get_post_thumbnail_id($post_id);
        $add('Featured image set', (bool) $thumb);
        if ($thumb) {
            $add('Featured image has alt text', '' !== trim((string) get_post_meta($thumb, '_wp_attachment_image_alt', true)));
        }

        $passed = count(array_filter($checks, function ($c) { return $c['pass']; }));
        $score = $checks ? (int) round(100 * $passed / count($checks)) : 0;
        $issues = array_values(array_filter($checks, function ($c) { return !$c['pass']; }));
        return array(
            'post_id' => (int) $post_id,
            'title'   => $title,
            'score'   => $score,
            'passed'  => $passed,
            'total'   => count($checks),
            'checks'  => $checks,
            'issues'  => $issues,
        );
    }

    /** Recent plugin posts with their SEO scores. */
    public static function recent_posts_with_scores($limit = 10) {
        $posts = get_posts(array(
            'post_type' => 'post', 'post_status' => array('publish', 'future', 'draft'),
            'posts_per_page' => (int) $limit, 'meta_key' => '_wpab_generated', 'meta_value' => '1',
        ));
        $out = array();
        foreach ($posts as $p) {
            $score = self::seo_score($p->ID);
            $out[] = array(
                'id' => $p->ID, 'title' => get_the_title($p), 'status' => $p->post_status,
                'date' => $p->post_date, 'link' => get_permalink($p),
                'score' => $score ? $score['score'] : null,
                'issues' => $score ? count($score['issues']) : 0,
                'index_status' => get_post_meta($p->ID, '_wpab_index_status', true) ?: '—',
            );
        }
        return $out;
    }
}
