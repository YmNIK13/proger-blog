<?php

declare(strict_types=1);

namespace ProgerBlog\Recovery;

use GdImage;
use RuntimeException;

use function ProgerBlog\Security\find_code_in_binary;

/**
 * Validates images and writes a freshly encoded copy.
 *
 * The original bytes are never copied: a new file is encoded from decoded pixels,
 * which removes metadata, trailing data and anything the scanner did not know.
 */
final class ImageProcessor
{
    private const MIME_BY_EXTENSION = [
        'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'gif' => 'image/gif', 'webp' => 'image/webp',
    ];

    private const MAX_BYTES = 40 * 1024 * 1024;

    private const MAX_PIXELS = 50_000_000;

    /** @return string|null reason for rejection, null when the file is acceptable */
    public function reject(string $path): ?string
    {
        if (is_link($path) || !is_file($path)) {
            return 'not a regular file';
        }

        $name = basename($path);
        $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        if (!isset(self::MIME_BY_EXTENSION[$extension])) {
            return "extension \"$extension\" is not on the allowlist";
        }
        if (preg_match('/\.(?:php\d?|phtml|pht|phar|cgi|pl|py|asp|aspx|jsp|sh|html?|svg|js)\./i', $name) === 1) {
            return 'double extension';
        }
        if (preg_match('/[\x00-\x1f\x7f\/\\\\]/', $name) === 1) {
            return 'control characters in the file name';
        }

        $size = (int) filesize($path);
        if ($size === 0 || $size > self::MAX_BYTES) {
            return "unexpected size: $size bytes";
        }

        $bytes = (string) file_get_contents($path);
        $code = find_code_in_binary($bytes);
        if ($code !== null) {
            return "embedded code: $code";
        }

        $expected = self::MIME_BY_EXTENSION[$extension];
        $detected = (string) (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
        if ($detected !== $expected) {
            return "content is $detected, extension says $expected";
        }

        $info = @getimagesizefromstring($bytes);
        if ($info === false || $info['mime'] !== $expected) {
            return 'image header cannot be parsed';
        }
        if ($info[0] < 1 || $info[1] < 1 || $info[0] * $info[1] > self::MAX_PIXELS) {
            return "unexpected dimensions: {$info[0]}x{$info[1]}";
        }
        if ($expected === 'image/gif' && preg_match_all('/\x00\x21\xF9\x04.{4}\x00[\x2C\x21]/s', $bytes) > 1) {
            return 'animated GIF: re-encoding would drop frames, handle it manually';
        }
        if ($expected === 'image/webp' && str_contains(substr($bytes, 0, 64), 'ANIM')) {
            return 'animated WebP: re-encoding would drop frames, handle it manually';
        }

        return null;
    }

    /** Re-encodes an accepted image. The target file appears only when complete. */
    public function reencode(string $source, string $target): void
    {
        $bytes = (string) file_get_contents($source);
        $image = @imagecreatefromstring($bytes);
        if (!$image instanceof GdImage) {
            throw new RuntimeException('image cannot be decoded');
        }

        $mime = self::MIME_BY_EXTENSION[strtolower(pathinfo($target, PATHINFO_EXTENSION))];
        if ($mime === 'image/jpeg') {
            $image = $this->applyOrientation($image, $source);
        }

        imagealphablending($image, false);
        imagesavealpha($image, true);

        $temporary = $target . '.tmp';
        $written = match ($mime) {
            'image/jpeg' => imagejpeg($image, $temporary, 90),
            'image/png' => imagepng($image, $temporary, 9),
            'image/gif' => imagegif($image, $temporary),
            'image/webp' => (imageistruecolor($image) || imagepalettetotruecolor($image)) && imagewebp($image, $temporary, 90),
        };

        if (!$written || filesize($temporary) === 0) {
            @unlink($temporary);
            throw new RuntimeException('image cannot be encoded');
        }

        chmod($temporary, 0o644);
        rename($temporary, $target);
    }

    private function applyOrientation(GdImage $image, string $source): GdImage
    {
        $exif = function_exists('exif_read_data') ? @exif_read_data($source) : false;
        $angle = match ((int) ($exif['Orientation'] ?? 1)) {
            3 => 180,
            6 => 270,
            8 => 90,
            default => 0,
        };

        return $angle === 0 ? $image : (imagerotate($image, $angle, 0) ?: $image);
    }
}
