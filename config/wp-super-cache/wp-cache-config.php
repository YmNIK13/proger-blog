<?php

/**
 * Immutable WP Super Cache settings.
 *
 * The Dockerfile installs this file as web/app/wp-cache-config.php, owned by root.
 * The plugin settings page therefore cannot change it: edit this file and rebuild.
 * Only files under web/app/cache are writable at runtime, and none of them is
 * ever executed as PHP.
 */

if (!defined('WPCACHEHOME')) {
    define('WPCACHEHOME', WP_CONTENT_DIR . '/plugins/wp-super-cache/');
}

$cache_enabled = true;
$super_cache_enabled = true;
$wp_cache_mod_rewrite = 0; // served by PHP, no .htaccess
$wp_cache_slash_check = 1; // permalinks end with "/"; without this only the home page is served from cache
$cache_path = WP_CONTENT_DIR . '/cache/';
$file_prefix = 'wp-cache-';
$cache_compression = 0; // compression belongs to Nginx / Cloudflare
$sem_id = 1303181;
$wp_cache_mutex_disabled = 1;

// Expiry and garbage collection.
$cache_max_time = 3600;
$cache_schedule_type = 'interval';
$cache_time_interval = 600;
$cache_scheduled_time = '00:00';
$cache_schedule_interval = 'daily';
$wp_cache_shutdown_gc = 0;
$cache_gc_email_me = 0;
$cache_rebuild_files = 1;

// What must never be cached: logged-in users, query strings, search, feeds.
$wp_cache_not_logged_in = 2;
$wp_cache_make_known_anon = 0;
$wp_cache_no_cache_for_get = 1;
$cache_rejected_uri = ['wp-.*\\.php', 'index\\.php', 'wp-json'];
$cache_acceptable_files = [];
$cache_rejected_user_agent = [];
$cached_direct_pages = [];
$wp_cache_pages = [
    'search' => 1,
    'feed' => 1,
    'category' => 0,
    'home' => 0,
    'frontpage' => 0,
    'tag' => 0,
    'archives' => 0,
    'pages' => 0,
    'single' => 0,
    'author' => 0,
];

// "mfunc" would run PHP embedded in cached HTML. It must stay disabled.
$wp_cache_mfunc_enabled = 0;
$wp_super_cache_late_init = 0;

$wp_cache_plugins_dir = WPCACHEHOME . 'plugins';
$wp_cache_clear_on_post_edit = 1;
$wp_cache_refresh_single_only = 0;
$wp_cache_front_page_checks = 1;
$wp_super_cache_comments = 0;
$wp_cache_hello_world = 0;
$wp_cache_hide_donation = 1;
$wp_cache_cron_check = 1;
$wp_cache_disable_utf8 = 0;
$wp_supercache_304 = 0;
$wp_supercache_cache_list = 0;
$wpsc_save_headers = 0;
$wpsc_served_header = true; // X-WP-Super-Cache on hits, checked by bin/smoke-test.sh
$ossdlcdn = 0;

$wp_cache_mobile = 0;
$wp_cache_mobile_enabled = 0;
$wp_cache_mobile_whitelist = '';
$wp_cache_mobile_browsers = '';
$wp_cache_mobile_prefixes = '';

$wp_cache_preload_on = 0;
$wp_cache_preload_interval = 600;
$wp_cache_preload_posts = 0;
$wp_cache_preload_taxonomies = 0;
$wp_cache_preload_email_me = 0;
$wp_cache_preload_email_volume = 'none';

$wp_super_cache_debug = 0;
$wp_super_cache_advanced_debug = 0;
$wp_cache_debug_to_file = 0;
$wp_cache_debug_level = 0;
$wp_cache_debug_ip = '';
$wp_cache_debug_log = '';
$wp_cache_debug_email = '';
$wp_super_cache_front_page_text = '';
$wp_super_cache_front_page_clear = 0;
$wp_super_cache_front_page_check = 0;
$wp_super_cache_front_page_notification = '0';
$wpsc_version = 169;
