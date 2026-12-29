<?php

/**
 * Content recovery for the clean installation.
 *
 * Loaded only by WP-CLI in the "cli" image:
 *   wp --require=/app/tools/content-recovery/load.php proger-recovery run ...
 *
 * See docs/security/content-recovery.md.
 */

declare(strict_types=1);

require_once __DIR__ . '/src/DumpReader.php';
require_once __DIR__ . '/src/Selector.php';
require_once __DIR__ . '/src/ContentInspector.php';
require_once __DIR__ . '/src/ImageProcessor.php';
require_once __DIR__ . '/src/Importer.php';
require_once __DIR__ . '/src/Command.php';

if (defined('WP_CLI') && WP_CLI) {
    WP_CLI::add_command('proger-recovery', ProgerBlog\Recovery\Command::class);
}
