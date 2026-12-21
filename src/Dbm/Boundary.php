<?php

declare(strict_types=1);

namespace Beacon\PHP\Dbm;

/** Byte offsets keep the original wire encoding intact, including binary literals. */
final class Boundary
{
    public static function position(string $sql, string $system, bool $append): ?int
    {
        $length = strlen($sql);
        $start = strspn($sql, Config::SPACE);
        $end = strlen(rtrim($sql, Config::SPACE));
        $semicolon = $sql[$end - 1] === ';';
        $before = $semicolon ? $end - 1 : $length;
        $last = strlen(rtrim(substr($sql, 0, $before), Config::SPACE));
        $mysql = in_array($system, ['mysql', 'mariadb'], true);
        $pg = $system === 'postgresql';
        $ms = $system === 'microsoft.sql_server';
        $oracle = $system === 'oracle.db';
        $position = $append ? $before : $start;
        // Only a block at either boundary can be a duplicate on the prepend path.
        if (!$append && substr($sql, $start, 2) !== '/*' && substr($sql, $last - 2, 2) !== '*/') {
            return $start;
        }

        for ($i = $start; $i < $length; ++$i) {
            $c = $sql[$i];
            $next = $sql[$i + 1] ?? '';
            if (($mysql && $c === '#') || ($c === '-' && $next === '-' && (!$mysql || ord($sql[$i + 2] ?? "\0") <= 32))) {
                $i += strcspn($sql, $mysql ? "\n" : "\n\r", $i);
                if ($i === $length && $append) { return null; }
                continue;
            }
            if ($c === '/' && $next === '*') {
                $open = $i++;
                $depth = 1;
                while (++$i < $length) {
                    if ($sql[$i] === '*' && ($sql[$i + 1] ?? '') === '/') {
                        ++$i;
                        if (--$depth === 0) { break; }
                    } elseif (($pg || $ms) && $sql[$i] === '/' && ($sql[$i + 1] ?? '') === '*') {
                        ++$i;
                        ++$depth;
                    }
                }
                if ($depth !== 0) { return null; }
                if ($open === $start || $i + 1 === $last) {
                    $block = substr($sql, $open, $i - $open + 1);
                    foreach (Propagation::KEYS as $key) {
                        if (str_contains($block, $key . "='")) { return null; }
                    }
                    if (!$append && $open === $start && substr($sql, $last - 2, 2) !== '*/') { return $start; }
                }
                continue;
            }
            if ($pg && $c === '$' && self::tokenStart($sql, $i)
                && preg_match('/\G\$(?:[A-Za-z_\x80-\xff][A-Za-z_0-9\x80-\xff]*)?\$/', $sql, $m, 0, $i)) {
                $close = strpos($sql, $m[0], $i + strlen($m[0]));
                if ($close === false) { return null; }
                $i = $close + strlen($m[0]) - 1;
                continue;
            }
            if ($oracle && ($c === 'q' || $c === 'Q') && $next === "'" && isset($sql[$i + 2])) {
                $delimiter = $sql[$i + 2];
                $terminator = ['[' => ']', '{' => '}', '(' => ')', '<' => '>'][$delimiter] ?? $delimiter;
                $close = strpos($sql, $terminator . "'", $i + 3);
                if ($close === false) { return null; }
                $i = $close + 1;
                continue;
            }
            if ($c !== "'" && $c !== '"' && !($mysql && $c === '`') && !($ms && $c === '[')) { continue; }
            $quote = $c === '[' ? ']' : $c;
            $escape = $pg && $c === "'" && $i > 0 && strtolower($sql[$i - 1]) === 'e' && self::tokenStart($sql, $i - 1);
            while (++$i < $length) {
                if ($sql[$i] === '\\') {
                    if ($mysql && $quote !== '`') { return null; }
                    if ($escape) { ++$i; }
                } elseif ($sql[$i] === $quote) {
                    if (($sql[$i + 1] ?? '') !== $quote) { break; }
                    ++$i;
                }
            }
            if ($i >= $length) { return null; }
        }
        return $position;
    }

    private static function tokenStart(string $sql, int $offset): bool
    {
        return $offset === 0 || !preg_match('/[a-zA-Z0-9_$\x80-\xff]/', $sql[$offset - 1]);
    }
}
