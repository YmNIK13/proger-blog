<?php

declare(strict_types=1);

namespace ProgerBlog\Recovery;

use RuntimeException;

/**
 * Reads rows of selected tables from a mysqldump / phpMyAdmin file as plain text.
 *
 * No SQL is ever executed, so triggers, routines, events and definers contained
 * in a compromised dump stay inert. They are only counted for the report.
 */
final class DumpReader
{
    private const MAX_BYTES = 150 * 1024 * 1024;

    private const ESCAPES = [
        '0' => "\0", 'n' => "\n", 'r' => "\r", 't' => "\t", 'b' => "\x08", 'Z' => "\x1a",
    ];

    private string $sql;

    private int $length;

    /** @var array<string, int> rows per table that was not requested */
    public array $ignoredTables = [];

    /** @var array<string, int> */
    public array $ignoredObjects = ['trigger' => 0, 'procedure' => 0, 'function' => 0, 'event' => 0, 'view' => 0];

    public function __construct(string $sql)
    {
        $this->sql = $sql;
        $this->length = strlen($sql);
    }

    public static function fromFile(string $path): self
    {
        if (!is_file($path) || !is_readable($path)) {
            throw new RuntimeException("Dump is not readable: $path");
        }

        $source = str_ends_with($path, '.gz') ? 'compress.zlib://' . $path : $path;
        $sql = file_get_contents($source, false, null, 0, self::MAX_BYTES + 1);

        if ($sql === false || $sql === '') {
            throw new RuntimeException("Dump is empty: $path");
        }
        if (strlen($sql) > self::MAX_BYTES) {
            throw new RuntimeException('Dump is larger than 150 MB. Export only the posts, postmeta, terms, term_taxonomy and term_relationships tables.');
        }

        return new self($sql);
    }

    /**
     * @param list<string> $tables full table names, prefix included
     * @param callable(string $table, array<string, string|null> $row): void $onRow
     */
    public function read(array $tables, callable $onRow): void
    {
        $wanted = array_flip($tables);
        $columns = [];
        $pos = 0;

        while (($pos = $this->skipBlanks($pos)) < $this->length) {
            if (preg_match('/\GDELIMITER[ \t]+(\S+)/i', $this->sql, $m, 0, $pos) === 1) {
                $pos = $this->skipDelimiterBlock($pos + strlen($m[0]), $m[1]);
                continue;
            }

            if (preg_match('/\G(?:INSERT|REPLACE)\s+(?:IGNORE\s+)?INTO\s+`?(\w+)`?\s*(?:\(([^)]*)\)\s*)?VALUES\s*/i', $this->sql, $m, 0, $pos) === 1) {
                $table = $m[1];
                $names = isset($m[2]) && $m[2] !== '' ? $this->columnList($m[2]) : ($columns[$table] ?? null);
                $start = $pos + strlen($m[0]);

                if (!isset($wanted[$table])) {
                    [$pos, $count] = $this->skipTuples($start);
                    $this->ignoredTables[$table] = ($this->ignoredTables[$table] ?? 0) + $count;
                    continue;
                }
                if ($names === null) {
                    throw new RuntimeException("INSERT into $table has no column list and no CREATE TABLE before it");
                }

                $pos = $this->readTuples($start, $table, $names, $onRow);
                continue;
            }

            $end = $this->statementEnd($pos);
            $head = substr($this->sql, $pos, min(300, $end - $pos));

            if (preg_match('/^CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?`?(\w+)`?\s*\(/i', $head, $m) === 1) {
                if (isset($wanted[$m[1]])) {
                    preg_match_all('/^\s*`(\w+)`\s+\w/m', substr($this->sql, $pos, $end - $pos), $found);
                    $columns[$m[1]] = $found[1];
                }
            } else {
                $this->countObject($head);
            }

            $pos = $end + 1;
        }
    }

    private function skipBlanks(int $pos): int
    {
        while ($pos < $this->length) {
            $pos += strspn($this->sql, " \t\r\n;", $pos);
            $two = substr($this->sql, $pos, 2);

            if ($two === '/*') {
                $end = strpos($this->sql, '*/', $pos + 2);
                $end = $end === false ? $this->length : $end + 2;
                $this->countObject(substr($this->sql, $pos, min(300, $end - $pos)));
                $pos = $end;
            } elseif ($two === '--' || ($two !== '' && $two[0] === '#')) {
                $pos += strcspn($this->sql, "\n", $pos);
            } else {
                break;
            }
        }

        return $pos;
    }

    private function skipDelimiterBlock(int $pos, string $delimiter): int
    {
        if ($delimiter === ';') {
            return $pos;
        }

        $end = preg_match('/^DELIMITER[ \t]+;/mi', $this->sql, $m, PREG_OFFSET_CAPTURE, $pos) === 1 ? $m[0][1] : $this->length;
        preg_match_all('/\b(?:CREATE\b[^;]{0,200}?|!\d+\s+)(TRIGGER|PROCEDURE|FUNCTION|EVENT)\s/i', substr($this->sql, $pos, $end - $pos), $found);
        foreach ($found[1] as $type) {
            $this->ignoredObjects[strtolower($type)]++;
        }

        return min($this->length, $end + strlen($m[0][0] ?? ''));
    }

    private function countObject(string $head): void
    {
        if (preg_match('/(?:CREATE\b|!\d+\s).{0,120}?\b(TRIGGER|PROCEDURE|FUNCTION|EVENT|VIEW)\s/is', $head, $m) === 1
            && preg_match('/^(?:\/\*!\d+\s+)?(?:DROP|SET)\b/i', $head) !== 1) {
            $this->ignoredObjects[strtolower($m[1])]++;
        }
    }

    private function statementEnd(int $pos): int
    {
        while ($pos < $this->length) {
            $pos += strcspn($this->sql, "'\"`;", $pos);
            if ($pos >= $this->length || $this->sql[$pos] === ';') {
                return $pos;
            }
            $pos = $this->skipQuoted($pos);
        }

        return $pos;
    }

    private function skipQuoted(int $pos): int
    {
        $quote = $this->sql[$pos++];
        $stop = $quote === '`' ? '`' : $quote . '\\';

        while (($pos += strcspn($this->sql, $stop, $pos)) < $this->length) {
            if ($this->sql[$pos] === '\\') {
                $pos += 2;
            } elseif (($this->sql[$pos + 1] ?? '') === $quote) {
                $pos += 2;
            } else {
                return $pos + 1;
            }
        }

        return $this->length;
    }

    /** @return list<string> */
    private function columnList(string $list): array
    {
        return array_map(static fn(string $name): string => trim($name, " `\t\r\n"), explode(',', $list));
    }

    /** @return array{int, int} next position and number of tuples */
    private function skipTuples(int $pos): array
    {
        $count = 0;
        while ($pos < $this->length) {
            $pos += strcspn($this->sql, "'\"`;(", $pos);
            $char = $this->sql[$pos] ?? ';';
            if ($char === ';') {
                return [$pos + 1, $count];
            }
            if ($char === '(') {
                $count++;
                $pos++;
            } else {
                $pos = $this->skipQuoted($pos);
            }
        }

        return [$pos, $count];
    }

    /**
     * @param list<string> $columns
     * @param callable(string, array<string, string|null>): void $onRow
     */
    private function readTuples(int $pos, string $table, array $columns, callable $onRow): int
    {
        while (true) {
            $pos += strspn($this->sql, " \t\r\n,", $pos);
            $char = $this->sql[$pos] ?? ';';
            if ($char !== '(') {
                // ";" or an "ON DUPLICATE KEY" tail.
                return $this->statementEnd($pos) + 1;
            }

            $values = [];
            $pos++;
            do {
                $pos += strspn($this->sql, " \t\r\n", $pos);
                [$value, $pos] = $this->readValue($pos);
                $values[] = $value;
                $pos += strspn($this->sql, " \t\r\n", $pos);
                $separator = $this->sql[$pos] ?? '';
                $pos++;
            } while ($separator === ',');

            if ($separator !== ')' || count($values) !== count($columns)) {
                throw new RuntimeException("Malformed row in $table near byte $pos");
            }

            $onRow($table, array_combine($columns, $values));
        }
    }

    /** @return array{string|null, int} */
    private function readValue(int $pos): array
    {
        if (preg_match('/\G_[a-z0-9]+\s+(?=[\'0])/i', $this->sql, $m, 0, $pos) === 1) {
            $pos += strlen($m[0]); // charset introducer: _binary '...'
        }

        if (($this->sql[$pos] ?? '') !== "'") {
            $length = strcspn($this->sql, ',)', $pos);
            $token = trim(substr($this->sql, $pos, $length));
            $value = match (true) {
                strcasecmp($token, 'NULL') === 0 => null,
                preg_match('/^0x((?:[0-9a-f]{2})+)$/i', $token, $m) === 1 => (string) hex2bin($m[1]),
                default => $token,
            };

            return [$value, $pos + $length];
        }

        $value = '';
        $pos++;
        while (true) {
            $length = strcspn($this->sql, "'\\", $pos);
            $value .= substr($this->sql, $pos, $length);
            $pos += $length;

            if ($pos >= $this->length) {
                throw new RuntimeException('Unterminated string in dump');
            }
            if ($this->sql[$pos] === '\\') {
                $next = $this->sql[$pos + 1] ?? '';
                $value .= self::ESCAPES[$next] ?? $next;
                $pos += 2;
            } elseif (($this->sql[$pos + 1] ?? '') === "'") {
                $value .= "'";
                $pos += 2;
            } else {
                return [$value, $pos + 1];
            }
        }
    }
}
