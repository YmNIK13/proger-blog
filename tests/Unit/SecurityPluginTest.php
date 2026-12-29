<?php

declare(strict_types=1);

use function ProgerBlog\Security\find_code_in_binary;
use function ProgerBlog\Security\is_restricted_rest_route;

test('code hidden in binary data is detected', function (string $payload) {
    expect(find_code_in_binary(random_bytes(200) . $payload . random_bytes(200)))->not->toBeNull();
})->with([
    'open tag' => [PHP_MARKER],
    'upper case tag' => ['<?PHP echo 1;'],
    'short echo tag' => ['<?= $value ?> text'],
    'short tag' => ["<? echo(\$value); \n // more"],
    'phar stub' => ['__HALT_COMPILER();'],
    'script element' => ['<script src=x>'],
    'superglobal' => ['$_POST["x"]'],
]);

test('image metadata and random bytes are not reported', function () {
    expect(find_code_in_binary('<?xpacket begin="" id="W5M0MpCehiHzreSzNTczkc9d"?><x:xmpmeta><rdf:RDF/></x:xmpmeta><?xpacket end="w"?>'))->toBeNull()
        ->and(find_code_in_binary('<?xml version="1.0"?>'))->toBeNull()
        ->and(find_code_in_binary("\xff\xd8\x00<?=\x80\x01\x02\xff"))->toBeNull();

    mt_srand(7);
    $noise = '';
    for ($i = 0; $i < 4 * 1024 * 1024; $i += 4) {
        $noise .= pack('N', mt_rand(0, 0x7fffffff) * 2);
    }
    expect(find_code_in_binary($noise))->toBeNull();
});

test('restricted REST routes match however they are written', function (string $route) {
    expect(is_restricted_rest_route($route))->toBeTrue();
})->with(['/batch/v1', '/batch/v1/', '//batch//v1', '/BATCH/v1', 'batch/v1', '/wp/v2/users', '/wp/v2/users/1', '/WP/V2/Users', '/wp-abilities/v1/abilities', '/wp-super-cache/v1/settings']);

test('public REST routes stay available', function (string $route) {
    expect(is_restricted_rest_route($route))->toBeFalse();
})->with(['/', '/wp/v2/posts', '/wp/v2/posts/1', '/wp/v2/usersx', '/oembed/1.0/embed', '/batch/v10']);
