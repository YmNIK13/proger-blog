<?php

/**
 * Plugin Name: Proger Security
 * Description: Application-level hardening that must not depend on database options: anonymous REST limits, no XML-RPC, no registration, mandatory 2FA for administrators, upload scanning, audit log.
 * Version: 1.0.0
 * License: MIT
 */

declare(strict_types=1);

namespace ProgerBlog\Security;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Detects PHP or script code hidden in a binary file.
 *
 * Long markers cannot appear in compressed image data by chance. The short tags
 * "<?=" and "<?" can, so they count only when readable code follows them.
 */
function find_code_in_binary(string $bytes): ?string
{
    $patterns = [
        'php open tag' => '/<\?php[\s\/(;]/i',
        'php short tag' => '/<\?(?:=|\s)[\x20-\x7e\s]{0,80}(?:\$[a-z_]|[a-z_]{3,}\s*\()[\x20-\x7e\s]{4}/i',
        'phar stub' => '/__HALT_COMPILER\s*\(/i',
        'script element' => '/<script[\s>\/]/i',
        'code execution call' => '/\b(?:eval|assert|system|passthru|shell_exec|base64_decode|gzinflate|str_rot13)\s*\(\s*[$"\'a-z_@]/i',
        'request superglobal' => '/\$_(?:GET|POST|REQUEST|COOKIE|SERVER|FILES)\s*\[/',
    ];

    foreach ($patterns as $name => $pattern) {
        if (preg_match($pattern, $bytes) === 1) {
            return $name;
        }
    }

    return null;
}

/**
 * REST routes that anonymous visitors have no reason to call on this site.
 *
 * The WordPress router is case-insensitive, so the comparison is as well.
 */
function is_restricted_rest_route(string $route): bool
{
    $route = strtolower('/' . trim((string) preg_replace('#/+#', '/', $route), '/'));

    foreach (['/batch/v1', '/wp/v2/users', '/wp-abilities/v1', '/wp-super-cache/v1'] as $prefix) {
        if ($route === $prefix || str_starts_with($route, $prefix . '/')) {
            return true;
        }
    }

    return false;
}

/**
 * One JSON line per security-relevant event, written to the container log.
 *
 * @param array<string, mixed> $context
 */
function audit(string $event, array $context = []): void
{
    $actor = function_exists('wp_get_current_user') ? wp_get_current_user() : null;

    error_log('[proger-audit] ' . wp_json_encode([
        'event' => $event,
        'actor' => $actor instanceof \WP_User && $actor->exists() ? $actor->user_login : null,
        'ip' => $_SERVER['REMOTE_ADDR'] ?? (PHP_SAPI === 'cli' ? 'cli' : null),
        'time' => gmdate('c'),
    ] + $context, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
}

if (!function_exists('add_filter')) {
    return;
}

/*
 * XML-RPC: not used by the site, a classic brute-force and SSRF vector. Nginx
 * does not route xmlrpc.php either.
 */
if (defined('XMLRPC_REQUEST')) {
    status_header(403);
    exit;
}
add_filter('xmlrpc_enabled', '__return_false');
add_filter('xmlrpc_methods', '__return_empty_array');
add_filter('pings_open', '__return_false', 20);
add_filter('wp_headers', static function (array $headers): array {
    unset($headers['X-Pingback']);

    return $headers;
});
remove_action('wp_head', 'rsd_link');
remove_action('wp_head', 'wp_generator');
add_filter('the_generator', '__return_empty_string');

/*
 * REST API. Runs for every dispatch, whichever way the route was passed: a pretty
 * URL, ?rest_route= or a POST field that Nginx cannot see. Gutenberg sends a nonce
 * and is not affected.
 */
add_filter('rest_pre_dispatch', static function (mixed $result, \WP_REST_Server $server, \WP_REST_Request $request): mixed {
    if (is_restricted_rest_route($request->get_route()) && !current_user_can('edit_posts')) {
        return new \WP_Error(
            'rest_forbidden',
            'Authentication is required for this endpoint.',
            ['status' => rest_authorization_required_code()],
        );
    }

    return $result;
}, PHP_INT_MAX, 3);

/*
 * Accounts. The values are pinned here, so changing an option through SQL
 * injection cannot open registration.
 */
add_filter('pre_option_users_can_register', static fn(): string => '0');
add_filter('pre_option_default_role', static fn(): string => 'subscriber');
add_filter('wp_is_application_passwords_available', '__return_false');
add_filter('login_errors', static fn(): string => 'Неправильний логін або пароль.');
add_filter('wp_sitemaps_add_provider', static fn(mixed $provider, string $name): mixed => $name === 'users' ? false : $provider, 10, 2);

/*
 * Two-factor authentication. Loaded from here, not from active_plugins or the
 * Bedrock autoloader cache: neither the admin area nor a changed option can turn
 * it off. E-mail codes are removed because the server sends no mail.
 */
if (is_readable(__DIR__ . '/two-factor/two-factor.php')) {
    require_once __DIR__ . '/two-factor/two-factor.php';
}
add_filter('two_factor_providers', static function (array $providers): array {
    unset($providers['Two_Factor_Email'], $providers['Two_Factor_Dummy']);

    return $providers;
}, PHP_INT_MAX);

/**
 * Administrators without a second factor may only open their profile to set it up.
 * Also true when the two-factor plugin is missing: no 2FA means no privileges.
 */
function is_two_factor_setup_pending(\WP_User $user): bool
{
    static $pending = [];

    if ((defined('WP_CLI') && WP_CLI) || !in_array(wp_get_environment_type(), ['production', 'staging'], true)) {
        return false;
    }
    if (!isset($pending[$user->ID])) {
        $pending[$user->ID] = false; // capability checks made by the plugin itself
        $pending[$user->ID] = !class_exists('Two_Factor_Core') || !\Two_Factor_Core::is_user_using_two_factor($user);
    }

    return $pending[$user->ID];
}

// Enforced on capabilities, so it covers wp-admin, REST and admin-ajax alike.
add_filter('user_has_cap', static function (array $all, array $caps, array $args, \WP_User $user): array {
    if (empty($all['manage_options']) || !is_two_factor_setup_pending($user)) {
        return $all;
    }

    return array_intersect_key($all, ['read' => true, 'exist' => true, 'level_0' => true]);
}, PHP_INT_MAX, 4);

$to_two_factor_setup = static function (): void {
    $user = wp_get_current_user();
    if (in_array('administrator', $user->roles, true) && is_two_factor_setup_pending($user)
        && !wp_doing_ajax() && ($GLOBALS['pagenow'] ?? '') !== 'profile.php') {
        wp_safe_redirect(self_admin_url('profile.php#two-factor-options'));
        exit;
    }
};
add_action('admin_init', $to_two_factor_setup, 1);
add_action('admin_page_access_denied', $to_two_factor_setup, 1);
add_action('admin_notices', static function (): void {
    $user = wp_get_current_user();
    if (in_array('administrator', $user->roles, true) && is_two_factor_setup_pending($user)) {
        wp_admin_notice(
            'Увімкніть двофакторну автентифікацію нижче («Two-Factor Options» → Authenticator App) і збережіть резервні коди. До цього права адміністратора обмежені.',
            ['type' => 'error'],
        );
    }
});

// ?author=N would redirect to /author/<login>/ and disclose logins.
add_action('template_redirect', static function (): void {
    if (isset($_GET['author']) && !is_user_logged_in()) {
        global $wp_query;
        $wp_query->set_404();
        status_header(404);
        nocache_headers();
        remove_action('template_redirect', 'redirect_canonical');
    }
}, 0);

// The /random/ redirect of WordPress 7.2 is uncacheable and unused.
add_filter('wp_enable_random_content_redirect', '__return_false');

/*
 * Uploads: refuse files that carry code, whatever their extension or MIME type.
 */
$scan_upload = static function (array $file): array {
    $path = (string) ($file['tmp_name'] ?? '');
    $bytes = $path !== '' && is_readable($path) ? file_get_contents($path) : false;

    if ($bytes === false) {
        return $file;
    }

    $code = find_code_in_binary($bytes);
    if ($code !== null) {
        audit('upload_rejected', ['file' => (string) ($file['name'] ?? ''), 'reason' => $code]);
        $file['error'] = 'Файл відхилено: усередині знайдено виконуваний код.';
    }

    return $file;
};
add_filter('wp_handle_upload_prefilter', $scan_upload);
add_filter('wp_handle_sideload_prefilter', $scan_upload);

/*
 * Page cache housekeeping: the plugin schedules it only when its settings are
 * saved, which never happens with the immutable configuration.
 */
add_action('init', static function (): void {
    if (defined('WP_CACHE') && WP_CACHE && function_exists('schedule_wp_gc') && !wp_next_scheduled('wp_cache_gc')) {
        schedule_wp_gc(1);
    }
}, 20);

/*
 * Audit log. It covers changes made through the WordPress API. Rows inserted by
 * raw SQL do not trigger hooks: docker/verify-runtime.sh looks for those.
 */
add_action('user_register', static function (int $user_id): void {
    $user = get_userdata($user_id);
    audit('user_created', ['user' => $user ? $user->user_login : $user_id, 'roles' => $user ? $user->roles : []]);
});
add_action('set_user_role', static function (int $user_id, string $role, array $old_roles): void {
    audit('role_changed', ['user_id' => $user_id, 'from' => array_values($old_roles), 'to' => $role]);
}, 10, 3);
add_action('add_user_role', static function (int $user_id, string $role): void {
    audit('role_added', ['user_id' => $user_id, 'role' => $role]);
}, 10, 2);
add_action('deleted_user', static function (int $user_id): void {
    audit('user_deleted', ['user_id' => $user_id]);
});
add_action('after_password_reset', static function (\WP_User $user): void {
    audit('password_reset', ['user' => $user->user_login]);
});
add_action('profile_update', static function (int $user_id, \WP_User $before): void {
    $after = get_userdata($user_id);
    if ($after && $after->user_pass !== $before->user_pass) {
        audit('password_changed', ['user' => $after->user_login]);
    }
    if ($after && $after->user_email !== $before->user_email) {
        audit('email_changed', ['user' => $after->user_login]);
    }
}, 10, 2);
add_action('wp_login', static function (string $login, \WP_User $user): void {
    audit('login', ['user' => $login, 'roles' => $user->roles]);
}, 10, 2);
add_action('two_factor_user_authenticated', static function (\WP_User $user): void {
    audit('login_second_factor', ['user' => $user->user_login]);
});
add_action('wp_login_failed', static function (string $login): void {
    audit('login_failed', ['user' => mb_substr($login, 0, 60)]);
});
add_action('activated_plugin', static function (string $plugin): void {
    audit('plugin_activated', ['plugin' => $plugin]);
});
add_action('deactivated_plugin', static function (string $plugin): void {
    audit('plugin_deactivated', ['plugin' => $plugin]);
});
add_action('updated_option', static function (string $option): void {
    if (in_array($option, ['admin_email', 'default_role', 'home', 'siteurl', 'template', 'stylesheet', 'users_can_register', 'wp_user_roles'], true)) {
        audit('option_changed', ['option' => $option]);
    }
});
