<?php

/**
 * Builds a synthetic "compromised backup": dump.sql.gz and uploads/.
 * Usage: php make-fixture.php <empty target dir>
 *
 * Every malicious element is a harmless marker that only has the right shape.
 */

declare(strict_types=1);

$target = $argv[1] ?? exit("target directory is required\n");
@mkdir("$target/uploads/2026/01", 0o755, true);
@mkdir("$target/uploads/2026/07", 0o755, true);

const MARKER = '<?php echo "synthetic-test-marker"; ?>';

function image(string $path, int $width, int $height): void
{
    $image = imagecreatetruecolor($width, $height);
    for ($i = 0; $i < 40; $i++) {
        imagefilledellipse($image, $i * 37 % $width, $i * 53 % $height, 90, 60, (int) imagecolorallocate($image, $i * 6 % 255, 90, 200 - $i));
    }
    str_ends_with($path, '.png') ? imagepng($image, $path) : imagejpeg($image, $path, 85);
}

$jan = "$target/uploads/2026/01";
$jul = "$target/uploads/2026/07";
image("$jan/nginx-setup.jpg", 1200, 800);
image("$jan/nginx-setup-300x200.jpg", 300, 200);
image("$jan/nginx-setup-333x222.jpg", 333, 222); // size of a former theme
image("$jan/diagram.png", 500, 400);
image("$jan/infected.jpg", 200, 200);
file_put_contents("$jan/infected.jpg", MARKER, FILE_APPEND);
image("$jul/dropper.jpg", 50, 50);
file_put_contents("$jul/dropper.jpg", MARKER, FILE_APPEND);
image("$jul/unclaimed.jpg", 50, 50);
file_put_contents("$jul/shell.php", MARKER);
file_put_contents("$jul/fake.jpg", 'this is not an image');

function sql(string|int|null $value): string
{
    return match (true) {
        $value === null => 'NULL',
        is_int($value) => (string) $value,
        default => "'" . strtr($value, ['\\' => '\\\\', "'" => "\\'", '"' => '\\"', "\n" => '\\n', "\r" => '\\r', "\0" => '\\0']) . "'",
    };
}

/** @param list<list<string|int|null>> $rows */
function insert(string $table, array $rows): string
{
    return "INSERT INTO `wp_$table` VALUES " . implode(',', array_map(static fn(array $r): string => '(' . implode(',', array_map(sql(...), $r)) . ')', $rows)) . ";\n";
}

$columns = ['ID', 'post_author', 'post_date', 'post_date_gmt', 'post_content', 'post_title', 'post_excerpt', 'post_status', 'comment_status', 'ping_status',
    'post_password', 'post_name', 'to_ping', 'pinged', 'post_modified', 'post_modified_gmt', 'post_content_filtered', 'post_parent', 'guid', 'menu_order',
    'post_type', 'post_mime_type', 'comment_count'];
$posts = [];
$add = static function (int $id, array $values) use (&$posts, $columns): void {
    $values += [
        'ID' => $id, 'post_author' => 1, 'post_date' => '2026-01-15 12:00:00', 'post_status' => 'publish', 'comment_status' => 'open', 'ping_status' => 'open',
        'post_name' => "item-$id", 'post_modified' => '2026-05-10 18:30:00', 'post_parent' => 0, 'guid' => "https://proger.click/?p=$id", 'menu_order' => 0,
        'post_type' => 'post', 'comment_count' => 0,
    ];
    $values += ['post_date_gmt' => $values['post_date'], 'post_modified_gmt' => $values['post_modified']];
    $posts[] = array_map(static fn(string $c): string|int => $values[$c] ?? '', $columns);
};

$code = "<?php\n\$name = \$_GET['name'] ?? 'x';\nif (\$name === '\\\\') {\n    echo \"<script>alert('sample')</script>\";\n}\n";
$codeBlock = '<!-- wp:proger-blog/code ' . strtr((string) json_encode(['content' => $code, 'language' => 'php', 'filename' => 'index.php'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), ['--' => '\\u002d\\u002d', '<' => '\\u003c', '>' => '\\u003e', '&' => '\\u0026', '\\"' => '\\u0022']) . ' /-->';

$article = "<!-- wp:paragraph -->\n<p>Налаштування сервера: <a href=\"https://proger.click/git-basics/\">основи Git</a> та <a href=\"https://nginx.org/en/docs/\">документація</a>.</p>\n<!-- /wp:paragraph -->\n\n"
    . "<!-- wp:heading -->\n<h2 class=\"wp-block-heading\">Встановлення Nginx</h2>\n<!-- /wp:heading -->\n\n$codeBlock\n\n"
    . "<!-- wp:image {\"id\":20,\"sizeSlug\":\"medium\"} -->\n<figure class=\"wp-block-image size-medium\"><img src=\"https://proger.click/app/uploads/2026/01/nginx-setup-300x200.jpg\" alt=\"Схема\" class=\"wp-image-20\"/></figure>\n<!-- /wp:image -->\n\n"
    . "<!-- wp:code -->\n<pre class=\"wp-block-code\"><code>&lt;?php echo 'приклад'; ?&gt; &lt;script&gt;alert(1)&lt;/script&gt;</code></pre>\n<!-- /wp:code -->";

// Legitimate content.
$add(10, ['post_title' => 'Налаштування Nginx & PHP-FPM', 'post_name' => 'nashtuvannia-nginx', 'post_content' => $article, 'post_excerpt' => 'Короткий опис']);
$add(11, ['post_title' => 'Основи Git', 'post_name' => 'git-basics', 'post_date' => '2026-02-01 09:00:00',
    'post_content' => "Класичний редактор.\n\n<pre class=\"lang:bash\">git log --oneline | head -5</pre>\n\n<img class=\"wp-image-21\" src=\"https://proger.click/app/uploads/2026/01/nginx-setup-333x222.jpg\" alt=\"\" />"]);
$add(20, ['post_title' => 'nginx-setup', 'post_name' => 'nginx-setup', 'post_type' => 'attachment', 'post_status' => 'inherit', 'post_mime_type' => 'image/jpeg', 'post_parent' => 10]);
$add(21, ['post_title' => 'diagram', 'post_name' => 'diagram', 'post_type' => 'attachment', 'post_status' => 'inherit', 'post_mime_type' => 'image/png', 'post_parent' => 11]);
$add(22, ['post_title' => 'infected', 'post_name' => 'infected', 'post_type' => 'attachment', 'post_status' => 'inherit', 'post_mime_type' => 'image/jpeg']);
$add(23, ['post_title' => 'escape', 'post_name' => 'escape', 'post_type' => 'attachment', 'post_status' => 'inherit', 'post_mime_type' => 'image/jpeg']);
$add(12, ['post_title' => 'About', 'post_name' => 'about', 'post_type' => 'page', 'post_content' => "<!-- wp:paragraph -->\n<p>Про блог.</p>\n<!-- /wp:paragraph -->"]);
$add(13, ['post_title' => 'Чернетка', 'post_name' => '', 'post_status' => 'draft']);
$add(30, ['post_title' => 'DevOps', 'post_type' => 'nav_menu_item', 'menu_order' => 1]);
$add(31, ['post_title' => 'Nginx', 'post_type' => 'nav_menu_item', 'menu_order' => 2]);
$add(32, ['post_title' => 'Casino', 'post_type' => 'nav_menu_item', 'menu_order' => 3]);

// Legitimate article with injected markup but untouched dates.
$add(14, ['post_title' => 'Docker', 'post_name' => 'docker', 'post_content' => "<!-- wp:paragraph -->\n<p>Текст статті.</p>\n<!-- /wp:paragraph -->\n<script src=\"https://evil.invalid/x.js\"></script>\n<div style=\"display:none\"><a href=\"https://spam.invalid/\">casino</a></div>"]);
// Legitimate article modified during the attack.
$add(15, ['post_title' => 'Linux', 'post_name' => 'linux', 'post_content' => '<p>Текст</p>', 'post_modified' => '2026-07-24 03:00:00']);
// Records created by the attack, one of them back-dated.
$add(100, ['post_title' => 'x', 'post_type' => 'customize_changeset', 'post_status' => 'trash', 'post_date' => '2026-07-23 02:00:00', 'post_modified' => '2026-07-23 02:00:00']);
$add(101, ['post_title' => 'x', 'post_type' => 'request', 'post_date' => '2026-07-23 02:00:00', 'post_modified' => '2026-07-23 02:00:00']);
$add(102, ['post_title' => 'Spam', 'post_name' => 'spam', 'post_author' => 66, 'post_date' => '2026-08-01 02:00:00', 'post_modified' => '2026-08-01 02:00:00', 'post_content' => '<a href="https://spam.invalid/">casino</a>']);
$add(103, ['post_title' => 'Back-dated', 'post_name' => 'back-dated']);

$meta = [
    [10, '_thumbnail_id', '21'], [10, '_yoast_wpseo_metadesc', 'Опис "Nginx" для пошуку'], [10, '_yoast_wpseo_title', 'Nginx %%sep%% %%sitename%%'],
    [10, '_evil', 'O:8:"stdClass":0:{}'], [20, '_wp_attached_file', '2026/01/nginx-setup.jpg'], [20, '_wp_attachment_image_alt', 'Схема Nginx'],
    [20, '_wp_attachment_metadata', 'a:0:{}'], [21, '_wp_attached_file', '2026/01/diagram.png'], [22, '_wp_attached_file', '2026/01/infected.jpg'],
    [23, '_wp_attached_file', '../../../config/application.php'],
    [30, '_menu_item_type', 'taxonomy'], [30, '_menu_item_object', 'category'], [30, '_menu_item_object_id', '3'],
    [31, '_menu_item_type', 'post_type'], [31, '_menu_item_object', 'post'], [31, '_menu_item_object_id', '10'], [31, '_menu_item_menu_item_parent', '30'],
    [32, '_menu_item_type', 'custom'], [32, '_menu_item_object', 'custom'], [32, '_menu_item_url', 'https://spam.invalid/'],
];

$dump = "-- MySQL dump 10.13\n/*!40101 SET NAMES utf8mb4 */;\n"
    . "CREATE TABLE `wp_posts` (\n" . implode(",\n", array_map(static fn(string $c): string => "  `$c` text", $columns)) . "\n);\n" . insert('posts', $posts)
    . "/*!50003 CREATE*/ /*!50017 DEFINER=`root`@`%`*/ /*!50003 TRIGGER backdoor AFTER INSERT ON wp_posts FOR EACH ROW SET @x = 1 */;\n"
    . "DELIMITER ;;\nCREATE PROCEDURE reinfect() BEGIN\nINSERT INTO `wp_posts` VALUES (999);\nEND ;;\nDELIMITER ;\n"
    . "CREATE TABLE `wp_postmeta` (\n  `meta_id` bigint,\n  `post_id` bigint,\n  `meta_key` varchar(255),\n  `meta_value` longtext\n);\n"
    . insert('postmeta', array_map(static fn(array $m, int $i): array => [$i + 1, ...$m], $meta, array_keys($meta)))
    . "CREATE TABLE `wp_terms` (\n  `term_id` bigint,\n  `name` varchar(200),\n  `slug` varchar(200),\n  `term_group` bigint\n);\n"
    . insert('terms', [[1, 'Uncategorized', 'uncategorized', 0], [2, 'Server', 'server', 0], [3, 'DevOps', 'devops', 0], [4, 'nginx', 'nginx', 0], [5, 'Main', 'main', 0], [6, 'casino', 'casino', 0]])
    . "CREATE TABLE `wp_term_taxonomy` (\n  `term_taxonomy_id` bigint,\n  `term_id` bigint,\n  `taxonomy` varchar(32),\n  `description` longtext,\n  `parent` bigint,\n  `count` bigint\n);\n"
    . insert('term_taxonomy', [[1, 1, 'category', '', 0, 1], [2, 2, 'category', 'Сервери', 0, 0], [3, 3, 'category', '', 2, 1], [4, 4, 'post_tag', '', 0, 1], [5, 5, 'nav_menu', '', 0, 3], [6, 6, 'category', '', 0, 1]])
    . "CREATE TABLE `wp_term_relationships` (\n  `object_id` bigint,\n  `term_taxonomy_id` bigint,\n  `term_order` int\n);\n"
    . insert('term_relationships', [[10, 3, 0], [10, 4, 0], [11, 1, 0], [14, 3, 0], [102, 6, 0], [30, 5, 0], [31, 5, 0], [32, 5, 0]])
    . "CREATE TABLE `wp_users` (\n  `ID` bigint,\n  `user_login` varchar(60)\n);\n" . insert('users', [[1, 'original'], [66, 'rogue']])
    . "CREATE TABLE `wp_options` (\n  `option_id` bigint,\n  `option_name` varchar(191)\n);\n" . insert('options', [[1, 'siteurl'], [2, 'active_plugins']])
    . "-- Dump completed\n";

file_put_contents("$target/dump.sql.gz", gzencode($dump));
file_put_contents("$target/expected-code.txt", $code);
echo "Fixture written to $target\n";
