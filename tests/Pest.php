<?php

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The suite does not boot WordPress: it covers pure logic and repository
| invariants. Behaviour that needs WordPress is covered by bin/smoke-test.sh and
| tests/recovery/run.sh against the real containers.
*/

defined('ABSPATH') || define('ABSPATH', '/tmp/not-wordpress/');

require_once __DIR__ . '/../web/app/mu-plugins/proger-security.php';
require_once __DIR__ . '/../tools/content-recovery/src/DumpReader.php';
require_once __DIR__ . '/../tools/content-recovery/src/Selector.php';
require_once __DIR__ . '/../tools/content-recovery/src/ImageProcessor.php';

/** Harmless marker instead of a working payload. */
const PHP_MARKER = '<?php echo "synthetic-test-marker"; ?>';

function temporary_directory(): string
{
    $dir = sys_get_temp_dir() . '/proger-tests-' . bin2hex(random_bytes(6));
    mkdir($dir);

    return $dir;
}

function sample_image(string $path, int $width = 64, int $height = 48): string
{
    $image = imagecreatetruecolor($width, $height);
    imagefilledrectangle($image, 0, 0, $width, $height, (int) imagecolorallocate($image, 20, 120, 200));
    match (pathinfo($path, PATHINFO_EXTENSION)) {
        'png' => imagepng($image, $path),
        'gif' => imagegif($image, $path),
        'webp' => imagewebp($image, $path),
        default => imagejpeg($image, $path, 90),
    };

    return $path;
}
