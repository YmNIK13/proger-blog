<?php

declare(strict_types=1);

use ProgerBlog\Recovery\ImageProcessor;

beforeEach(function () {
    $this->dir = temporary_directory();
    $this->images = new ImageProcessor();
});

afterEach(function () {
    array_map('unlink', glob($this->dir . '/*') ?: []);
    rmdir($this->dir);
});

test('valid images are accepted and re-encoded', function (string $extension) {
    $source = sample_image("$this->dir/a.$extension");
    expect($this->images->reject($source))->toBeNull();

    $this->images->reencode($source, "$this->dir/b.$extension");
    expect(getimagesize("$this->dir/b.$extension")[0])->toBe(64)
        ->and(getimagesize("$this->dir/b.$extension")['mime'])->toBe(getimagesize($source)['mime']);
})->with(['jpg', 'png', 'gif', 'webp']);

test('a JPEG with appended or embedded PHP is rejected', function () {
    $file = sample_image("$this->dir/a.jpg");
    file_put_contents($file, PHP_MARKER, FILE_APPEND);
    expect($this->images->reject($file))->toContain('embedded code');

    $file = sample_image("$this->dir/c.jpg");
    $bytes = file_get_contents($file);
    $comment = "\xff\xfe" . pack('n', strlen(PHP_MARKER) + 2) . PHP_MARKER;
    file_put_contents($file, substr($bytes, 0, 2) . $comment . substr($bytes, 2));
    expect($this->images->reject($file))->toContain('embedded code');
});

test('re-encoding drops trailing data the scanner does not recognise', function () {
    $file = sample_image("$this->dir/a.jpg");
    file_put_contents($file, 'UNKNOWN-TRAILER', FILE_APPEND);
    expect($this->images->reject($file))->toBeNull();

    $this->images->reencode($file, "$this->dir/b.jpg");
    expect(file_get_contents("$this->dir/b.jpg"))->not->toContain('UNKNOWN-TRAILER');
});

test('disguised files are rejected', function () {
    sample_image("$this->dir/a.png");
    rename("$this->dir/a.png", "$this->dir/a.jpg");
    file_put_contents("$this->dir/b.jpg", 'plain text');
    file_put_contents("$this->dir/c.php", PHP_MARKER);
    file_put_contents("$this->dir/d.svg", '<svg xmlns="http://www.w3.org/2000/svg"/>');
    sample_image("$this->dir/tmp.jpg");
    rename("$this->dir/tmp.jpg", "$this->dir/e.php.jpg");
    symlink('/etc/hostname', "$this->dir/f.jpg");

    foreach (['a.jpg', 'b.jpg', 'c.php', 'd.svg', 'e.php.jpg', 'f.jpg'] as $name) {
        expect($this->images->reject("$this->dir/$name"))->not->toBeNull();
    }
});
