<?php
/**
 * AI SEO & AISEO / GEO engine (PHP twin of seo_engine.py).
 *
 * Calls Anthropic (Claude Sonnet 4.5, default) or OpenAI (GPT-4o)
 * via wp_remote_post(), forces strict JSON, then validates lengths,
 * slug, FAQ schema, and appends the minified FAQPage JSON-LD script.
 */
if (!defined('ABSPATH')) {
    exit;
}

class WPAB_SEO {

    public static function system_prompt() {
        return 'You are an expert SEO editor and AI-search (GEO / AISEO) content strategist. '
            . 'You turn rough notes into a polished, search-ready blog post. '
            . 'Return STRICT JSON ONLY — no markdown, no commentary, no code fences. '
            . 'The JSON object must have exactly these keys: '
            . '"post_title": 50-60 characters, primary keyword near the front, compelling, no clickbait. '
            . '"slug": 3-5 words, lowercase, hyphenated, no stop words if possible. '
            . '"focus_keyword": the single primary keyword phrase (2-4 words). '
            . '"meta_description": 145-155 characters, active voice, includes the focus keyword, ends with a clear benefit or call to read. '
            . '"excerpt": exactly 2 sentences summarising the post. '
            . '"html_content": semantic, Gutenberg-ready HTML (see structure below). '
            . '"faq_schema_json_ld": a JSON object (not a string) for an FAQPage schema, whose questions/answers match the FAQ section in html_content exactly. '
            . 'HTML STRUCTURE: 1. A sharp 2-sentence hook as the opening <p>. '
            . '2. Immediately after, a summary box: <div class="key-takeaways"><h2>Key Takeaways</h2><ul><li>...</li> 3-5 concise bullets </ul></div>. '
            . '3. Body sections with question-based <h2> headings. Each <h2> MUST be followed immediately by a <p> whose first sentence is bolded (<strong>...</strong>) and is a direct 40-60 word answer to that heading question. Then 1-2 short paragraphs of 2-3 sentences each. '
            . '4. Use 2-3 real internal links naturally in the body, from the "Existing posts" list supplied. Link text must be natural anchor text, never a bare URL. If none are supplied, use no internal links — do not invent URLs. '
            . '5. Short paragraphs only (2-3 sentences). '
            . '6. End with an FAQ section: <h2>Frequently Asked Questions</h2> followed by 3-4 items, each as <h3>Question?</h3> then a <p> answer of 2-3 sentences. Do NOT include the JSON-LD script tag in html_content — it is added programmatically afterwards. '
            . '7. No <html>, <head>, <body>, <title> or <h1> tags. No markdown. No invented facts, statistics, dates, prices or quotes.';
    }

    public static function build_user_prompt($raw_text, $internal_links) {
        $links_block = 'None supplied — use no internal links.';
        if (!empty($internal_links)) {
            $lines = array();
            foreach (array_slice($internal_links, 0, 10) as $p) {
                if (!empty($p['link'])) {
                    $lines[] = '- "' . $p['title'] . '" — ' . $p['link'];
                }
            }
            if ($lines) {
                $links_block = implode("\n", $lines);
            }
        }
        return "Existing posts (for internal links — use 2-3 naturally, only if genuinely relevant):\n"
            . $links_block . "\n\nRaw notes / rough draft to optimise:\n" . trim($raw_text);
    }

    /** Resolve provider + model + key from settings. Returns array or WP_Error. */
    public static function resolve_config() {
        $s = wpab_get_settings();
        $provider = strtolower(trim($s['ai_provider']));
        if (!in_array($provider, array('anthropic', 'openai'), true)) {
            $provider = !empty($s['anthropic_key']) ? 'anthropic' : 'openai';
        }
        if ('anthropic' === $provider) {
            if (empty($s['anthropic_key'])) {
                return new WP_Error('wpab_no_key', 'No Anthropic API key — add one under Settings > Auto-Blogger.');
            }
            return array('provider' => 'anthropic', 'model' => $s['anthropic_model'] ?: 'claude-sonnet-4-5', 'key' => $s['anthropic_key']);
        }
        if (empty($s['openai_key'])) {
            return new WP_Error('wpab_no_key', 'No OpenAI API key — add one under Settings > Auto-Blogger.');
        }
        return array('provider' => 'openai', 'model' => $s['openai_model'] ?: 'gpt-4o', 'key' => $s['openai_key']);
    }

    public static function parse_llm_json($text) {
        $text = trim($text);
        $text = preg_replace('/^```(?:json)?\s*/', '', $text);
        $text = preg_replace('/\s*```$/', '', $text);
        $data = json_decode(trim($text), true);
        if (is_array($data)) {
            return $data;
        }
        if (preg_match('/\{.*\}/s', $text, $m)) {
            $data = json_decode($m[0], true);
            if (is_array($data)) {
                return $data;
            }
        }
        return new WP_Error('wpab_bad_json', 'The AI did not return parseable JSON. Please try again.');
    }

    public static function optimize($raw_text, $internal_links = array()) {
        if (strlen(trim($raw_text)) < 50) {
            return new WP_Error('wpab_short', 'Content is very short (< 50 characters). Add more detail for a useful post.');
        }
        $cfg = self::resolve_config();
        if (is_wp_error($cfg)) {
            return $cfg;
        }
        $prompt = self::build_user_prompt($raw_text, $internal_links);

        if ('anthropic' === $cfg['provider']) {
            $response = wp_remote_post('https://api.anthropic.com/v1/messages', array(
                'timeout' => 120,
                'headers' => array(
                    'Content-Type'      => 'application/json',
                    'x-api-key'         => $cfg['key'],
                    'anthropic-version' => '2023-06-01',
                ),
                'body' => wp_json_encode(array(
                    'model'      => $cfg['model'],
                    'max_tokens' => 4096,
                    'system'     => self::system_prompt(),
                    'messages'   => array(array('role' => 'user', 'content' => $prompt)),
                )),
            ));
        } else {
            $response = wp_remote_post('https://api.openai.com/v1/chat/completions', array(
                'timeout' => 120,
                'headers' => array(
                    'Content-Type'  => 'application/json',
                    'Authorization' => 'Bearer ' . $cfg['key'],
                ),
                'body' => wp_json_encode(array(
                    'model'           => $cfg['model'],
                    'response_format' => array('type' => 'json_object'),
                    'temperature'     => 0.4,
                    'messages'        => array(
                        array('role' => 'system', 'content' => self::system_prompt()),
                        array('role' => 'user', 'content' => $prompt),
                    ),
                )),
            ));
        }

        if (is_wp_error($response)) {
            return new WP_Error('wpab_api', 'AI request failed: ' . $response->get_error_message());
        }
        $code = (int) wp_remote_retrieve_response_code($response);
        $body = json_decode(wp_remote_retrieve_body($response), true);
        if (200 !== $code) {
            $msg = isset($body['error']['message']) ? $body['error']['message'] : wp_remote_retrieve_body($response);
            return new WP_Error('wpab_api', "AI request failed ({$code}): " . substr((string) $msg, 0, 300));
        }
        if ('anthropic' === $cfg['provider']) {
            $text = '';
            foreach ((array) ($body['content'] ?? array()) as $block) {
                if ('text' === ($block['type'] ?? '')) {
                    $text .= $block['text'];
                }
            }
        } else {
            $text = $body['choices'][0]['message']['content'] ?? '';
        }
        $result = self::parse_llm_json($text);
        if (is_wp_error($result)) {
            return $result;
        }
        return self::validate_and_normalize($result);
    }

    public static function validate_and_normalize($result) {
        $required = array('post_title', 'slug', 'focus_keyword', 'meta_description', 'excerpt', 'html_content', 'faq_schema_json_ld');
        $missing = array();
        foreach ($required as $f) {
            if (empty($result[$f])) {
                $missing[] = $f;
            }
        }
        if ($missing) {
            return new WP_Error('wpab_validation', 'Missing required field(s): ' . implode(', ', $missing));
        }
        $errors = array();
        $title = trim((string) $result['post_title']);
        if (strlen($title) < 50 || strlen($title) > 60) {
            $errors[] = 'post_title is ' . strlen($title) . ' chars (must be 50-60).';
        }
        $slug = sanitize_title((string) $result['slug']);
        $words = array_filter(explode('-', $slug));
        if (count($words) < 3 || count($words) > 5) {
            $errors[] = "slug should be 3-5 words, got '{$slug}'.";
        }
        $meta = trim((string) $result['meta_description']);
        if (strlen($meta) < 145 || strlen($meta) > 155) {
            $errors[] = 'meta_description is ' . strlen($meta) . ' chars (must be 145-155).';
        }
        $html = trim((string) $result['html_content']);
        if (stripos($html, '<h1') !== false || stripos($html, '<html') !== false) {
            $errors[] = 'html_content must not contain <h1> or <html> tags.';
        }
        if (strpos($html, '<div class="key-takeaways">') === false) {
            $errors[] = 'html_content is missing the <div class="key-takeaways"> box.';
        }
        if (substr_count(strtolower($html), '<h2') < 2) {
            $errors[] = 'html_content needs at least 2 question-based <h2> sections.';
        }
        if (strpos($html, 'Frequently Asked Questions') === false) {
            $errors[] = 'html_content is missing the FAQ section.';
        }
        if ($errors) {
            return new WP_Error('wpab_validation', 'SEO output failed validation: ' . implode(' ', $errors));
        }

        $schema = $result['faq_schema_json_ld'];
        if (is_string($schema)) {
            $schema = json_decode($schema, true);
        }
        if (!is_array($schema) || empty($schema['mainEntity'])) {
            return new WP_Error('wpab_validation', 'faq_schema_json_ld has no mainEntity questions.');
        }
        $schema['@context'] = $schema['@context'] ?? 'https://schema.org';
        $schema['@type'] = $schema['@type'] ?? 'FAQPage';
        $script = '<script type="application/ld+json">' . wp_json_encode($schema) . '</script>';
        // Strip any LLM-added copy, then append ours (idempotent).
        $html = preg_replace('/<script type="application\/ld\+json">.*?<\/script>\s*$/s', '', $html);
        $html = trim($html) . "\n\n" . $script;

        return array(
            'post_title'         => $title,
            'slug'               => $slug,
            'focus_keyword'      => trim((string) $result['focus_keyword']),
            'meta_description'   => $meta,
            'excerpt'            => trim((string) $result['excerpt']),
            'html_content'       => $html,
            'faq_schema_json_ld' => $schema,
            'faq_script'         => $script,
        );
    }
}
