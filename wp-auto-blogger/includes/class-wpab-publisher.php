<?php
/**
 * WordPress publishing (PHP twin of wp_publisher.py).
 *
 * Uses wp_insert_post() directly — no REST API, no Application
 * Password. Yoast meta is saved with update_post_meta(), so the
 * REST snippet is not needed for the plugin.
 */
if (!defined('ABSPATH')) {
    exit;
}

class WPAB_Publisher {

    public static function get_internal_link_candidates($limit = 20) {
        $posts = get_posts(array(
            'post_type'      => 'post',
            'post_status'    => 'publish',
            'posts_per_page' => max(1, min((int) $limit, 100)),
            'orderby'        => 'date',
            'order'          => 'DESC',
        ));
        $out = array();
        foreach ($posts as $p) {
            $link = get_permalink($p);
            if ($link) {
                $out[] = array('title' => get_the_title($p), 'link' => $link, 'slug' => $p->post_name);
            }
        }
        return $out;
    }

    /**
     * @param array  $seo          Validated SEO result from WPAB_SEO::optimize().
     * @param string $mode         publish | schedule | draft
     * @param string $scheduled_at Local date-time 'Y-m-d H:i:s' in the site timezone (schedule only).
     * @return array|WP_Error     {id, link, status, date, slug, title} or WP_Error.
     */
    public static function create_post($seo, $mode, $scheduled_at = '', $extra = array()) {
        if (!in_array($mode, array('publish', 'schedule', 'draft'), true)) {
            return new WP_Error('wpab_mode', 'Unknown publish mode.');
        }
        $status = array('publish' => 'publish', 'schedule' => 'future', 'draft' => 'draft')[$mode];

        $postarr = array(
            'post_title'   => $seo['post_title'],
            'post_name'    => $seo['slug'],
            'post_content' => $seo['html_content'],
            'post_excerpt' => $seo['excerpt'],
            'post_status'  => $status,
            'post_type'    => 'post',
        );

        if ('schedule' === $mode) {
            if (empty($scheduled_at)) {
                return new WP_Error('wpab_schedule', 'Schedule mode requires a date/time.');
            }
            $ts = strtotime($scheduled_at);
            if (false === $ts || $ts <= current_time('timestamp')) {
                return new WP_Error('wpab_schedule', 'Scheduled date/time must be in the future (site time).');
            }
            // post_date is site-local; build it from the timestamp in site tz.
            $dt = new DateTime('@' . $ts);
            $dt->setTimezone(wp_timezone());
            $postarr['post_date'] = $dt->format('Y-m-d H:i:s');
            $postarr['post_date_gmt'] = get_gmt_from_date($postarr['post_date']);
        }

        $post_id = wp_insert_post($postarr, true);
        if (is_wp_error($post_id)) {
            return $post_id;
        }
        if (!$post_id) {
            return new WP_Error('wpab_insert', 'WordPress could not create the post.');
        }

        // Yoast meta — saved directly, no REST exposure needed.
        update_post_meta($post_id, '_yoast_wpseo_title', $seo['post_title']);
        update_post_meta($post_id, '_yoast_wpseo_metadesc', $seo['meta_description']);
        update_post_meta($post_id, '_yoast_wpseo_focuskw', $seo['focus_keyword']);
        // Mark the post as created by this plugin (drives Dashboard/Analytics).
        update_post_meta($post_id, '_wpab_generated', '1');
        update_post_meta($post_id, '_wpab_created_at', current_time('mysql'));
        // Extra SEO elements from the composer (all optional).
        if (!empty($extra['featured_image_id'])) {
            set_post_thumbnail($post_id, (int) $extra['featured_image_id']);
            if (!empty($extra['featured_image_alt'])) {
                update_post_meta((int) $extra['featured_image_id'], '_wp_attachment_image_alt', sanitize_text_field($extra['featured_image_alt']));
            }
        }
        if (!empty($extra['canonical'])) {
            update_post_meta($post_id, '_yoast_wpseo_canonical', esc_url_raw($extra['canonical']));
        }
        if (!empty($extra['robots'])) {
            update_post_meta($post_id, '_yoast_wpseo_meta-robots-noindex', 'noindex' === $extra['robots'] ? '1' : '0');
        }
        if (!empty($extra['og_title'])) {
            update_post_meta($post_id, '_yoast_wpseo_opengraph-title', sanitize_text_field($extra['og_title']));
        }
        if (!empty($extra['og_description'])) {
            update_post_meta($post_id, '_yoast_wpseo_opengraph-description', sanitize_text_field($extra['og_description']));
        }
        if (!empty($extra['twitter_title'])) {
            update_post_meta($post_id, '_yoast_wpseo_twitter-title', sanitize_text_field($extra['twitter_title']));
        }
        if (!empty($extra['twitter_description'])) {
            update_post_meta($post_id, '_yoast_wpseo_twitter-description', sanitize_text_field($extra['twitter_description']));
        }

        $post = get_post($post_id);
        return array(
            'id'     => $post_id,
            'link'   => get_permalink($post_id),
            'status' => $post->post_status,
            'date'   => $post->post_date,
            'slug'   => $post->post_name,
            'title'  => get_the_title($post_id),
        );
    }
}
