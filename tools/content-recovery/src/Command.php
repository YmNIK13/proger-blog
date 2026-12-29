<?php

declare(strict_types=1);

namespace ProgerBlog\Recovery;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use WP_CLI;

/**
 * Controlled recovery of articles, taxonomies, media and menus from a compromised backup.
 */
final class Command
{
    private const META_KEYS = [
        '_thumbnail_id', '_wp_attached_file', '_wp_attachment_image_alt',
        '_yoast_wpseo_title', '_yoast_wpseo_metadesc', '_yoast_wpseo_focuskw', '_yoast_wpseo_primary_category',
        '_menu_item_type', '_menu_item_object', '_menu_item_object_id', '_menu_item_url', '_menu_item_menu_item_parent',
    ];

    private const TAXONOMIES = ['category', 'post_tag'];

    /** @var array<int, array<string, string|null>> */
    private array $posts = [];

    /** @var array<int, array<string, string>> */
    private array $meta = [];

    /** @var array<int, array{term_id: int, taxonomy: string, name: string, slug: string, description: string, parent: int}> by term_taxonomy_id */
    private array $taxonomies = [];

    /** @var array<int, list<int>> post ID => term_taxonomy_ids */
    private array $relations = [];

    private int $ignoredMeta = 0;

    /**
     * Analyses a backup and, only with --apply, imports the approved records.
     *
     * ## OPTIONS
     *
     * --dump=<file>
     * : SQL dump (.sql or .sql.gz). Parsed as text, never executed.
     *
     * --uploads=<dir>
     * : Copy of the old uploads directory (mount it read-only).
     *
     * --report=<dir>
     * : Writable directory for report.md, report.json and decisions.candidate.json.
     *
     * [--decisions=<file>]
     * : Reviewed decisions file. Required with --apply.
     *
     * [--author=<login>]
     * : Existing user that becomes the author. Required with --apply.
     *
     * [--cutoff=<date>]
     * : Date of the last known legitimate change.
     * ---
     * default: 2026-05-10
     * ---
     *
     * [--legacy-author=<id>]
     * : Original author ID in the backup. Default: the most frequent author.
     *
     * [--source-home=<url>]
     * : WP_HOME of the old site, used to recognise and rewrite internal links.
     * ---
     * default: https://proger.click
     * ---
     *
     * [--source-prefix=<prefix>]
     * : Table prefix in the dump.
     * ---
     * default: wp_
     * ---
     *
     * [--update]
     * : Overwrite articles imported by an earlier run.
     *
     * [--apply]
     * : Write to the database. Without it nothing is changed (dry run).
     *
     * @param list<string> $args
     * @param array<string, string|bool> $options
     */
    public function run(array $args, array $options): void
    {
        $apply = isset($options['apply']);
        $uploads = rtrim((string) realpath((string) $options['uploads']), '/');
        $report = rtrim((string) $options['report'], '/');
        $cutoff = (string) $options['cutoff'];
        $sourceHome = untrailingslashit((string) $options['source-home']);

        if ($uploads === '' || !is_dir($uploads)) {
            WP_CLI::error('--uploads is not a directory');
        }
        if (!is_dir($report) || !is_writable($report)) {
            WP_CLI::error('--report is not a writable directory');
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $cutoff) !== 1) {
            WP_CLI::error('--cutoff must look like 2026-05-10');
        }

        $decisions = $this->readDecisions($options['decisions'] ?? null);
        if ($apply && $decisions === null) {
            WP_CLI::error('--apply requires --decisions: run without --apply, review decisions.candidate.json, save it under another name');
        }
        $author = isset($options['author']) ? get_user_by('login', (string) $options['author']) : false;
        if ($apply && $author === false) {
            WP_CLI::error('--apply requires --author=<login> of an existing user');
        }

        try {
            $reader = DumpReader::fromFile((string) $options['dump']);
            $this->load($reader, (string) $options['source-prefix']);
        } catch (RuntimeException $e) {
            WP_CLI::error($e->getMessage());
        }
        if ($this->posts === []) {
            WP_CLI::error('No posts found. Check --source-prefix.');
        }

        $selection = (new Selector($cutoff, isset($options['legacy-author']) ? (int) $options['legacy-author'] : null))->select($this->posts);
        $inspector = new ContentInspector();
        $images = new ImageProcessor();

        $result = $this->plan($selection['decisions'], $inspector, $images, $uploads, $sourceHome);
        $result['summary'] = $this->summary($result) + [
            'cutoff' => $cutoff,
            'first_suspicious_id' => $selection['first_suspicious_id'],
            'legacy_author' => $selection['legacy_author'],
            'ignored_postmeta_rows' => $this->ignoredMeta,
            'ignored_tables' => $reader->ignoredTables,
            'ignored_sql_objects' => array_filter($reader->ignoredObjects),
        ];

        if ($apply) {
            $result['import'] = $this->apply($result, (array) $decisions, $inspector, $images, $uploads, $sourceHome, $author->ID, isset($options['update']));
        }

        $this->writeReport($report, $result, $apply);
        foreach ($result['summary'] as $key => $value) {
            WP_CLI::log(sprintf('%-26s %s', $key, is_scalar($value) || $value === null ? var_export($value, true) : wp_json_encode($value)));
        }

        if (!$apply) {
            WP_CLI::success("Dry run, nothing was changed. Review $report/report.md and $report/decisions.candidate.json");

            return;
        }
        WP_CLI::log('import: ' . wp_json_encode($result['import']['stats']));
        foreach ($result['import']['errors'] as $error) {
            WP_CLI::warning($error);
        }
        $result['import']['errors'] === []
            ? WP_CLI::success('Import finished')
            : WP_CLI::error('Import finished with errors, see the warnings above');
    }

    private function load(DumpReader $reader, string $prefix): void
    {
        $terms = [];
        $tables = array_map(static fn(string $t): string => $prefix . $t, ['posts', 'postmeta', 'terms', 'term_taxonomy', 'term_relationships']);

        $reader->read($tables, function (string $table, array $row) use ($prefix, &$terms): void {
            switch (substr($table, strlen($prefix))) {
                case 'posts':
                    $this->posts[(int) $row['ID']] = $row;
                    break;
                case 'postmeta':
                    if (in_array($row['meta_key'], self::META_KEYS, true)) {
                        $this->meta[(int) $row['post_id']][(string) $row['meta_key']] = (string) $row['meta_value'];
                    } else {
                        $this->ignoredMeta++;
                    }
                    break;
                case 'terms':
                    $terms[(int) $row['term_id']] = $row;
                    break;
                case 'term_taxonomy':
                    $this->taxonomies[(int) $row['term_taxonomy_id']] = [
                        'term_id' => (int) $row['term_id'],
                        'taxonomy' => (string) $row['taxonomy'],
                        'name' => '',
                        'slug' => '',
                        'description' => (string) $row['description'],
                        'parent' => (int) $row['parent'],
                    ];
                    break;
                case 'term_relationships':
                    $this->relations[(int) $row['object_id']][] = (int) $row['term_taxonomy_id'];
                    break;
            }
        });

        ksort($this->posts);
        foreach ($this->taxonomies as $id => $taxonomy) {
            $this->taxonomies[$id]['name'] = (string) ($terms[$taxonomy['term_id']]['name'] ?? '');
            $this->taxonomies[$id]['slug'] = (string) ($terms[$taxonomy['term_id']]['slug'] ?? '');
        }
    }

    /**
     * @param array<int, array{status: string, reasons: list<string>}> $decisions
     * @return array<string, mixed>
     */
    private function plan(array $decisions, ContentInspector $inspector, ImageProcessor $images, string $uploads, string $sourceHome): array
    {
        $records = [];
        $content = [];
        $claimed = [];

        foreach ($this->posts as $id => $post) {
            ['status' => $status, 'reasons' => $reasons] = $decisions[$id];
            $type = (string) $post['post_type'];
            $record = [
                'id' => $id,
                'type' => $type,
                'slug' => sanitize_text_field((string) $post['post_name']),
                'title' => mb_substr($inspector->plainText((string) $post['post_title']), 0, 120),
                'date' => (string) $post['post_date'],
                'modified' => (string) $post['post_modified'],
                'post_status' => (string) $post['post_status'],
                'status' => $status,
                'reasons' => $reasons,
            ];

            if ($status !== 'reject' && in_array($type, ['post', 'page'], true)) {
                $inspection = $inspector->inspect((string) $post['post_content']);
                $content[$id] = $inspection['content'];
                $record['notes'] = $inspection['notes'];
                $record['external_hosts'] = $inspection['hosts'];
                if ($inspection['blocking'] !== []) {
                    $record['status'] = 'review';
                    $record['content_findings'] = $inspection['blocking'];
                }
                if ($record['slug'] !== '' && preg_match('/^[a-z0-9%_-]+$/i', $record['slug']) !== 1) {
                    $record['status'] = 'reject';
                    $record['reasons'][] = 'invalid slug';
                }
            }

            if ($type === 'attachment') {
                $file = $this->meta[$id]['_wp_attached_file'] ?? '';
                $record['file'] = $file;
                $problem = $this->attachmentProblem($file, $uploads, $images);
                if ($problem !== null) {
                    $record['status'] = 'reject';
                    $record['reasons'][] = $problem;
                }
                if ($status !== 'reject' && $problem === null) {
                    $claimed[$file] = $id;
                }
            }

            $records[$id] = $record;
        }

        [$derived, $files] = $this->classifyFiles($uploads, $claimed, $images);

        return [
            'records' => $records,
            'files' => $files,
            'derived' => $derived,
            'content' => $content,
            'menus' => $this->menus($decisions, $sourceHome, $inspector),
        ];
    }

    private function attachmentProblem(string $file, string $uploads, ImageProcessor $images): ?string
    {
        if (preg_match('#^(?:\d{4}/\d{2}/)?[^/\\\\\x00-\x1f]+$#u', $file) !== 1 || str_contains($file, '..')) {
            return 'unexpected file path';
        }
        $path = realpath("$uploads/$file");
        if ($path === false) {
            return 'file is missing in uploads';
        }
        if ($path !== "$uploads/$file") {
            return 'path leaves the uploads directory';
        }

        return $images->reject($path);
    }

    /**
     * Matches resized copies to their originals. Everything unclaimed is rejected.
     *
     * @param array<string, int> $claimed file => attachment ID
     * @return array{array<int, list<string>>, array<string, array{status: string, reason: string}>}
     */
    private function classifyFiles(string $uploads, array $claimed, ImageProcessor $images): array
    {
        $bases = [];
        foreach ($claimed as $file => $id) {
            $base = (string) preg_replace('/\.[^.\/]+$/', '', $file);
            $bases[$base] = $id;
            $bases[(string) preg_replace('/-scaled$/', '', $base)] = $id;
        }

        $derived = [];
        $files = [];
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($uploads, FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $entry) {
            $path = $entry->getPathname();
            $file = substr($path, strlen($uploads) + 1);

            if (isset($claimed[$file])) {
                $files[$file] = ['status' => 'accept', 'reason' => 'original of attachment ' . $claimed[$file]];
                continue;
            }

            $base = preg_match('/^(.+)-\d{1,5}x\d{1,5}\.[a-z]+$/i', $file, $m) === 1 ? $m[1] : null;
            $problem = $images->reject($path);
            if ($problem !== null) {
                $files[$file] = ['status' => 'reject', 'reason' => $problem];
            } elseif ($base !== null && isset($bases[$base])) {
                $files[$file] = ['status' => 'accept', 'reason' => 'resized copy of attachment ' . $bases[$base]];
                $derived[$bases[$base]][] = $file;
            } else {
                $files[$file] = ['status' => 'reject', 'reason' => 'does not belong to an accepted attachment'];
            }
        }
        ksort($files);

        return [$derived, $files];
    }

    /**
     * @param array<int, array{status: string, reasons: list<string>}> $decisions
     * @return array<string, array{status: string, reasons: list<string>, items: list<array<string, mixed>>}>
     */
    private function menus(array $decisions, string $sourceHome, ContentInspector $inspector): array
    {
        $menus = [];
        foreach ($this->posts as $id => $post) {
            if ($post['post_type'] !== 'nav_menu_item') {
                continue;
            }
            foreach ($this->relations[$id] ?? [] as $termTaxonomy) {
                $term = $this->taxonomies[$termTaxonomy] ?? null;
                if ($term === null || $term['taxonomy'] !== 'nav_menu') {
                    continue;
                }
                $name = $inspector->plainText($term['name']);
                $meta = $this->meta[$id] ?? [];
                $url = esc_url_raw($meta['_menu_item_url'] ?? '', ['http', 'https']);
                $menus[$name] ??= ['status' => 'review', 'reasons' => [], 'items' => []];

                $problem = match (true) {
                    $decisions[$id]['status'] !== 'accept' => implode('; ', $decisions[$id]['reasons']),
                    !in_array($meta['_menu_item_type'] ?? '', ['post_type', 'taxonomy', 'custom'], true) => 'unknown item type',
                    ($meta['_menu_item_type'] ?? '') === 'custom' && !$this->isInternal($url, $sourceHome) => "external link $url",
                    default => null,
                };
                if ($problem !== null) {
                    $menus[$name]['reasons'][] = "item $id dropped: $problem";
                    continue;
                }

                $menus[$name]['items'][] = [
                    'id' => $id,
                    'title' => $inspector->plainText((string) $post['post_title']),
                    'type' => $meta['_menu_item_type'],
                    'object' => sanitize_key($meta['_menu_item_object'] ?? ''),
                    'object_id' => (int) ($meta['_menu_item_object_id'] ?? 0),
                    'url' => $url,
                    'parent' => (int) ($meta['_menu_item_menu_item_parent'] ?? 0),
                    'order' => (int) $post['menu_order'],
                ];
            }
        }
        foreach ($menus as &$menu) {
            usort($menu['items'], static fn(array $a, array $b): int => $a['order'] <=> $b['order']);
        }

        return $menus;
    }

    private function isInternal(string $url, string $sourceHome): bool
    {
        return preg_match('#^/(?!/)#', $url) === 1 || $url === '#' || $url === $sourceHome || str_starts_with($url, $sourceHome . '/');
    }

    /** @return array<string, mixed>|null */
    private function readDecisions(string|bool|null $file): ?array
    {
        if (!is_string($file)) {
            return null;
        }
        $data = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        if (!is_array($data) || !isset($data['approved_posts'], $data['approved_attachments'])) {
            WP_CLI::error("$file is not a valid decisions file");
        }
        if (($data['reviewed_by'] ?? '') === '') {
            WP_CLI::error('Fill in "reviewed_by" in the decisions file after reviewing it');
        }

        return $data;
    }

    /**
     * @param array<string, mixed> $plan
     * @param array<string, mixed> $decisions
     * @return array{stats: array<string, int>, errors: list<string>, post_map: array<int, int>, term_map: array<int, int>}
     */
    private function apply(array $plan, array $decisions, ContentInspector $inspector, ImageProcessor $images, string $uploads, string $sourceHome, int $author, bool $update): array
    {
        Importer::prepareEnvironment();
        $importer = new Importer($author, $uploads, $sourceHome, $update, $images, $inspector);

        $approved = function (string $key, array $types) use ($plan, $decisions, $importer): array {
            $ids = [];
            foreach (array_unique(array_map('intval', (array) $decisions[$key])) as $id) {
                $record = $plan['records'][$id] ?? null;
                if ($record === null || !in_array($record['type'], $types, true) || $record['status'] === 'reject') {
                    $importer->errors[] = "$key: $id cannot be imported (" . implode('; ', $record['reasons'] ?? ['not in the dump']) . ')';
                } elseif (isset($record['content_findings']) && !in_array($id, array_map('intval', (array) ($decisions['accept_sanitized'] ?? [])), true)) {
                    $importer->errors[] = "$key: $id has content findings, list it in \"accept_sanitized\" to import the sanitized version";
                } else {
                    $ids[] = $id;
                }
            }
            sort($ids);

            return $ids;
        };
        $posts = $approved('approved_posts', ['post', 'page']);
        $attachments = $approved('approved_attachments', ['attachment']);

        foreach ($this->termsFor($posts) as $legacyId => $term) {
            $term['name'] = $inspector->plainText($term['name']);
            $term['slug'] = sanitize_title($term['slug']);
            $term['description'] = wp_kses_post($term['description']);
            $importer->importTerm($term, $legacyId);
        }
        foreach ($attachments as $id) {
            $importer->importAttachment(
                $id,
                $this->posts[$id],
                $this->meta[$id]['_wp_attached_file'],
                $plan['derived'][$id] ?? [],
                sanitize_text_field($this->meta[$id]['_wp_attachment_image_alt'] ?? ''),
            );
        }
        foreach ($posts as $id) {
            $terms = array_fill_keys(self::TAXONOMIES, []);
            foreach ($this->relations[$id] ?? [] as $termTaxonomy) {
                $term = $this->taxonomies[$termTaxonomy] ?? null;
                if ($term !== null && isset($terms[$term['taxonomy']])) {
                    $terms[$term['taxonomy']][] = $term['term_id'];
                }
            }
            $importer->importPost($id, $this->posts[$id], $plan['content'][$id], $this->meta[$id] ?? [], $terms);
        }
        $importer->linkParents(array_intersect_key($this->posts, $importer->postMap));

        foreach ((array) ($decisions['approved_menus'] ?? []) as $name) {
            isset($plan['menus'][$name])
                ? $importer->importMenu((string) $name, $plan['menus'][$name]['items'])
                : $importer->errors[] = "menu \"$name\" is not in the dump";
        }

        return ['stats' => $importer->stats, 'errors' => $importer->errors, 'post_map' => $importer->postMap, 'term_map' => $importer->termMap];
    }

    /**
     * Terms used by the given posts plus their ancestors, parents first.
     *
     * @param list<int> $posts
     * @return array<int, array{term_id: int, taxonomy: string, name: string, slug: string, description: string, parent: int}>
     */
    private function termsFor(array $posts): array
    {
        $byTerm = [];
        foreach ($this->taxonomies as $term) {
            if (in_array($term['taxonomy'], self::TAXONOMIES, true)) {
                $byTerm[$term['term_id']] = $term;
            }
        }

        $ordered = [];
        $add = static function (int $id, int $depth) use (&$add, &$ordered, $byTerm): void {
            if (!isset($byTerm[$id]) || isset($ordered[$id]) || $depth > 10) {
                return;
            }
            $add($byTerm[$id]['parent'], $depth + 1);
            $ordered[$id] = $byTerm[$id];
        };
        foreach ($posts as $post) {
            foreach ($this->relations[$post] ?? [] as $termTaxonomy) {
                $add($this->taxonomies[$termTaxonomy]['term_id'] ?? 0, 0);
            }
        }

        return $ordered;
    }

    /**
     * @param array<string, mixed> $plan
     * @return array<string, mixed>
     */
    private function summary(array $plan): array
    {
        $summary = [];
        foreach ($plan['records'] as $record) {
            $key = $record['type'] . ':' . $record['status'];
            $summary[$key] = ($summary[$key] ?? 0) + 1;
        }
        ksort($summary);
        foreach ($plan['files'] as $file) {
            $key = 'file:' . $file['status'];
            $summary[$key] = ($summary[$key] ?? 0) + 1;
        }

        return $summary;
    }

    /** @param array<string, mixed> $result */
    private function writeReport(string $dir, array $result, bool $apply): void
    {
        $ids = static fn(array $types): array => array_values(array_map(
            static fn(array $r): int => $r['id'],
            array_filter($result['records'], static fn(array $r): bool => $r['status'] === 'accept' && in_array($r['type'], $types, true)),
        ));

        if (!$apply) {
            $this->write("$dir/decisions.candidate.json", [
                'reviewed_by' => '',
                'approved_posts' => $ids(['post', 'page']),
                'approved_attachments' => $ids(['attachment']),
                'accept_sanitized' => [],
                'approved_menus' => [],
            ]);
        }

        // Article markup next to its sanitized version, for diff.
        foreach ($result['content'] as $id => $clean) {
            if ($clean !== $this->posts[$id]['post_content']) {
                wp_mkdir_p("$dir/changed");
                file_put_contents("$dir/changed/$id.before.txt", (string) $this->posts[$id]['post_content']);
                file_put_contents("$dir/changed/$id.after.txt", $clean);
            }
        }
        unset($result['content']);
        $this->write("$dir/report" . ($apply ? '.import' : '') . '.json', $result);

        $md = ['# Content recovery report', '', 'Mode: ' . ($apply ? 'import' : 'dry run') . ', ' . gmdate('Y-m-d H:i') . ' UTC', '', '## Summary', ''];
        foreach ($result['summary'] as $key => $value) {
            $md[] = "- $key: " . (is_scalar($value) || $value === null ? var_export($value, true) : wp_json_encode($value));
        }
        foreach (['review' => 'Needs review', 'accept' => 'Accepted', 'reject' => 'Rejected'] as $status => $title) {
            array_push($md, '', "## $title: records", '', '| ID | Type | Date | Slug | Title | Reasons and findings |', '|---|---|---|---|---|---|');
            foreach ($result['records'] as $r) {
                if ($r['status'] === $status) {
                    $details = array_merge($r['reasons'], $r['content_findings'] ?? [], $r['notes'] ?? [], array_map(static fn(string $h): string => "link: $h", $r['external_hosts'] ?? []));
                    $md[] = '| ' . implode(' | ', array_map($this->cell(...), [$r['id'], $r['type'], $r['date'], $r['slug'], $r['title'], implode('; ', $details)])) . ' |';
                }
            }
        }
        array_push($md, '', '## Rejected: files', '', '| File | Reason |', '|---|---|');
        foreach ($result['files'] as $file => $info) {
            if ($info['status'] === 'reject') {
                $md[] = '| ' . $this->cell($file) . ' | ' . $this->cell($info['reason']) . ' |';
            }
        }
        array_push($md, '', '## Menus (always need approval)', '');
        foreach ($result['menus'] as $name => $menu) {
            $md[] = '- ' . $this->cell($name) . ': ' . $this->cell(implode(', ', array_column($menu['items'], 'title')));
            foreach ($menu['reasons'] as $reason) {
                $md[] = '  - ' . $this->cell($reason);
            }
        }
        file_put_contents("$dir/report" . ($apply ? '.import' : '') . '.md', implode("\n", $md) . "\n");
    }

    /** Report values come from a hostile database: neutralise Markdown and HTML. */
    private function cell(string|int $value): string
    {
        return str_replace(['&', '<', '>', '|', '`', '[', "\r", "\n"], ['&amp;', '&lt;', '&gt;', '&#124;', '&#96;', '&#91;', ' ', ' '], (string) $value);
    }

    /** @param array<string, mixed> $data */
    private function write(string $file, array $data): void
    {
        file_put_contents($file, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) . "\n");
    }
}
