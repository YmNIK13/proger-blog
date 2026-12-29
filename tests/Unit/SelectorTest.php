<?php

declare(strict_types=1);

use ProgerBlog\Recovery\Selector;

function post_row(array $values = []): array
{
    return $values + [
        'post_type' => 'post', 'post_status' => 'publish', 'post_author' => '1',
        'post_date' => '2026-01-10 10:00:00', 'post_modified' => '2026-05-10 21:00:00',
    ];
}

function statuses(array $posts, ?int $author = null): array
{
    return array_map(
        static fn(array $decision): string => $decision['status'],
        (new Selector('2026-05-10', $author))->select($posts)['decisions'],
    );
}

test('original articles are accepted, including the last legitimate day', function () {
    expect(statuses([10 => post_row(), 11 => post_row(['post_type' => 'attachment', 'post_status' => 'inherit'])]))
        ->toBe([10 => 'accept', 11 => 'accept']);
});

test('records created by the attack are rejected by type', function (string $type) {
    expect(statuses([10 => post_row(), 11 => post_row(['post_type' => $type])]))->toBe([10 => 'accept', 11 => 'reject']);
})->with(['customize_changeset', 'request', 'user_request', 'oembed_cache', 'revision', 'custom_css']);

test('later changes, pages, drafts and other authors need a decision', function (array $values) {
    expect(statuses([10 => post_row(), 11 => post_row(), 12 => post_row($values)])[12])->toBe('review');
})->with([
    'modified after the cutoff' => [['post_modified' => '2026-07-23 01:00:00']],
    'invalid date' => [['post_modified' => '0000-00-00 00:00:00']],
    'page' => [['post_type' => 'page']],
    'draft' => [['post_status' => 'draft']],
    'another author' => [['post_author' => '99']],
]);

test('a back-dated article is caught by its ID', function () {
    $posts = [10 => post_row(), 50 => post_row(['post_type' => 'request', 'post_date' => '2026-07-23 01:00:00']), 51 => post_row()];

    expect(statuses($posts))->toBe([10 => 'accept', 50 => 'reject', 51 => 'review']);
});
