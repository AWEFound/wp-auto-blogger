<?php
/**
 * Admin UI v2.0.0 — a real dashboard, not just a composer.
 *
 * Top-level Auto-Blogger menu:
 *   Dashboard    — stats, API connections, recent posts, indexing log
 *   Create Post  — notes → AI optimisation → publish / schedule / draft,
 *                  with editable SEO fields + featured image (Media)
 *   SEO Tools    — per-post SEO analyser + bulk score table
 *   Media        — media library SEO: alt text, featured-image status
 *   Analytics    — posts over time, indexing success, top keywords
 *   Connections  — every API the plugin needs, with Test buttons
 *                  (also reachable as Settings > Auto-Blogger)
 *
 * Composer AJAX flow (live log): optimize → publish → index.
 * Every AJAX step requires publish_posts + a valid nonce.
 */
if (!defined('ABSPATH')) {
    exit;
}

class WPAB_Admin {

    public static function init() {
        add_action('admin_menu', array(__CLASS__, 'menus'));
        add_action('admin_init', array(__CLASS__, 'register_settings'));
        add_action('admin_enqueue_scripts', array(__CLASS__, 'enqueue'));
        add_action('admin_notices', array(__CLASS__, 'activation_notice'));
        add_filter('plugin_action_links_' . plugin_basename(WPAB_PATH . 'wp-auto-blogger.php'), array(__CLASS__, 'plugin_links'));
        add_action('wp_ajax_wpab_optimize', array(__CLASS__, 'ajax_optimize'));
        add_action('wp_ajax_wpab_publish', array(__CLASS__, 'ajax_publish'));
        add_action('wp_ajax_wpab_index', array(__CLASS__, 'ajax_index'));
        add_action('wp_ajax_wpab_test_connection', array(__CLASS__, 'ajax_test_connection'));
        add_action('wp_ajax_wpab_analyse_post', array(__CLASS__, 'ajax_analyse_post'));
        add_action('wp_ajax_wpab_save_alt', array(__CLASS__, 'ajax_save_alt'));
        add_action('wp_ajax_wpab_manual_index', array(__CLASS__, 'ajax_manual_index'));
        add_action('wp_ajax_wpab_check_updates', array(__CLASS__, 'ajax_check_updates'));
    }

    public static function menus() {
        add_menu_page('Auto-Blogger Dashboard', 'Auto-Blogger', 'publish_posts', 'wp-auto-blogger', array(__CLASS__, 'render_dashboard'), 'dashicons-edit-large', 25);
        add_submenu_page('wp-auto-blogger', 'Dashboard', 'Dashboard', 'publish_posts', 'wp-auto-blogger', array(__CLASS__, 'render_dashboard'));
        add_submenu_page('wp-auto-blogger', 'Create Post', 'Create Post', 'publish_posts', 'wp-auto-blogger-create', array(__CLASS__, 'render_composer'));
        add_submenu_page('wp-auto-blogger', 'SEO Tools', 'SEO Tools', 'publish_posts', 'wp-auto-blogger-seo-tools', array(__CLASS__, 'render_seo_tools'));
        add_submenu_page('wp-auto-blogger', 'Media', 'Media', 'publish_posts', 'wp-auto-blogger-media', array(__CLASS__, 'render_media'));
        add_submenu_page('wp-auto-blogger', 'Analytics', 'Analytics', 'publish_posts', 'wp-auto-blogger-analytics', array(__CLASS__, 'render_analytics'));
        add_submenu_page('wp-auto-blogger', 'Connections', 'Connections', 'manage_options', 'wp-auto-blogger-connections', array(__CLASS__, 'render_connections'));
        add_options_page('Auto-Blogger Settings', 'Auto-Blogger', 'manage_options', 'wp-auto-blogger-settings', array(__CLASS__, 'render_connections'));
    }

    public static function plugin_links($links) {
        $links[] = '<a href="' . esc_url(admin_url('admin.php?page=wp-auto-blogger')) . '">Dashboard</a>';
        $links[] = '<a href="' . esc_url(admin_url('admin.php?page=wp-auto-blogger-create')) . '">Create Post</a>';
        $links[] = '<a href="' . esc_url(admin_url('admin.php?page=wp-auto-blogger-connections')) . '">Settings</a>';
        return $links;
    }

    public static function activation_notice() {
        if (!get_transient('wpab_activation_notice') || !current_user_can('manage_options')) {
            return;
        }
        delete_transient('wpab_activation_notice');
        echo '<div class="notice notice-success is-dismissible"><p><strong>WP Auto-Blogger is active.</strong> '
            . 'Connect your APIs under <a href="' . esc_url(admin_url('admin.php?page=wp-auto-blogger-connections')) . '">Auto-Blogger → Connections</a>, '
            . 'then create a post under <a href="' . esc_url(admin_url('admin.php?page=wp-auto-blogger-create')) . '">Auto-Blogger → Create Post</a>.</p></div>';
    }

    public static function register_settings() {
        register_setting('wpab_settings_group', 'wpab_settings', array(
            'type' => 'array', 'sanitize_callback' => array(__CLASS__, 'sanitize_settings'),
            'default' => wpab_default_settings(),
        ));
    }

    public static function sanitize_settings($input) {
        $out = wpab_default_settings();
        if (!is_array($input)) {
            return $out;
        }
        $out['ai_provider'] = in_array($input['ai_provider'] ?? '', array('anthropic', 'openai'), true) ? $input['ai_provider'] : 'anthropic';
        $out['anthropic_key'] = sanitize_text_field($input['anthropic_key'] ?? '');
        $out['anthropic_model'] = sanitize_text_field($input['anthropic_model'] ?? 'claude-sonnet-4-5');
        $out['openai_key'] = sanitize_text_field($input['openai_key'] ?? '');
        $out['openai_model'] = sanitize_text_field($input['openai_model'] ?? 'gpt-4o');
        $out['indexnow_key'] = sanitize_text_field($input['indexnow_key'] ?? '');
        $out['google_sa_json'] = wp_strip_all_tags($input['google_sa_json'] ?? '');
        $out['update_repo'] = sanitize_text_field($input['update_repo'] ?? '');
        $out['update_token'] = sanitize_text_field($input['update_token'] ?? '');
        return $out;
    }

    public static function enqueue($hook) {
        $hooks = array(
            'toplevel_page_wp-auto-blogger',
            'auto-blogger_page_wp-auto-blogger-create',
            'auto-blogger_page_wp-auto-blogger-seo-tools',
            'auto-blogger_page_wp-auto-blogger-media',
            'auto-blogger_page_wp-auto-blogger-analytics',
            'auto-blogger_page_wp-auto-blogger-connections',
            'settings_page_wp-auto-blogger-settings',
        );
        if (!in_array($hook, $hooks, true)) {
            return;
        }
        wp_enqueue_style('wpab-admin', WPAB_URL . 'assets/admin.css', array(), WPAB_VERSION);
        wp_enqueue_script('wpab-admin', WPAB_URL . 'assets/admin.js', array('jquery'), WPAB_VERSION, true);
        wp_localize_script('wpab-admin', 'WPAB', array(
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce('wpab_nonce'),
        ));
        if (in_array($hook, array('auto-blogger_page_wp-auto-blogger-create', 'auto-blogger_page_wp-auto-blogger-media'), true)) {
            wp_enqueue_media();
        }
    }

    // -- Helpers -----------------------------------------------------------
    private static function badge($ok) {
        if (null === $ok) {
            return '<span class="wpab-badge wpab-badge-grey">Not tested</span>';
        }
        return $ok
            ? '<span class="wpab-badge wpab-badge-green">Connected</span>'
            : '<span class="wpab-badge wpab-badge-red">Not connected</span>';
    }

    private static function score_badge($score) {
        if (null === $score) {
            return '—';
        }
        $cls = $score >= 80 ? 'wpab-badge-green' : ($score >= 60 ? 'wpab-badge-amber' : 'wpab-badge-red');
        return '<span class="wpab-badge ' . $cls . '">' . (int) $score . '/100</span>';
    }

    // -- Dashboard (Site Kit-style, v2.2.0) --------------------------------
    public static function render_dashboard() {
        if (!current_user_can('publish_posts')) {
            wp_die(esc_html__('You do not have permission to use Auto-Blogger.'));
        }
        $counts = WPAB_Analytics::counts();
        $summary = WPAB_Analytics::indexing_summary();
        $statuses = WPAB_Connections::all_statuses();
        $recent = WPAB_Analytics::recent_posts_with_scores(10);
        $log = get_option('wpab_index_log', array());
        if (!is_array($log)) {
            $log = array();
        }
        $avg = 0; $scored = 0;
        foreach ($recent as $rp) { if (null !== $rp['score']) { $avg += (int) $rp['score']; $scored++; } }
        $avg = $scored ? (int) round($avg / $scored) : null;
        $connected = 0; foreach ($statuses as $c) { if ($c['configured'] && $c['test']['ok']) { $connected++; } }
        ?>
        <div class="wrap wpab-sk">
            <div class="wpab-sk-head">
                <div>
                    <h1>Auto-Blogger</h1>
                    <p class="wpab-sk-sub">Your content engine at a glance — connections, content, SEO and indexing.</p>
                </div>
                <a class="button button-primary wpab-sk-cta" href="<?php echo esc_url(admin_url('admin.php?page=wp-auto-blogger-create')); ?>">✍️ Create Post</a>
            </div>

            <div class="wpab-sk-tabs" role="tablist">
                <button type="button" class="wpab-sk-tab is-active" data-tab="overview">▦ Key metrics</button>
                <button type="button" class="wpab-sk-tab" data-tab="content">📝 Content</button>
                <button type="button" class="wpab-sk-tab" data-tab="indexing">🔍 Indexing</button>
                <button type="button" class="wpab-sk-tab" data-tab="connections">🔌 Connections</button>
            </div>

            <?php
            $update = WPAB_Updater::latest_release();
            if (!is_wp_error($update) && WPAB_Updater::is_update_available($update)) : ?>
                <div class="wpab-sk-banner wpab-sk-banner-amber"><div><strong>🔄 Update available: v<?php echo esc_html($update['version']); ?></strong> — you have v<?php echo esc_html(WPAB_VERSION); ?>.</div><a class="button" href="<?php echo esc_url(admin_url('plugins.php')); ?>">Update Now</a></div>
            <?php endif; ?>

            <div class="wpab-sk-hero">
                <div>
                    <h2>Boost your site's visibility by publishing consistently</h2>
                    <p>Connect your AI and indexing services, then turn rough notes into search-ready posts — optimised, scheduled and indexed from one place.</p>
                    <a class="button button-primary" href="<?php echo esc_url(admin_url('admin.php?page=wp-auto-blogger-connections')); ?>">Connect more services</a>
                    <a class="button wpab-sk-ghost" href="<?php echo esc_url(admin_url('admin.php?page=wp-auto-blogger-analytics')); ?>">View analytics</a>
                </div>
                <div class="wpab-sk-hero-stat"><span class="wpab-sk-hero-num"><?php echo (int) $connected; ?>/<?php echo count($statuses); ?></span><span>services connected</span></div>
            </div>

            <section class="wpab-sk-panel" data-panel="overview">
                <h2 class="wpab-sk-section-title">Key metrics</h2>
                <p class="wpab-sk-section-sub">Track progress towards your publishing goals.</p>
                <div class="wpab-sk-metrics">
                    <div class="wpab-sk-metric"><span class="wpab-sk-metric-label">📝 Published posts</span><span class="wpab-sk-metric-num"><?php echo (int) $counts['publish']; ?></span><span class="wpab-sk-metric-sub">Created by Auto-Blogger</span></div>
                    <div class="wpab-sk-metric"><span class="wpab-sk-metric-label">🗓️ Scheduled posts</span><span class="wpab-sk-metric-num"><?php echo (int) $counts['future']; ?></span><span class="wpab-sk-metric-sub">Going live automatically</span></div>
                    <div class="wpab-sk-metric"><span class="wpab-sk-metric-label">📄 Drafts</span><span class="wpab-sk-metric-num"><?php echo (int) $counts['draft']; ?></span><span class="wpab-sk-metric-sub">Waiting to be published</span></div>
                    <div class="wpab-sk-metric"><span class="wpab-sk-metric-label">🎯 Average SEO score</span><span class="wpab-sk-metric-num"><?php echo null === $avg ? '—' : $avg . '/100'; ?></span><span class="wpab-sk-metric-sub"><?php echo null === $avg ? 'No scored posts yet' : 'Across recent posts'; ?></span></div>
                    <div class="wpab-sk-metric"><span class="wpab-sk-metric-label">🔍 Indexing success</span><span class="wpab-sk-metric-num"><?php echo null === $summary['rate'] ? '—' : $summary['rate'] . '%'; ?></span><span class="wpab-sk-metric-sub"><?php echo (int) $summary['ok']; ?> of <?php echo (int) $summary['pings']; ?> pings succeeded</span></div>
                    <div class="wpab-sk-metric"><span class="wpab-sk-metric-label">🔌 Services connected</span><span class="wpab-sk-metric-num"><?php echo (int) $connected; ?>/<?php echo count($statuses); ?></span><span class="wpab-sk-metric-sub">AI, indexing &amp; updates</span></div>
                </div>
            </section>

            <div class="wpab-sk-grid">
                <section class="wpab-sk-panel wpab-sk-card" data-panel="content">
                    <h2 class="wpab-sk-section-title">Recent posts</h2>
                    <?php if (!$recent) : ?>
                        <p class="wpab-sk-empty">No data to show</p>
                        <p class="wpab-sk-section-sub">No posts created by Auto-Blogger yet.</p>
                        <a class="button button-primary" href="<?php echo esc_url(admin_url('admin.php?page=wp-auto-blogger-create')); ?>">Create your first post</a>
                    <?php else : ?>
                    <table class="wpab-sk-table"><thead><tr><th>Post</th><th>Status</th><th>SEO score</th><th>Indexing</th><th>Date</th></tr></thead><tbody>
                    <?php foreach ($recent as $pp) : ?>
                        <tr><td><a href="<?php echo esc_url($pp['link']); ?>" target="_blank" rel="noopener"><?php echo esc_html($pp['title']); ?></a><br><a href="<?php echo esc_url(get_edit_post_link($pp['id'])); ?>">Edit</a></td>
                        <td><?php echo esc_html($pp['status']); ?></td><td><?php echo self::score_badge($pp['score']); ?> <?php echo $pp['issues'] ? '(' . (int) $pp['issues'] . ' issues)' : ''; ?></td>
                        <td><?php echo esc_html($pp['index_status']); ?></td><td><?php echo esc_html($pp['date']); ?></td></tr>
                    <?php endforeach; ?>
                    </tbody></table>
                    <?php endif; ?>
                </section>

                <section class="wpab-sk-panel wpab-sk-card" data-panel="connections">
                    <h2 class="wpab-sk-section-title">Connections</h2>
                    <?php foreach ($statuses as $key => $c) : ?>
                        <div class="wpab-sk-conn">
                            <span class="wpab-sk-conn-dot <?php echo ($c['configured'] && $c['test']['ok']) ? 'is-ok' : 'is-off'; ?>"></span>
                            <div class="wpab-sk-conn-body"><strong><?php echo esc_html($c['label']); ?></strong><span class="wpab-sk-section-sub"><?php echo esc_html($c['test']['detail']); ?></span></div>
                            <?php echo self::badge($c['test']['ok']); ?>
                            <button class="button wpab-test-btn" data-provider="<?php echo esc_attr($key); ?>">Test</button>
                        </div>
                    <?php endforeach; ?>
                    <p><a class="button" href="<?php echo esc_url(admin_url('admin.php?page=wp-auto-blogger-connections')); ?>">Manage all connections →</a></p>
                </section>
            </div>

            <section class="wpab-sk-panel wpab-sk-card" data-panel="indexing">
                <h2 class="wpab-sk-section-title">Indexing log</h2>
                <?php if (!$log) : ?>
                    <p class="wpab-sk-empty">No data to show</p>
                    <p class="wpab-sk-section-sub">Live posts are pinged to Google + IndexNow automatically; scheduled posts are pinged when they go live.</p>
                <?php else : ?>
                <table class="wpab-sk-table"><thead><tr><th>When</th><th>URL</th><th>Result</th></tr></thead><tbody>
                <?php foreach (array_slice($log, 0, 10) as $e) : ?>
                    <tr><td><?php echo esc_html($e['at']); ?></td><td><a href="<?php echo esc_url($e['url']); ?>" target="_blank" rel="noopener"><?php echo esc_html($e['url']); ?></a></td>
                    <td><?php foreach ((array) ($e['results'] ?? array()) as $r) { echo ($r['ok'] ? '✅ ' : '⚠️ ') . esc_html($r['provider']) . '<br>'; } ?></td></tr>
                <?php endforeach; ?>
                </tbody></table>
                <?php endif; ?>
            </section>
        </div>
        <?php
    }

    // -- Composer ----------------------------------------------------------
    public static function render_composer() {
        if (!current_user_can('publish_posts')) {
            wp_die(esc_html__('You do not have permission to publish posts.'));
        }
        $tz = wp_timezone();
        $tomorrow = new DateTime('tomorrow 09:00', $tz);
        $s = wpab_get_settings();
        $has_key = ('anthropic' === $s['ai_provider']) ? !empty($s['anthropic_key']) : !empty($s['openai_key']);
        ?>
        <div class="wrap wpab-wrap">
            <h1>✍️ Create Post</h1>
            <p class="description">Paste rough notes → SEO / AI-search optimisation → WordPress → Indexing.</p>
            <?php if (!$has_key) : ?>
                <div class="notice notice-warning"><p>⚠️ No AI API key is set for the selected provider.
                Add one under <a href="<?php echo esc_url(admin_url('admin.php?page=wp-auto-blogger-connections')); ?>">Auto-Blogger → Connections</a>.</p></div>
            <?php endif; ?>
            <p><label for="wpab-raw"><strong>Your notes / rough draft</strong></label><br>
            <textarea id="wpab-raw" rows="12" class="large-text" placeholder="Paste raw notes, a rough draft, or unformatted content here…"></textarea></p>

            <h2>Publish Mode</h2>
            <p>
                <label><input type="radio" name="wpab-mode" value="publish" checked> Publish Immediately</label><br>
                <label><input type="radio" name="wpab-mode" value="schedule"> Schedule Post</label><br>
                <label><input type="radio" name="wpab-mode" value="draft"> Save as Draft</label>
            </p>
            <p id="wpab-schedule-fields" style="display:none;">
                <label>Publish date <input type="date" id="wpab-date" value="<?php echo esc_attr($tomorrow->format('Y-m-d')); ?>"></label>
                <label>Publish time <input type="time" id="wpab-time" value="<?php echo esc_attr($tomorrow->format('H:i')); ?>"></label>
                <span class="description">Site time (<?php echo esc_html($tz->getName()); ?>).</span>
            </p>

            <div id="wpab-seo-panel" style="display:none;">
                <h2>🔍 SEO — review &amp; edit before sending</h2>
                <p class="description">Everything the AI generated. Edit any field — your edits are what gets published.</p>
                <table class="form-table">
                    <tr><th>SEO title</th><td><input type="text" id="wpab-seo-title" class="large-text"> <span class="description" id="wpab-seo-title-count"></span></td></tr>
                    <tr><th>Slug</th><td><input type="text" id="wpab-seo-slug" class="regular-text"></td></tr>
                    <tr><th>Focus keyword</th><td><input type="text" id="wpab-seo-kw" class="regular-text"></td></tr>
                    <tr><th>Meta description</th><td><textarea id="wpab-seo-meta" rows="2" class="large-text"></textarea> <span class="description" id="wpab-seo-meta-count"></span></td></tr>
                    <tr><th>Excerpt</th><td><textarea id="wpab-seo-excerpt" rows="2" class="large-text"></textarea></td></tr>
                    <tr><th>Canonical URL</th><td><input type="url" id="wpab-seo-canonical" class="large-text" placeholder="Leave blank to use the post URL"></td></tr>
                    <tr><th>Robots</th><td><select id="wpab-seo-robots"><option value="index">Index (default)</option><option value="noindex">Noindex — keep out of search</option></select></td></tr>
                    <tr><th>Open Graph title</th><td><input type="text" id="wpab-seo-og-title" class="large-text" placeholder="Defaults to SEO title"></td></tr>
                    <tr><th>Open Graph description</th><td><textarea id="wpab-seo-og-desc" rows="2" class="large-text" placeholder="Defaults to meta description"></textarea></td></tr>
                    <tr><th>Twitter title / description</th><td><input type="text" id="wpab-seo-tw-title" class="large-text" placeholder="Defaults to SEO title"><br><textarea id="wpab-seo-tw-desc" rows="2" class="large-text" placeholder="Defaults to meta description"></textarea></td></tr>
                </table>
                <h3>🖼️ Featured image (Media)</h3>
                <p><button type="button" class="button" id="wpab-pick-image">Choose from Media Library</button>
                <button type="button" class="button" id="wpab-remove-image" style="display:none;">Remove</button></p>
                <div id="wpab-image-preview"></div>
                <p><label>Image alt text <input type="text" id="wpab-image-alt" class="large-text" placeholder="Describe the image for search + accessibility"></label></p>
                <input type="hidden" id="wpab-image-id" value="">
            </div>

            <p><button id="wpab-send" class="button button-primary button-large">🚀 Optimize &amp; Send to WordPress</button></p>
            <div id="wpab-log" class="wpab-log" aria-live="polite"></div>
            <div id="wpab-result"></div>
        </div>
        <?php
    }

    // -- SEO Tools ---------------------------------------------------------
    public static function render_seo_tools() {
        if (!current_user_can('publish_posts')) {
            wp_die(esc_html__('You do not have permission to use Auto-Blogger.'));
        }
        $posts = get_posts(array('post_type' => 'post', 'post_status' => array('publish', 'future', 'draft'), 'posts_per_page' => 50));
        $recent = WPAB_Analytics::recent_posts_with_scores(20);
        ?>
        <div class="wrap wpab-wrap">
            <h1>🔍 SEO Tools</h1>
            <h2>Analyse one post</h2>
            <p><select id="wpab-analyse-select">
                <?php foreach ($posts as $p) : ?><option value="<?php echo (int) $p->ID; ?>"><?php echo esc_html(get_the_title($p) . ' (' . $p->post_status . ')'); ?></option><?php endforeach; ?>
            </select>
            <button class="button button-primary" id="wpab-analyse-btn">Analyse</button>
            <button class="button" id="wpab-manual-index-btn">Submit this URL for indexing</button></p>
            <div id="wpab-analyse-result"></div>

            <h2>Bulk scores — posts created by Auto-Blogger</h2>
            <?php if (!$recent) : ?><p>Nothing yet — create a post first.</p>
            <?php else : ?>
            <table class="widefat striped"><thead><tr><th>Post</th><th>Score</th><th>Issues</th></tr></thead><tbody>
            <?php foreach ($recent as $p) : ?>
                <tr><td><a href="<?php echo esc_url($p['link']); ?>" target="_blank" rel="noopener"><?php echo esc_html($p['title']); ?></a></td>
                <td><?php echo self::score_badge($p['score']); ?></td><td><?php echo (int) $p['issues']; ?></td></tr>
            <?php endforeach; ?>
            </tbody></table>
            <?php endif; ?>
            <p class="description">Score checks: title 50–60 chars, meta 145–155, focus keyword in title / meta / first paragraph, slug 3–5 words, excerpt, 2+ internal links, FAQ schema, Key Takeaways box, 2+ H2s, 300+ words, featured image + alt text.</p>
        </div>
        <?php
    }

    // -- Media -------------------------------------------------------------
    public static function render_media() {
        if (!current_user_can('publish_posts')) {
            wp_die(esc_html__('You do not have permission to use Auto-Blogger.'));
        }
        $attachments = get_posts(array('post_type' => 'attachment', 'post_status' => 'inherit', 'posts_per_page' => 20, 'post_mime_type' => 'image'));
        ?>
        <div class="wrap wpab-wrap">
            <h1>🖼️ Media SEO</h1>
            <p class="description">Alt text is a ranking + accessibility signal. Fix missing alt text here — it saves straight to the Media Library.</p>
            <?php if (!$attachments) : ?><p>No images in the Media Library yet.</p>
            <?php else : ?>
            <table class="widefat striped"><thead><tr><th></th><th>File</th><th>Alt text</th><th></th></tr></thead><tbody>
            <?php foreach ($attachments as $a) :
                $alt = get_post_meta($a->ID, '_wp_attachment_image_alt', true);
                $thumb = wp_get_attachment_image($a->ID, array(64, 64));
            ?>
                <tr><td><?php echo $thumb; ?></td><td><?php echo esc_html(basename(get_attached_file($a->ID) ?: $a->guid)); ?><br><span class="description"><?php echo esc_html($a->post_date); ?></span></td>
                <td><input type="text" class="large-text wpab-alt-input" data-id="<?php echo (int) $a->ID; ?>" value="<?php echo esc_attr($alt); ?>" placeholder="Missing alt text ⚠️"></td>
                <td><button class="button wpab-alt-save" data-id="<?php echo (int) $a->ID; ?>">Save alt</button> <span class="wpab-alt-status" data-id="<?php echo (int) $a->ID; ?>"></span></td></tr>
            <?php endforeach; ?>
            </tbody></table>
            <?php endif; ?>
            <p><a class="button" href="<?php echo esc_url(admin_url('upload.php')); ?>">Open full Media Library →</a></p>
        </div>
        <?php
    }

    // -- Analytics ---------------------------------------------------------
    public static function render_analytics() {
        if (!current_user_can('publish_posts')) {
            wp_die(esc_html__('You do not have permission to use Auto-Blogger.'));
        }
        $counts = WPAB_Analytics::counts();
        $summary = WPAB_Analytics::indexing_summary();
        $months = WPAB_Analytics::per_month();
        $keywords = WPAB_Analytics::top_keywords();
        $recent = WPAB_Analytics::recent_posts_with_scores(20);
        $scores = array_filter(array_column($recent, 'score'), function ($s) { return null !== $s; });
        $avg = $scores ? round(array_sum($scores) / count($scores)) : null;
        $max_month = $months ? max(array_column($months, 'count')) : 0;
        ?>
        <div class="wrap wpab-wrap">
            <h1>📈 Analytics</h1>
            <div class="wpab-cards">
                <div class="wpab-card"><div class="wpab-card-num"><?php echo (int) $counts['total']; ?></div><div>Total posts</div></div>
                <div class="wpab-card"><div class="wpab-card-num"><?php echo null === $avg ? '—' : $avg . '/100'; ?></div><div>Average SEO score</div></div>
                <div class="wpab-card"><div class="wpab-card-num"><?php echo null === $summary['rate'] ? '—' : $summary['rate'] . '%'; ?></div><div>Indexing success</div></div>
                <div class="wpab-card"><div class="wpab-card-num"><?php echo (int) $summary['entries']; ?></div><div>Indexing attempts logged</div></div>
            </div>
            <h2>Posts per month (last 6 months)</h2>
            <?php if (!$months) : ?><p>No posts in the last 6 months.</p>
            <?php else : foreach ($months as $m) : ?>
                <div class="wpab-bar-row"><span class="wpab-bar-label"><?php echo esc_html($m['label']); ?></span>
                <span class="wpab-bar" style="width:<?php echo $max_month ? (int) (200 * $m['count'] / $max_month) : 0; ?>px;"></span>
                <span><?php echo (int) $m['count']; ?></span></div>
            <?php endforeach; endif; ?>
            <h2>Top focus keywords</h2>
            <?php if (!$keywords) : ?><p>None yet.</p>
            <?php else : ?><ul><?php foreach ($keywords as $kw => $n) : ?><li><?php echo esc_html($kw); ?> — <?php echo (int) $n; ?> post(s)</li><?php endforeach; ?></ul><?php endif; ?>
        </div>
        <?php
    }

    // -- Connections (Settings) --------------------------------------------
    public static function render_connections() {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have permission to manage settings.'));
        }
        $s = wpab_get_settings();
        $statuses = WPAB_Connections::all_statuses();
        ?>
        <div class="wrap wpab-wrap">
            <h1>🔌 Connections</h1>
            <p class="description">Every API the plugin needs to work. Save a key, then click Test — the result is shown here and on the Dashboard.</p>
            <form method="post" action="options.php">
                <?php settings_fields('wpab_settings_group'); ?>
                <h2>AI — content &amp; SEO</h2>
                <table class="form-table">
                    <tr><th>AI provider</th><td>
                        <select name="wpab_settings[ai_provider]">
                            <option value="anthropic" <?php selected($s['ai_provider'], 'anthropic'); ?>>Anthropic (Claude)</option>
                            <option value="openai" <?php selected($s['ai_provider'], 'openai'); ?>>OpenAI (GPT-4o)</option>
                        </select> <?php echo self::badge($statuses['anthropic']['test']['ok']); ?> <?php echo self::badge($statuses['openai']['test']['ok']); ?>
                    </td></tr>
                    <tr><th>Anthropic API key</th><td><input type="password" name="wpab_settings[anthropic_key]" value="<?php echo esc_attr($s['anthropic_key']); ?>" class="regular-text" autocomplete="off">
                        <button type="button" class="button wpab-test-btn" data-provider="anthropic">Test Anthropic</button>
                        <a class="button" href="https://console.anthropic.com/settings/keys" target="_blank" rel="noopener">Get Anthropic key ↗</a>
                        <span class="wpab-test-result description" data-provider="anthropic"><?php echo esc_html($statuses['anthropic']['test']['detail']); ?></span></td></tr>
                    <tr><th>Anthropic model</th><td><input type="text" name="wpab_settings[anthropic_model]" value="<?php echo esc_attr($s['anthropic_model']); ?>" class="regular-text"></td></tr>
                    <tr><th>OpenAI API key</th><td><input type="password" name="wpab_settings[openai_key]" value="<?php echo esc_attr($s['openai_key']); ?>" class="regular-text" autocomplete="off">
                        <button type="button" class="button wpab-test-btn" data-provider="openai">Test OpenAI</button>
                        <a class="button" href="https://platform.openai.com/api-keys" target="_blank" rel="noopener">Get OpenAI key ↗</a>
                        <span class="wpab-test-result description" data-provider="openai"><?php echo esc_html($statuses['openai']['test']['detail']); ?></span></td></tr>
                    <tr><th>OpenAI model</th><td><input type="text" name="wpab_settings[openai_model]" value="<?php echo esc_attr($s['openai_model']); ?>" class="regular-text"></td></tr>
                </table>
                <h2>Search indexing</h2>
                <table class="form-table">
                    <tr><th>IndexNow key</th><td><input type="text" name="wpab_settings[indexnow_key]" value="<?php echo esc_attr($s['indexnow_key']); ?>" class="regular-text">
                        <button type="button" class="button wpab-test-btn" data-provider="indexnow">Test IndexNow</button>
                        <a class="button" href="https://www.bing.com/indexnow/getstarted" target="_blank" rel="noopener">IndexNow guide ↗</a>
                        <button type="button" class="button" id="wpab-generate-indexnow-btn">Generate key</button>
                        <span class="wpab-test-result description" data-provider="indexnow"><?php echo esc_html($statuses['indexnow']['test']['detail']); ?></span>
                        <p class="description">IndexNow has no key portal — the key is one you invent. Click <strong>Generate key</strong> to create one, save it here, then also create a file named <code>{KEY}.txt</code> containing just the key at your site root.</p></td></tr>
                    <tr><th>Google service-account JSON</th><td><textarea name="wpab_settings[google_sa_json]" rows="6" class="large-text" placeholder='Paste the service-account JSON here, or a server path to service_account.json'><?php echo esc_textarea($s['google_sa_json']); ?></textarea>
                        <button type="button" class="button wpab-test-btn" data-provider="google">Test Google</button>
                        <a class="button" href="https://console.cloud.google.com/apis/credentials" target="_blank" rel="noopener">Google Cloud Console ↗</a>
                        <a class="button" href="https://console.cloud.google.com/apis/library/indexing.googleapis.com" target="_blank" rel="noopener">Enable Indexing API ↗</a>
                        <span class="wpab-test-result description" data-provider="google"><?php echo esc_html($statuses['google']['test']['detail']); ?></span>
                        <p class="description">Needs the Indexing API enabled in Google Cloud, and the service account added as an Owner in Search Console. This is the Search Console connection for indexing.</p></td></tr>
                    <tr><th>Yoast SEO</th><td><?php echo self::badge($statuses['yoast']['test']['ok']); ?> <?php echo esc_html($statuses['yoast']['test']['detail']); ?>
                        <button type="button" class="button wpab-test-btn" data-provider="yoast">Check Yoast</button></td></tr>
                </table>
                <h2>🔄 Updates — "Update Now" in WordPress</h2>
                <p class="description">WordPress only checks wordpress.org by default, so this plugin checks your GitHub releases instead. Tag a release (e.g. v2.1.0) and it appears as "Update Now" on the Plugins page. Leave the repo blank to turn update checks off.</p>
                <table class="form-table">
                    <tr><th>GitHub repo</th><td><input type="text" name="wpab_settings[update_repo]" value="<?php echo esc_attr($s['update_repo']); ?>" class="regular-text" placeholder="owner/repo — e.g. AWEFound/wp-auto-blogger"></td></tr>
                    <tr><th>GitHub token (optional)</th><td><input type="password" name="wpab_settings[update_token]" value="<?php echo esc_attr($s['update_token']); ?>" class="regular-text" autocomplete="off">
                        <p class="description">Only needed if the repo is private.</p>
                        <a class="button" href="https://github.com/settings/tokens" target="_blank" rel="noopener">Create GitHub token ↗</a></td></tr>
                    <tr><th>Check now</th><td><button type="button" class="button" id="wpab-check-updates-btn">Check for updates now</button> <span id="wpab-check-updates-result" class="description"></span>
                        <p class="description">Current version: <?php echo esc_html(WPAB_VERSION); ?>. After saving the repo above, click this — WordPress will then show "Update Now" when a newer release exists.</p></td></tr>
                </table>
                <?php submit_button('Save Connections'); ?>
            </form>
        </div>
        <?php
    }

    // -- AJAX --------------------------------------------------------------
    private static function check_ajax() {
        check_ajax_referer('wpab_nonce', 'nonce');
        if (!current_user_can('publish_posts')) {
            wp_send_json_error(array('message' => 'You do not have permission to publish posts.'));
        }
    }

    private static function transient_key($suffix) {
        return 'wpab_' . $suffix . '_' . get_current_user_id();
    }

    public static function ajax_optimize() {
        self::check_ajax();
        $raw = isset($_POST['raw']) ? wp_unslash($_POST['raw']) : '';
        if (strlen(trim($raw)) < 50) {
            wp_send_json_error(array('message' => 'Paste some notes or a draft first (at least 50 characters).'));
        }
        $links = WPAB_Publisher::get_internal_link_candidates(20);
        $seo = WPAB_SEO::optimize($raw, $links);
        if (is_wp_error($seo)) {
            wp_send_json_error(array('message' => $seo->get_error_message()));
        }
        set_transient(self::transient_key('seo'), $seo, 10 * MINUTE_IN_SECONDS);
        wp_send_json_success(array(
            'title' => $seo['post_title'], 'slug' => $seo['slug'],
            'focus_keyword' => $seo['focus_keyword'], 'meta_description' => $seo['meta_description'],
            'excerpt' => $seo['excerpt'], 'html_preview' => $seo['html_content'],
            'internal_links' => count($links),
        ));
    }

    public static function ajax_publish() {
        self::check_ajax();
        $seo = get_transient(self::transient_key('seo'));
        if (!$seo) {
            wp_send_json_error(array('message' => 'Optimised content expired — run “Optimize” again.'));
        }
        // Apply the user's edits from the SEO panel (if any).
        foreach (array('post_title' => 'seo_title', 'slug' => 'seo_slug', 'focus_keyword' => 'seo_kw', 'meta_description' => 'seo_meta', 'excerpt' => 'seo_excerpt') as $field => $key) {
            if (isset($_POST[$key]) && '' !== trim(wp_unslash($_POST[$key]))) {
                $seo[$field] = sanitize_text_field(wp_unslash($_POST[$key]));
            }
        }
        if (isset($_POST['seo_slug'])) {
            $seo['slug'] = sanitize_title(wp_unslash($_POST['seo_slug']));
        }
        // Re-append FAQ schema if the HTML was edited (it was not — HTML is
        // not editable in v2.0.0, so the stored html_content is used as-is).
        $extra = array(
            'featured_image_id' => isset($_POST['image_id']) ? (int) $_POST['image_id'] : 0,
            'featured_image_alt' => isset($_POST['image_alt']) ? sanitize_text_field(wp_unslash($_POST['image_alt'])) : '',
            'canonical' => isset($_POST['seo_canonical']) ? esc_url_raw(wp_unslash($_POST['seo_canonical'])) : '',
            'robots' => isset($_POST['seo_robots']) ? sanitize_key($_POST['seo_robots']) : '',
            'og_title' => isset($_POST['seo_og_title']) ? sanitize_text_field(wp_unslash($_POST['seo_og_title'])) : '',
            'og_description' => isset($_POST['seo_og_desc']) ? sanitize_text_field(wp_unslash($_POST['seo_og_desc'])) : '',
            'twitter_title' => isset($_POST['seo_tw_title']) ? sanitize_text_field(wp_unslash($_POST['seo_tw_title'])) : '',
            'twitter_description' => isset($_POST['seo_tw_desc']) ? sanitize_text_field(wp_unslash($_POST['seo_tw_desc'])) : '',
        );
        $mode = sanitize_key($_POST['mode'] ?? 'publish');
        $scheduled_at = '';
        if ('schedule' === $mode) {
            $date = sanitize_text_field($_POST['date'] ?? '');
            $time = sanitize_text_field($_POST['time'] ?? '09:00');
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || !preg_match('/^\d{2}:\d{2}$/', $time)) {
                wp_send_json_error(array('message' => 'Pick a valid schedule date and time.'));
            }
            $scheduled_at = $date . ' ' . $time . ':00';
        }
        $post = WPAB_Publisher::create_post($seo, $mode, $scheduled_at, $extra);
        if (is_wp_error($post)) {
            wp_send_json_error(array('message' => $post->get_error_message()));
        }
        set_transient(self::transient_key('post'), $post, 10 * MINUTE_IN_SECONDS);
        delete_transient(self::transient_key('seo'));
        wp_send_json_success(array('post' => $post, 'seo' => array(
            'focus_keyword' => $seo['focus_keyword'], 'meta_description' => $seo['meta_description'],
        )));
    }

    public static function ajax_index() {
        self::check_ajax();
        $post = get_transient(self::transient_key('post'));
        if (!$post) {
            wp_send_json_error(array('message' => 'No just-created post found — indexing skipped.'));
        }
        delete_transient(self::transient_key('post'));
        wp_send_json_success(WPAB_Indexer::index_for_post($post));
    }

    public static function ajax_test_connection() {
        check_ajax_referer('wpab_nonce', 'nonce');
        if (!current_user_can('manage_options')) {
            wp_send_json_error(array('message' => 'Only administrators can test connections.'));
        }
        $provider = sanitize_key($_POST['provider'] ?? '');
        $result = WPAB_Connections::run_test($provider);
        if (!empty($result['ok'])) {
            wp_send_json_success($result);
        }
        wp_send_json_error($result);
    }

    public static function ajax_analyse_post() {
        self::check_ajax();
        $post_id = isset($_POST['post_id']) ? (int) $_POST['post_id'] : 0;
        $score = WPAB_Analytics::seo_score($post_id);
        if (!$score) {
            wp_send_json_error(array('message' => 'Post not found.'));
        }
        wp_send_json_success($score);
    }

    public static function ajax_save_alt() {
        self::check_ajax();
        $id = isset($_POST['id']) ? (int) $_POST['id'] : 0;
        $alt = isset($_POST['alt']) ? sanitize_text_field(wp_unslash($_POST['alt'])) : '';
        if (!$id || 'attachment' !== get_post_type($id)) {
            wp_send_json_error(array('message' => 'Not an image.'));
        }
        update_post_meta($id, '_wp_attachment_image_alt', $alt);
        wp_send_json_success(array('message' => 'Alt text saved.'));
    }

    public static function ajax_check_updates() {
        check_ajax_referer('wpab_nonce', 'nonce');
        if (!current_user_can('manage_options')) {
            wp_send_json_error(array('message' => 'Only administrators can check for updates.'));
        }
        $result = WPAB_Updater::check_now();
        if (is_wp_error($result)) {
            wp_send_json_error(array('message' => $result->get_error_message()));
        }
        wp_send_json_success($result);
    }

    public static function ajax_manual_index() {
        self::check_ajax();
        $post_id = isset($_POST['post_id']) ? (int) $_POST['post_id'] : 0;
        $post = get_post($post_id);
        if (!$post) {
            wp_send_json_error(array('message' => 'Post not found.'));
        }
        if ('publish' !== $post->post_status) {
            wp_send_json_error(array('message' => 'Only published posts can be submitted — this one is ' . $post->post_status . '. Publish it first.'));
        }
        $result = WPAB_Indexer::index_for_post(array(
            'id' => $post_id, 'link' => get_permalink($post_id),
            'status' => 'publish', 'date' => $post->post_date,
        ));
        wp_send_json_success($result);
    }
}
