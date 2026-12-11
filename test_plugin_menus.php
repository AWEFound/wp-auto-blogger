<?php
/**
 * Offline test that the plugin actually registers its admin menus.
 * Run: php test_plugin_menus.php
 * Stubs WordPress hooks; fires plugins_loaded then admin_menu and
 * checks what menus / submenus / plugin links were registered.
 */
define('ABSPATH', __DIR__ . '/');
$GLOBALS['actions'] = array();
$GLOBALS['menus'] = array();
$GLOBALS['submenus'] = array();
$GLOBALS['filters'] = array();

function add_action($hook, $cb, $p = 10, $a = 1) { $GLOBALS['actions'][$hook][] = $cb; }
function add_filter($hook, $cb, $p = 10, $a = 1) { $GLOBALS['filters'][$hook][] = $cb; }
function do_action($hook) {
    foreach ($GLOBALS['actions'][$hook] ?? array() as $cb) { $cb(); }
}
function plugin_dir_path($f) { return dirname($f) . '/'; }
function plugin_dir_url($f) { return 'https://example.com/wp-content/plugins/wp-auto-blogger/'; }
function plugin_basename($f) { return 'wp-auto-blogger/wp-auto-blogger.php'; }
function register_activation_hook($f, $cb) {}
function get_option($k, $d = false) { return $d; }
function add_option($k, $v) {}
function set_transient($k, $v, $t) {}
function get_transient($k) { return false; }
function add_menu_page($title, $menu, $cap, $slug, $cb, $icon = '', $pos = null) {
    $GLOBALS['menus'][] = array('title' => $title, 'menu' => $menu, 'slug' => $slug);
    return 'toplevel_page_' . $slug;
}
function add_submenu_page($parent, $title, $menu, $cap, $slug, $cb) {
    $GLOBALS['submenus'][] = array('parent' => $parent, 'title' => $title, 'slug' => $slug);
    return $parent . '_page_' . $slug;
}
function add_posts_page($t, $m, $c, $s, $cb) { $GLOBALS['submenus'][] = array('parent' => 'edit.php', 'title' => $t, 'slug' => $s); }
function add_options_page($t, $m, $c, $s, $cb) { $GLOBALS['submenus'][] = array('parent' => 'options-general.php', 'title' => $t, 'slug' => $s); }
function register_setting($g, $o, $a = array()) {}
function esc_url($u) { return $u; }
function admin_url($p = '') { return 'https://example.com/wp-admin/' . $p; }

require __DIR__ . '/wordpress-plugin/wp-auto-blogger/wp-auto-blogger.php';
do_action('plugins_loaded');
do_action('admin_menu');

function check($name, $cond) {
    echo ($cond ? "PASS  " : "FAIL  ") . $name . "\n";
    if (!$cond) { exit(1); }
}
check('top-level Auto-Blogger menu registered',
    in_array('wp-auto-blogger', array_column($GLOBALS['menus'], 'slug'), true));
check('Create Post submenu registered',
    in_array('wp-auto-blogger-create', array_column($GLOBALS['submenus'], 'slug'), true));
check('SEO Tools / Media / Analytics / Connections submenus registered',
    in_array('wp-auto-blogger-seo-tools', array_column($GLOBALS['submenus'], 'slug'), true)
    && in_array('wp-auto-blogger-media', array_column($GLOBALS['submenus'], 'slug'), true)
    && in_array('wp-auto-blogger-analytics', array_column($GLOBALS['submenus'], 'slug'), true)
    && in_array('wp-auto-blogger-connections', array_column($GLOBALS['submenus'], 'slug'), true));
$settings = array_filter($GLOBALS['submenus'], function ($s) { return $s['slug'] === 'wp-auto-blogger-settings'; });
check('Settings entry registered (Settings menu; top-level equivalent is Connections)', count($settings) >= 1);
check('plugin action links filter registered',
    !empty($GLOBALS['filters']['plugin_action_links_wp-auto-blogger/wp-auto-blogger.php']));
echo "Menus: " . json_encode($GLOBALS['menus']) . "\n";
echo "Submenus: " . json_encode($GLOBALS['submenus']) . "\n";
echo "\nAll menu tests passed.\n";
