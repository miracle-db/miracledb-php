<?php

declare(strict_types=1);

namespace MiracleDB;

/**
 * Fail-closed lexical guard for SQL run inside `MiracleDB::transaction()`.
 *
 * The SDK owns BEGIN / COMMIT / ROLLBACK: a callback that ran `COMMIT` itself
 * would leave the transaction, and its next writes would autocommit while the
 * SDK believes it can still roll them back. Same rules as the other SDKs.
 *
 * @internal
 */
final class TransactionSqlPolicy
{
    private const SINGLE_TOKEN_CONTROL = ['ABORT', 'BEGIN', 'COMMIT', 'END', 'RELEASE', 'ROLLBACK', 'SAVEPOINT'];

    private const TRANSACTION_SETTINGS = [
        'DEFAULT_TRANSACTION_ISOLATION',
        'DEFAULT_TRANSACTION_READ_ONLY',
        'DEFAULT_TRANSACTION_DEFERRABLE',
        'TRANSACTION_ISOLATION',
        'TRANSACTION_READ_ONLY',
        'TRANSACTION_DEFERRABLE',
    ];

    /** The reason `$sql` is refused, or null when it may run. */
    public static function refusal(string $sql): ?string
    {
        $scan = self::scan($sql);
        if ($scan === null || $scan['separator'] || $scan['tokens'] === []) {
            return 'transaction SQL must be one complete application statement without semicolons';
        }
        [$first, $second, $third, $fourth, $fifth] = array_pad($scan['tokens'], 5, '');
        $setting = $second === 'LOCAL' || $second === 'SESSION' ? $third : $second;
        if (
            in_array($first, self::SINGLE_TOKEN_CONTROL, true)
            || ($first === 'START' && $second === 'TRANSACTION')
            || ($first === 'PREPARE' && $second === 'TRANSACTION')
            || ($first === 'SET' && (
                $second === 'TRANSACTION'
                || ($second === 'SESSION' && $third === 'CHARACTERISTICS' && $fourth === 'AS' && $fifth === 'TRANSACTION')
                || self::isTransactionSetting($setting)
            ))
            || ($first === 'RESET' && ($second === 'ALL' || self::isTransactionSetting($second)))
        ) {
            return 'transaction-control SQL is managed by the SDK';
        }
        return null;
    }

    private static function isTransactionSetting(string $token): bool
    {
        $name = strlen($token) >= 2 && $token[0] === '"' && str_ends_with($token, '"')
            ? substr($token, 1, -1)
            : $token;
        return in_array($name, self::TRANSACTION_SETTINGS, true);
    }

    /** @return array{tokens: list<string>, separator: bool}|null null: unterminated */
    private static function scan(string $sql): ?array
    {
        $tokens = [];
        $length = strlen($sql);
        $index = 0;
        while ($index < $length) {
            $current = $sql[$index];
            if (ctype_space($current)) {
                $index++;
                continue;
            }
            if (substr_compare($sql, "\xEF\xBB\xBF", $index, 3) === 0) {
                $index += 3;
                continue;
            }
            $next = $sql[$index + 1] ?? '';
            if ($current === '-' && $next === '-') {
                $index += 2;
                while ($index < $length && $sql[$index] !== "\n" && $sql[$index] !== "\r") {
                    $index++;
                }
                continue;
            }
            if ($current === '/' && $next === '*') {
                $index = self::skipBlockComment($sql, $index + 2);
                if ($index < 0) {
                    return null;
                }
                continue;
            }
            if ($current === ';') {
                return ['tokens' => $tokens, 'separator' => true];
            }
            if ($current === "'") {
                $before = $index > 0 ? $sql[$index - 1] : '';
                $backslash = ($before === 'e' || $before === 'E')
                    && ($index < 2 || !self::isIdentifierPart($sql[$index - 2]));
                $index = self::skipQuoted($sql, $index + 1, "'", $backslash);
                if ($index < 0) {
                    return null;
                }
                continue;
            }
            if ($current === '"') {
                $end = self::skipQuoted($sql, $index + 1, '"', false);
                if ($end < 0) {
                    return null;
                }
                if (count($tokens) < 5) {
                    $identifier = str_replace('""', '"', substr($sql, $index + 1, $end - $index - 2));
                    $tokens[] = '"' . mb_strtoupper($identifier, 'UTF-8') . '"';
                }
                $index = $end;
                continue;
            }
            if ($current === '$') {
                $delimiter = self::dollarDelimiterAt($sql, $index);
                if ($delimiter !== null) {
                    $close = strpos($sql, $delimiter, $index + strlen($delimiter));
                    if ($close === false) {
                        return null;
                    }
                    $index = $close + strlen($delimiter);
                    continue;
                }
            }
            if (self::isIdentifierStart($current)) {
                $start = $index++;
                while ($index < $length && self::isIdentifierPart($sql[$index])) {
                    $index++;
                }
                if (count($tokens) < 5) {
                    $tokens[] = mb_strtoupper(substr($sql, $start, $index - $start), 'UTF-8');
                }
                continue;
            }
            $index++;
        }
        return ['tokens' => $tokens, 'separator' => false];
    }

    private static function skipBlockComment(string $sql, int $start): int
    {
        $depth = 1;
        $index = $start;
        $length = strlen($sql);
        while ($index < $length) {
            $pair = substr($sql, $index, 2);
            if ($pair === '/*') {
                $depth++;
                $index += 2;
            } elseif ($pair === '*/') {
                $depth--;
                $index += 2;
                if ($depth === 0) {
                    return $index;
                }
            } else {
                $index++;
            }
        }
        return -1;
    }

    private static function skipQuoted(string $sql, int $start, string $quote, bool $backslash): int
    {
        $index = $start;
        $length = strlen($sql);
        while ($index < $length) {
            $current = $sql[$index];
            if ($backslash && $current === '\\') {
                if ($index + 1 >= $length) {
                    return -1;
                }
                $index += 2;
            } elseif ($current === $quote) {
                if (($sql[$index + 1] ?? '') === $quote) {
                    $index += 2;
                } else {
                    return $index + 1;
                }
            } else {
                $index++;
            }
        }
        return -1;
    }

    private static function dollarDelimiterAt(string $sql, int $index): ?string
    {
        if (preg_match('/\G\$(?:[\p{L}_][\p{L}\p{N}_]*)?\$/u', $sql, $match, 0, $index) !== 1) {
            return null;
        }
        return $match[0];
    }

    private static function isIdentifierStart(string $byte): bool
    {
        return ctype_alpha($byte) || $byte === '_' || ord($byte) >= 0x80;
    }

    private static function isIdentifierPart(string $byte): bool
    {
        return ctype_alnum($byte) || $byte === '_' || $byte === '$' || ord($byte) >= 0x80;
    }
}
