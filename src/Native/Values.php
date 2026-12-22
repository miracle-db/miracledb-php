<?php

declare(strict_types=1);

namespace MiracleDB\Native;

/**
 * Native protocol values in the form PDO pgsql returns them over pgwire:
 * integers as int, floats as float, booleans as bool, bytea as a stream,
 * everything else as PostgreSQL's text output (numeric, timestamps with
 * `+00`, dates, uuid, intervals, JSON, array literals). Parameters: null,
 * bool, int and float natively, strings as text the server reads like a
 * pgwire text parameter, resources (LOB streams) as bytes.
 *
 * @internal
 */
final class Values
{
    private const MICROS_PER_DAY = 86400000000;

    public static function decode(string $type, mixed $value): mixed
    {
        if ($value === null) {
            return null;
        }
        if (is_array($value)) {
            $element = match ($type) {
                'timestamp_array' => 'timestamp',
                'timestamp_naive_array' => 'timestamp_naive',
                default => 'string',
            };
            return self::arrayLiteral($element, $value);
        }
        if ($value instanceof Tag) {
            throw new \UnexpectedValueException('native protocol: unexpected tagged value');
        }
        return match ($type) {
            'int16', 'int32', 'int64' => is_int($value) ? $value : (int) $value,
            'float32', 'float64' => is_float($value) || is_int($value) ? (float) $value : (float) $value,
            'bool' => is_bool($value) ? $value : in_array($value, ['t', 'true'], true),
            'bytes' => self::stream($value instanceof Bytes ? $value->bytes : (string) $value),
            default => self::text($type, $value),
        };
    }

    /** PostgreSQL text output of one value. */
    public static function text(string $type, mixed $value): string
    {
        if (($type === 'timestamp' || $type === 'timestamp_naive') && is_int($value)) {
            return self::timestampText($value, $type === 'timestamp');
        }
        if ($type === 'date' && is_int($value)) {
            [$date, $bc] = self::civilDate($value);
            return $bc ? "{$date} BC" : $date;
        }
        if ($type === 'uuid' && $value instanceof Bytes && strlen($value->bytes) === 16) {
            $hex = bin2hex($value->bytes);
            return substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-' . substr($hex, 12, 4) . '-'
                . substr($hex, 16, 4) . '-' . substr($hex, 20);
        }
        if ($value instanceof Bytes) {
            return '\\x' . bin2hex($value->bytes);
        }
        if (is_bool($value)) {
            return $value ? 't' : 'f';
        }
        if (is_float($value)) {
            return self::floatText($value);
        }
        return (string) $value;
    }

    /** @return resource */
    private static function stream(string $bytes)
    {
        $stream = fopen('php://memory', 'r+b');
        fwrite($stream, $bytes);
        rewind($stream);
        return $stream;
    }

    private static function floatText(float $value): string
    {
        if (is_nan($value)) {
            return 'NaN';
        }
        if (is_infinite($value)) {
            return $value > 0 ? 'Infinity' : '-Infinity';
        }
        return var_export($value, true);
    }

    /** @return array{0: string, 1: bool} */
    private static function civilDate(int $days): array
    {
        $z = $days + 719468;
        $era = intdiv($z >= 0 ? $z : $z - 146096, 146097);
        $doe = $z - $era * 146097;
        $yoe = intdiv($doe - intdiv($doe, 1460) + intdiv($doe, 36524) - intdiv($doe, 146096), 365);
        $doy = $doe - (365 * $yoe + intdiv($yoe, 4) - intdiv($yoe, 100));
        $mp = intdiv(5 * $doy + 2, 153);
        $day = $doy - intdiv(153 * $mp + 2, 5) + 1;
        $month = $mp < 10 ? $mp + 3 : $mp - 9;
        $year = $yoe + $era * 400 + ($month <= 2 ? 1 : 0);
        $bc = $year <= 0;
        if ($bc) {
            $year = 1 - $year;
        }
        return [sprintf('%04d-%02d-%02d', $year, $month, $day), $bc];
    }

    private static function timestampText(int $micros, bool $withZone): string
    {
        $days = intdiv($micros, self::MICROS_PER_DAY);
        $rest = $micros % self::MICROS_PER_DAY;
        if ($rest < 0) {
            $days--;
            $rest += self::MICROS_PER_DAY;
        }
        [$date, $bc] = self::civilDate($days);
        $seconds = intdiv($rest, 1000000);
        $fraction = $rest % 1000000;
        $text = sprintf('%s %02d:%02d:%02d', $date, intdiv($seconds, 3600), intdiv($seconds, 60) % 60, $seconds % 60);
        if ($fraction !== 0) {
            $text .= '.' . rtrim(sprintf('%06d', $fraction), '0');
        }
        if ($withZone) {
            $text .= '+00';
        }
        if ($bc) {
            $text .= ' BC';
        }
        return $text;
    }

    /**
     * PostgreSQL array output: an element is quoted when empty, equal to
     * NULL (any case), or containing a brace, quote, comma, backslash or
     * white space.
     *
     * @param list<mixed> $items
     */
    private static function arrayLiteral(string $elementType, array $items): string
    {
        $out = [];
        foreach ($items as $item) {
            if ($item === null) {
                $out[] = 'NULL';
                continue;
            }
            $text = self::text($elementType, $item);
            if ($text === '' || strcasecmp($text, 'NULL') === 0 || preg_match('/[{}",\\\\\s]/', $text) === 1) {
                $text = '"' . addcslashes($text, '"\\') . '"';
            }
            $out[] = $text;
        }
        return '{' . implode(',', $out) . '}';
    }

    public static function encodeParam(mixed $value): mixed
    {
        if ($value === null || is_int($value)) {
            return $value;
        }
        // As PDO sends them: booleans as 't'/'f', floats as PHP's text.
        if (is_bool($value)) {
            return $value ? 't' : 'f';
        }
        if (is_float($value)) {
            return (string) $value;
        }
        if (is_resource($value)) {
            return new Bytes((string) stream_get_contents($value));
        }
        if (is_string($value)) {
            // PDO sends strings as text; binary data must be valid UTF-8 to
            // be text on the native wire.
            return mb_check_encoding($value, 'UTF-8') ? $value : new Bytes($value);
        }
        if ($value instanceof \Stringable) {
            return self::encodeParam((string) $value);
        }
        throw new \InvalidArgumentException('Unsupported parameter type ' . get_debug_type($value));
    }
}
