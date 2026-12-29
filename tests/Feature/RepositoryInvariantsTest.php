<?php

declare(strict_types=1);

/** Regressions that would silently undo the hardening. */
function repository_file(string $path): string
{
    return (string) file_get_contents(dirname(__DIR__, 2) . '/' . $path);
}

function compose_service(string $name): string
{
    preg_match('/^    ' . $name . ':\n((?:(?: {8,}.*)?\n)+)/m', repository_file('docker-compose.prod.yml'), $m);

    return $m[1] ?? '';
}

test('no secrets are committed in application configuration', function () {
    foreach (['web/wp-config.php', 'config/application.php'] as $file) {
        expect(repository_file($file))->not->toMatch('/define\([^)]*(?:KEY|SALT|PASSWORD|SECRET)[^)]*,\s*[\'"][^\'"]{12,}/');
    }
});

test('file modifications cannot be re-enabled through the environment', function () {
    expect(repository_file('config/application.php'))
        ->toContain("Config::define('DISALLOW_FILE_EDIT', true)")
        ->toContain("Config::define('DISALLOW_FILE_MODS', true)");
});

test('production containers stay locked down', function () {
    foreach (['nginx', 'wp_php', 'cli', 'db'] as $service) {
        expect(compose_service($service))->toContain('<<: *hardening');
    }
    expect(repository_file('docker-compose.prod.yml'))->toContain('read_only: true')->toContain('cap_drop: [ALL]')
        ->toContain('no-new-privileges:true');
    foreach (['wp_php', 'cli', 'db'] as $service) {
        expect(compose_service($service))->not->toContain('ports:');
    }
    expect(compose_service('nginx'))->toContain('"127.0.0.1:');
});

test('the compromised data locations are not mounted', function () {
    expect(preg_replace('/^\s*#.*$/m', '', repository_file('docker-compose.prod.yml')))
        ->not->toContain('/app/db/blog')->not->toContain('./web/app')->not->toContain('.runtime');
});

test('page cache never evaluates PHP from cached files', function () {
    expect(repository_file('config/wp-super-cache/wp-cache-config.php'))->toContain('$wp_cache_mfunc_enabled = 0;');
});

test('the theme loads no third-party scripts', function () {
    $theme = 'web/app/themes/proger-blog/';
    expect(repository_file($theme . 'src/blocks/code/view.js'))->not->toMatch('#https?://#');
    expect(repository_file($theme . 'inc/assets.php'))->not->toMatch('/wp_(?:enqueue|register)_script\w*\([^;]*https?:/s');
});

test('two-factor authentication is a must-use plugin and cannot be deactivated', function () {
    $composer = json_decode(repository_file('composer.json'), true);

    expect($composer['require'])->toHaveKey('wp-plugin/two-factor')
        ->and($composer['extra']['installer-paths']['web/app/mu-plugins/{$name}/'])->toContain('wp-plugin/two-factor')
        ->and(repository_file('web/app/mu-plugins/proger-security.php'))->toContain("require_once __DIR__ . '/two-factor/two-factor.php'");
});

test('must-use plugins enter the image by name only', function () {
    preg_match_all('#^!(web/app/(?:mu-)?plugins/.+)$#m', repository_file('.dockerignore'), $allowed);

    expect($allowed[1])->toBe([
        'web/app/mu-plugins/bedrock-autoloader.php',
        'web/app/mu-plugins/proger-security.php',
    ]);
});
