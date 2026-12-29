<?php

declare(strict_types=1);

namespace ProgerBlog\Recovery;

/**
 * Decides which rows of wp_posts are candidates. Pure logic, no WordPress.
 *
 *   accept  every automatic check passed
 *   review  a person has to list the ID in the decisions file
 *   reject  never imported, whatever the decisions file says
 */
final class Selector
{
    private const CONTENT_TYPES = ['post', 'page', 'attachment', 'nav_menu_item'];

    private string $cutoff;

    public function __construct(string $cutoffDate, private ?int $legacyAuthor = null)
    {
        $this->cutoff = $cutoffDate . ' 23:59:59';
    }

    /**
     * @param array<int, array<string, string|null>> $posts rows keyed by ID
     * @return array{
     *     decisions: array<int, array{status: string, reasons: list<string>}>,
     *     first_suspicious_id: int|null,
     *     legacy_author: int|null
     * }
     */
    public function select(array $posts): array
    {
        $firstSuspicious = $this->firstSuspiciousId($posts);
        $author = $this->legacyAuthor ?? $this->mostFrequentAuthor($posts, $firstSuspicious);
        $decisions = [];

        foreach ($posts as $id => $post) {
            $decisions[$id] = $this->decide($id, $post, $firstSuspicious, $author);
        }

        return ['decisions' => $decisions, 'first_suspicious_id' => $firstSuspicious, 'legacy_author' => $author];
    }

    /**
     * IDs are handed out by AUTO_INCREMENT. A date is easy to fake, but a back-dated
     * row still has a higher ID than the first row created after the cutoff.
     *
     * @param array<int, array<string, string|null>> $posts
     */
    private function firstSuspiciousId(array $posts): ?int
    {
        $ids = [];
        foreach ($posts as $id => $post) {
            if ((string) $post['post_date'] > $this->cutoff) {
                $ids[] = $id;
            }
        }

        return $ids === [] ? null : min($ids);
    }

    /** @param array<int, array<string, string|null>> $posts */
    private function mostFrequentAuthor(array $posts, ?int $firstSuspicious): ?int
    {
        $count = [];
        foreach ($posts as $id => $post) {
            if ($post['post_type'] === 'post' && $post['post_status'] === 'publish' && ($firstSuspicious === null || $id < $firstSuspicious)) {
                $author = (int) $post['post_author'];
                $count[$author] = ($count[$author] ?? 0) + 1;
            }
        }
        arsort($count);

        return array_key_first($count);
    }

    /**
     * @param array<string, string|null> $post
     * @return array{status: string, reasons: list<string>}
     */
    private function decide(int $id, array $post, ?int $firstSuspicious, ?int $author): array
    {
        $type = (string) $post['post_type'];
        $status = (string) $post['post_status'];

        if (!in_array($type, self::CONTENT_TYPES, true)) {
            return ['status' => 'reject', 'reasons' => ["post type \"$type\" is not on the allowlist"]];
        }
        if (!in_array($status, $type === 'attachment' ? ['inherit', 'publish'] : ['publish', 'draft', 'private'], true)) {
            return ['status' => 'reject', 'reasons' => ["status \"$status\" is not on the allowlist"]];
        }

        $reasons = [];
        foreach (['post_date', 'post_modified'] as $field) {
            $date = (string) $post[$field];
            if (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $date) !== 1 || str_starts_with($date, '0000')) {
                $reasons[] = "$field is not a valid date";
            } elseif ($date > $this->cutoff) {
                $reasons[] = "$field $date is later than the last known legitimate change";
            }
        }
        if ($firstSuspicious !== null && $id >= $firstSuspicious) {
            $reasons[] = "ID is not lower than $firstSuspicious, the first record created after the cutoff (possible back-dating)";
        }
        if ($author !== null && (int) $post['post_author'] !== $author) {
            $reasons[] = 'author ' . (int) $post['post_author'] . " is not the original author $author";
        }
        if ($type === 'page') {
            $reasons[] = 'pages require explicit approval';
        }
        if ($status === 'draft' || $status === 'private') {
            $reasons[] = "status \"$status\" requires explicit approval";
        }

        return ['status' => $reasons === [] ? 'accept' : 'review', 'reasons' => $reasons];
    }
}
