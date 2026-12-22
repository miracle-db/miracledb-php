<?php

declare(strict_types=1);

namespace MiracleDB\Native;

/**
 * PDO placeholders (`?` and `:name`) rewritten to PostgreSQL `$N`, skipping
 * string literals (with E'' escapes), quoted identifiers, dollar-quoted
 * strings, comments and `::` casts, with `??` standing for a literal `?`
 * (PDO's rules). Returns the SQL and, for named placeholders, each name's
 * position.
 *
 * @internal
 */
final class Sql
{
    /** @return array{0: string, 1: list<string>, 2: int} sql, names in $N order, positional count */
    public static function rewrite(string $sql): array
    {
        $out = '';
        $names = [];
        $positional = 0;
        $length = strlen($sql);
        $i = 0;
        while ($i < $length) {
            $c = $sql[$i];
            if ($c === "'" || $c === '"') {
                $escapes = $c === "'" && $i > 0 && ($sql[$i - 1] === 'E' || $sql[$i - 1] === 'e');
                $end = self::quoted($sql, $i, $c, $escapes);
                $out .= substr($sql, $i, $end - $i);
                $i = $end;
            } elseif ($c === '-' && ($sql[$i + 1] ?? '') === '-') {
                $end = strcspn($sql, "\r\n", $i) + $i;
                $out .= substr($sql, $i, $end - $i);
                $i = $end;
            } elseif ($c === '/' && ($sql[$i + 1] ?? '') === '*') {
                $depth = 1;
                $end = $i + 2;
                while ($end < $length && $depth > 0) {
                    if (substr($sql, $end, 2) === '/*') {
                        $depth++;
                        $end += 2;
                    } elseif (substr($sql, $end, 2) === '*/') {
                        $depth--;
                        $end += 2;
                    } else {
                        $end++;
                    }
                }
                $out .= substr($sql, $i, $end - $i);
                $i = $end;
            } elseif ($c === '$' && preg_match('/\G\$([A-Za-z_][A-Za-z_0-9]*)?\$/', $sql, $m, 0, $i) === 1
                && ($i === 0 || preg_match('/[A-Za-z0-9_]/', $sql[$i - 1]) !== 1)) {
                $close = strpos($sql, $m[0], $i + strlen($m[0]));
                $end = $close === false ? $length : $close + strlen($m[0]);
                $out .= substr($sql, $i, $end - $i);
                $i = $end;
            } elseif ($c === '?') {
                if (($sql[$i + 1] ?? '') === '?') {
                    $out .= '?';
                    $i += 2;
                } else {
                    $out .= '$' . (++$positional);
                    $i++;
                }
            } elseif ($c === ':' && ($sql[$i + 1] ?? '') === ':') {
                $out .= '::';
                $i += 2;
            } elseif ($c === ':' && preg_match('/\G:([A-Za-z0-9_]+)/', $sql, $m, 0, $i) === 1) {
                $index = array_search($m[1], $names, true);
                if ($index === false) {
                    $names[] = $m[1];
                    $index = count($names) - 1;
                }
                $out .= '$' . ($index + 1);
                $i += strlen($m[0]);
            } else {
                $out .= $c;
                $i++;
            }
        }
        if ($names !== [] && $positional > 0) {
            throw new \InvalidArgumentException('Cannot mix positional and named parameters');
        }
        return [$out, $names, $positional];
    }

    private static function quoted(string $sql, int $start, string $quote, bool $escapes): int
    {
        $length = strlen($sql);
        $i = $start + 1;
        while ($i < $length) {
            if ($escapes && $sql[$i] === '\\') {
                $i += 2;
            } elseif ($sql[$i] === $quote) {
                if (($sql[$i + 1] ?? '') === $quote) {
                    $i += 2;
                } else {
                    return $i + 1;
                }
            } else {
                $i++;
            }
        }
        return $length;
    }
}
