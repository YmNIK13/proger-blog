<?php

declare(strict_types=1);

namespace ProgerBlog\Recovery;

use RuntimeException;
use WP_Error;
use WP_Post;
use WP_Term;

/**
 * Writes approved records into the clean database through the WordPress API.
 *
 * Every created object remembers its old ID in "_proger_legacy_id". A second run
 * finds it and skips the object, so nothing is duplicated and manual edits made
 * after the import are not overwritten (unless --update is given).
 */
final class Importer
{
    private const LEGACY_ID = '_proger_legacy_id';

    /** @var array<int, int> legacy post/attachment ID => new ID */
    public array $postMap = [];

    /** @var array<int, int> legacy term ID => new ID */
    public array $termMap = [];

    /** @var array<string, int> */
    public array $stats = [];

    /** @var list<string> */
    public array $errors = [];

    public function __construct(
        private int $author,
        private string $uploadsSource,
        private string $sourceHome,
        private bool $update,
        private ImageProcessor $images,
        private ContentInspector $inspector,
    ) {}

    public static function prepareEnvironment(): void
    {
        // No pingbacks, no enclosure lookups while importing.
        defined('WP_IMPORTING') || define('WP_IMPORTING', true);

        // Content was sanitized by ContentInspector. The default filters would run
        // again for "no user" and strip PHP samples out of code blocks.
        kses_remove_filters();

        // Old uploads keep their URL: do not rename large originals to "-scaled".
        add_filter('big_image_size_threshold', '__return_false');
    }

    /** @param array{term_id: int, taxonomy: string, name: string, slug: string, description: string, parent: int} $term */
    public function importTerm(array $term, int $legacyId): void
    {
        $existing = $this->findTerm($legacyId, $term['taxonomy']) ?? get_term_by('slug', $term['slug'], $term['taxonomy']);
        if ($existing instanceof WP_Term) {
            $this->termMap[$legacyId] = $existing->term_id;
            update_term_meta($existing->term_id, self::LEGACY_ID, $legacyId);
            $this->count('terms_existing');

            return;
        }

        $result = wp_insert_term(wp_slash($term['name']), $term['taxonomy'], [
            'slug' => $term['slug'],
            'description' => wp_slash($term['description']),
            'parent' => $this->termMap[$term['parent']] ?? 0,
        ]);
        if ($result instanceof WP_Error) {
            $this->errors[] = "term $legacyId ({$term['slug']}): " . $result->get_error_message();

            return;
        }

        $this->termMap[$legacyId] = (int) $result['term_id'];
        update_term_meta((int) $result['term_id'], self::LEGACY_ID, $legacyId);
        $this->count('terms_created');
    }

    /**
     * @param array<string, string|null> $row
     * @param list<string> $derived validated resized copies, relative to uploads
     */
    public function importAttachment(int $legacyId, array $row, string $file, array $derived, string $alt): void
    {
        $existing = $this->findPost($legacyId);
        if ($existing !== null) {
            $this->postMap[$legacyId] = $existing;
            $this->count('attachments_existing');

            return;
        }

        $uploads = wp_get_upload_dir();
        $target = $uploads['basedir'] . '/' . $file;
        if (file_exists($target)) {
            $this->errors[] = "attachment $legacyId: $file already exists in the new installation";

            return;
        }

        try {
            wp_mkdir_p(dirname($target));
            $this->images->reencode($this->uploadsSource . '/' . $file, $target);

            $id = $this->insert($legacyId, [
                'post_type' => 'attachment',
                'post_status' => 'inherit',
                'post_mime_type' => (string) wp_check_filetype($file)['type'],
                'guid' => $uploads['baseurl'] . '/' . $file,
                'post_content' => wp_kses_post((string) $row['post_content']),
            ], $row);
        } catch (RuntimeException $e) {
            is_file($target) && unlink($target);
            $this->errors[] = "attachment $legacyId ($file): " . $e->getMessage();

            return;
        }

        update_attached_file($id, $target);
        if ($alt !== '') {
            update_post_meta($id, '_wp_attachment_image_alt', wp_slash($alt));
        }

        require_once ABSPATH . 'wp-admin/includes/image.php';
        wp_update_attachment_metadata($id, wp_generate_attachment_metadata($id, $target));

        // Sizes registered by an earlier theme are still linked from articles.
        foreach ($derived as $copy) {
            $copyTarget = $uploads['basedir'] . '/' . $copy;
            if (!file_exists($copyTarget)) {
                try {
                    $this->images->reencode($this->uploadsSource . '/' . $copy, $copyTarget);
                    $this->count('legacy_sizes_copied');
                } catch (RuntimeException $e) {
                    $this->errors[] = "$copy: " . $e->getMessage();
                }
            }
        }

        $this->postMap[$legacyId] = $id;
        $this->count('attachments_created');
    }

    /**
     * @param array<string, string|null> $row
     * @param array<string, string> $meta allowlisted meta
     * @param array<string, list<int>> $terms taxonomy => legacy term IDs
     */
    public function importPost(int $legacyId, array $row, string $content, array $meta, array $terms): void
    {
        $existing = $this->findPost($legacyId);
        if ($existing !== null && !$this->update) {
            $this->postMap[$legacyId] = $existing;
            $this->count('posts_existing');

            return;
        }

        $slug = (string) $row['post_name'];
        $type = (string) $row['post_type'];
        if ($existing === null && $slug !== '' && get_page_by_path($slug, OBJECT, $type) instanceof WP_Post) {
            $this->errors[] = "$type $legacyId: slug \"$slug\" is already used in the new installation";

            return;
        }

        try {
            $id = $this->insert($legacyId, [
                'ID' => $existing ?? 0,
                'post_type' => $type,
                'post_status' => (string) $row['post_status'],
                'post_content' => $this->remapContent($content),
                'post_excerpt' => wp_kses_post((string) $row['post_excerpt']),
            ], $row);
        } catch (RuntimeException $e) {
            $this->errors[] = "$type $legacyId: " . $e->getMessage();

            return;
        }

        $this->postMap[$legacyId] = $id;

        foreach ($terms as $taxonomy => $legacyTerms) {
            $ids = array_values(array_filter(array_map(fn(int $term): int => $this->termMap[$term] ?? 0, $legacyTerms)));
            wp_set_object_terms($id, $ids, $taxonomy);
        }

        $thumbnail = $this->postMap[(int) ($meta['_thumbnail_id'] ?? 0)] ?? null;
        if ($thumbnail !== null) {
            set_post_thumbnail($id, $thumbnail);
        }
        foreach (['_yoast_wpseo_title', '_yoast_wpseo_metadesc', '_yoast_wpseo_focuskw'] as $key) {
            $value = sanitize_text_field($meta[$key] ?? '');
            if ($value !== '') {
                update_post_meta($id, $key, wp_slash($value));
            }
        }
        $primary = $this->termMap[(int) ($meta['_yoast_wpseo_primary_category'] ?? 0)] ?? null;
        if ($primary !== null) {
            update_post_meta($id, '_yoast_wpseo_primary_category', $primary);
        }

        if ($slug !== '' && get_post_field('post_name', $id) !== $slug) {
            $this->errors[] = "$type $legacyId: slug changed from \"$slug\" to \"" . get_post_field('post_name', $id) . '"';
        }
        $this->count($existing === null ? 'posts_created' : 'posts_updated');
    }

    /** @param array<int, array<string, string|null>> $rows legacy ID => row, for post_parent */
    public function linkParents(array $rows): void
    {
        global $wpdb;

        foreach ($rows as $legacyId => $row) {
            $id = $this->postMap[$legacyId] ?? null;
            $parent = $this->postMap[(int) $row['post_parent']] ?? 0;
            if ($id !== null && $parent !== 0 && (int) get_post_field('post_parent', $id) !== $parent) {
                // A direct update keeps the original modification date.
                $wpdb->update($wpdb->posts, ['post_parent' => $parent], ['ID' => $id], ['%d'], ['%d']);
                clean_post_cache($id);
            }
        }
    }

    /**
     * @param list<array{id: int, title: string, type: string, object: string, object_id: int, url: string, parent: int, order: int}> $items
     */
    public function importMenu(string $name, array $items): void
    {
        if (wp_get_nav_menu_object($name) !== false) {
            $this->count('menus_existing');

            return;
        }

        $menu = wp_create_nav_menu(wp_slash($name));
        if ($menu instanceof WP_Error) {
            $this->errors[] = "menu $name: " . $menu->get_error_message();

            return;
        }

        $map = [];
        foreach ($items as $item) {
            $objectId = match ($item['type']) {
                'post_type' => $this->postMap[$item['object_id']] ?? 0,
                'taxonomy' => $this->termMap[$item['object_id']] ?? 0,
                default => 0,
            };
            if ($item['type'] !== 'custom' && $objectId === 0) {
                $this->errors[] = "menu $name: item \"{$item['title']}\" points to an object that was not imported";
                continue;
            }

            $result = wp_update_nav_menu_item($menu, 0, wp_slash([
                'menu-item-title' => $item['title'],
                'menu-item-type' => $item['type'],
                'menu-item-object' => $item['object'],
                'menu-item-object-id' => $objectId,
                'menu-item-url' => $item['type'] === 'custom' ? $this->rewriteHome($item['url']) : '',
                'menu-item-parent-id' => $map[$item['parent']] ?? 0,
                'menu-item-position' => $item['order'],
                'menu-item-status' => 'publish',
            ]));
            if ($result instanceof WP_Error) {
                $this->errors[] = "menu $name: " . $result->get_error_message();
                continue;
            }
            $map[$item['id']] = $result;
        }
        $this->count('menus_created');
    }

    /**
     * @param array<string, mixed> $fields
     * @param array<string, string|null> $row
     */
    private function insert(int $legacyId, array $fields, array $row): int
    {
        $keepModified = static function (array $data) use ($row): array {
            $data['post_modified'] = $row['post_modified'];
            $data['post_modified_gmt'] = $row['post_modified_gmt'];

            return $data;
        };
        $priority = PHP_INT_MAX;
        $hooks = ['wp_insert_post_data', 'wp_insert_attachment_data'];
        foreach ($hooks as $hook) {
            add_filter($hook, $keepModified, $priority);
        }

        try {
            $id = wp_insert_post(wp_slash($fields + [
                'import_id' => $legacyId,
                'post_author' => $this->author,
                'post_title' => $this->inspector->plainText((string) $row['post_title']),
                'post_name' => (string) $row['post_name'],
                'post_date' => $row['post_date'],
                'post_date_gmt' => $row['post_date_gmt'],
                'edit_date' => true,
                'comment_status' => 'closed',
                'ping_status' => 'closed',
                'meta_input' => [self::LEGACY_ID => $legacyId],
            ]), true);
        } finally {
            foreach ($hooks as $hook) {
                remove_filter($hook, $keepModified, $priority);
            }
        }

        if ($id instanceof WP_Error) {
            throw new RuntimeException($id->get_error_message());
        }

        return $id;
    }

    /** IDs normally stay the same (import_id); this covers the ones already taken. */
    private function remapContent(string $content): string
    {
        $moved = array_filter($this->postMap, static fn(int $new, int $old): bool => $new !== $old, ARRAY_FILTER_USE_BOTH);

        if ($moved !== []) {
            $content = (string) preg_replace_callback(
                '/(\bwp-image-|\bdata-id="|[?&](?:p|page_id|attachment_id)=)(\d+)\b/',
                static fn(array $m): string => $m[1] . ($moved[(int) $m[2]] ?? $m[2]),
                $content,
            );
            $blocks = parse_blocks($content);
            $content = serialize_blocks(array_map(fn(array $block): array => $this->remapBlock($block, $moved), $blocks));
        }

        return $this->rewriteHome($content);
    }

    /**
     * @param array<string, mixed> $block
     * @param array<int, int> $moved
     * @return array<string, mixed>
     */
    private function remapBlock(array $block, array $moved): array
    {
        foreach (['id', 'mediaId', 'ref'] as $key) {
            $old = $block['attrs'][$key] ?? null;
            if (is_int($old) && isset($moved[$old]) && str_starts_with((string) $block['blockName'], 'core/')) {
                $block['attrs'][$key] = $moved[$old];
            }
        }
        if (is_array($block['attrs']['ids'] ?? null)) {
            $block['attrs']['ids'] = array_map(static fn(mixed $id): mixed => is_int($id) ? ($moved[$id] ?? $id) : $id, $block['attrs']['ids']);
        }
        $block['innerBlocks'] = array_map(fn(array $inner): array => $this->remapBlock($inner, $moved), $block['innerBlocks']);

        return $block;
    }

    private function rewriteHome(string $value): string
    {
        $home = untrailingslashit(home_url());
        if ($this->sourceHome === '' || $this->sourceHome === $home) {
            return $value;
        }
        $host = preg_quote((string) preg_replace('#^https?://#', '', $this->sourceHome), '#');

        return (string) preg_replace('#https?://' . $host . '(?=[/"\'\s?\#<]|$)#i', $home, $value);
    }

    private function findPost(int $legacyId): ?int
    {
        $ids = get_posts([
            'post_type' => 'any', 'post_status' => ['any', 'inherit'], 'fields' => 'ids', 'numberposts' => 1,
            'meta_key' => self::LEGACY_ID, 'meta_value' => (string) $legacyId, 'suppress_filters' => true,
        ]);

        return $ids === [] ? null : (int) $ids[0];
    }

    private function findTerm(int $legacyId, string $taxonomy): ?WP_Term
    {
        $terms = get_terms([
            'taxonomy' => $taxonomy, 'hide_empty' => false, 'number' => 1,
            'meta_key' => self::LEGACY_ID, 'meta_value' => (string) $legacyId,
        ]);

        return is_array($terms) && $terms !== [] ? $terms[0] : null;
    }

    private function count(string $key): void
    {
        $this->stats[$key] = ($this->stats[$key] ?? 0) + 1;
    }
}
