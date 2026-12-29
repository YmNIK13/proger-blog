<?php

declare(strict_types=1);

use ProgerBlog\Recovery\DumpReader;

function read_rows(string $sql, array $tables = ['wp_posts']): array
{
    $rows = [];
    $reader = new DumpReader($sql);
    $reader->read($tables, function (string $table, array $row) use (&$rows): void {
        $rows[] = [$table, $row];
    });

    return [$rows, $reader];
}

const POSTS_TABLE = "CREATE TABLE `wp_posts` (\n  `ID` bigint NOT NULL,\n  `post_content` longtext,\n  PRIMARY KEY (`ID`),\n  KEY `x` (`post_content`)\n) ENGINE=InnoDB;\n";

test('column names come from CREATE TABLE or from the INSERT', function () {
    [$rows] = read_rows(POSTS_TABLE . "INSERT INTO `wp_posts` VALUES (1,'a'),(2,NULL);\nINSERT INTO `wp_posts` (`post_content`, `ID`)\nVALUES\n('b', 3),\n('c', 4);");

    expect(array_column($rows, 1))->toBe([
        ['ID' => '1', 'post_content' => 'a'],
        ['ID' => '2', 'post_content' => null],
        ['post_content' => 'b', 'ID' => '3'],
        ['post_content' => 'c', 'ID' => '4'],
    ]);
});

test('escapes, quotes, separators and source code inside strings survive', function () {
    $content = "it's; ('x'),\n\"q\" \\ `b` /* not a comment */ -- no\t<?php echo 1; ?> Привіт";
    $escaped = strtr($content, ['\\' => '\\\\', "'" => "\\'", '"' => '\\"', "\n" => '\\n']);
    [$rows] = read_rows(POSTS_TABLE . "INSERT INTO `wp_posts` VALUES (1,'$escaped'),(2,'it''s'),(3,_binary 'raw'),(4,0x4142);");

    expect(array_column(array_column($rows, 1), 'post_content'))->toBe([$content, "it's", 'raw', 'AB']);
});

test('statements inside triggers and routines are never read as data', function () {
    $sql = POSTS_TABLE . "INSERT INTO `wp_posts` VALUES (1,'ok');\n"
        . "DELIMITER ;;\n/*!50003 CREATE*/ /*!50017 DEFINER=`x`@`%`*/ /*!50003 TRIGGER t AFTER INSERT ON wp_posts FOR EACH ROW BEGIN\nINSERT INTO `wp_posts` VALUES (66,'bad'); END */;;\n"
        . "CREATE PROCEDURE p() BEGIN\nINSERT INTO `wp_posts` VALUES (67,'bad');\nEND ;;\nDELIMITER ;\n"
        . "INSERT INTO `wp_posts` VALUES (2,'ok');";
    [$rows, $reader] = read_rows($sql);

    expect(array_column(array_column($rows, 1), 'ID'))->toBe(['1', '2'])
        ->and($reader->ignoredObjects['trigger'])->toBe(1)
        ->and($reader->ignoredObjects['procedure'])->toBe(1);
});

test('a trigger written by mysqldump without DELIMITER is counted', function () {
    [, $reader] = read_rows("/*!50003 DROP TRIGGER IF EXISTS t */;\n/*!50003 CREATE*/ /*!50017 DEFINER=`r`@`%`*/ /*!50003 TRIGGER t AFTER INSERT ON x FOR EACH ROW SET @a = 1 */;\n" . POSTS_TABLE);

    expect(array_filter($reader->ignoredObjects))->toBe(['trigger' => 1]);
});

test('other tables are counted and skipped', function () {
    [$rows, $reader] = read_rows(POSTS_TABLE . "INSERT INTO `wp_users` VALUES (1,'a)(;\\'b'),(2,'(');\nINSERT INTO `wp_posts` VALUES (1,'a');");

    expect($rows)->toHaveCount(1)->and($reader->ignoredTables)->toBe(['wp_users' => 2]);
});

test('a truncated dump is an error, not a partial import', function () {
    read_rows(POSTS_TABLE . "INSERT INTO `wp_posts` VALUES (1,'cut off");
})->throws(RuntimeException::class);
