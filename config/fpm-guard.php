<?php

/**
 * Second barrier behind the Nginx allowlist (auto_prepend_file, PHP-FPM only).
 *
 * PHP-FPM executes whatever SCRIPT_FILENAME it is given. If a request reaches it
 * around Nginx or through a wrong rule, a PHP file dropped into uploads or cache
 * still does not run as an entry point.
 */

declare(strict_types=1);

(static function (): void {
    $script = realpath($_SERVER['SCRIPT_FILENAME'] ?? '');
    $root = dirname(__DIR__) . '/web/';

    if ($script === $root . 'index.php'
        || ($script !== false && preg_match('#^' . preg_quote($root, '#') . 'wp/wp-(?:login|cron|admin/[a-z0-9-]+)\.php$#', $script) === 1)) {
        return;
    }

    http_response_code(403);
    error_log('[proger-audit] ' . json_encode(['event' => 'entry_point_blocked', 'script' => (string) $script]));
    exit;
})();
