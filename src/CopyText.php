<?php

declare(strict_types=1);

namespace MiracleDB;

/**
 * PostgreSQL COPY text format (tab delimiter, `\N` for NULL), as used by
 * `Connection::copyFrom()` and `Connection::copyTo()`.
 *
 * @internal
 */
final class CopyText
{
    /**
     * One row as a COPY text line, newline included.
     *
     * @param array<int|string, mixed> $row values in column order
     */
    public static function encodeRow(array $row, int $expectedFields, int $rowNumber): string
    {
        if (count($row) !== $expectedFields) {
            throw new \InvalidArgumentException(sprintf(
                'copyFrom() row %d has %d values for %d columns',
                $rowNumber,
                count($row),
                $expectedFields,
            ));
        }
        $fields = [];
        foreach ($row as $value) {
            $fields[] = self::encodeValue($value, $rowNumber);
        }
        return implode("\t", $fields) . "\n";
    }

    public static function encodeValue(mixed $value, int $rowNumber = 0): string
    {
        $text = match (true) {
            $value === null => null,
            is_bool($value) => $value ? 't' : 'f',
            is_int($value) => (string) $value,
            is_float($value) => is_finite($value)
                ? var_export($value, true)
                : ($value > 0 ? 'Infinity' : ($value < 0 ? '-Infinity' : 'NaN')),
            is_string($value) => $value,
            // With its UTC offset: never read in the server's or the
            // client's local zone.
            $value instanceof \DateTimeInterface => $value->format('Y-m-d H:i:s.uP'),
            $value instanceof \Stringable => (string) $value,
            default => throw new \InvalidArgumentException(sprintf(
                'copyFrom() row %d: unsupported value of type %s (string, int, float, bool, null, DateTimeInterface or Stringable)',
                $rowNumber,
                get_debug_type($value),
            )),
        };
        if ($text === null) {
            return '\N';
        }
        return strtr($text, [
            '\\' => '\\\\',
            "\t" => '\t',
            "\n" => '\n',
            "\r" => '\r',
            "\x08" => '\b',
            "\x0C" => '\f',
            "\x0B" => '\v',
        ]);
    }

    /**
     * One COPY text line (without its newline) as a list of text values,
     * NULL as `null`.
     *
     * @return list<?string>
     */
    public static function decodeLine(string $line): array
    {
        $values = [];
        $field = '';
        $length = strlen($line);
        $raw = '';
        for ($i = 0; $i < $length; $i++) {
            $ch = $line[$i];
            if ($ch === "\t") {
                $values[] = $raw === '\N' ? null : $field;
                $field = '';
                $raw = '';
                continue;
            }
            if ($ch !== '\\') {
                $field .= $ch;
                $raw .= $ch;
                continue;
            }
            if ($i + 1 >= $length) {
                throw new MalformedResponseException('COPY text data ends with an incomplete escape');
            }
            $next = $line[++$i];
            $raw .= '\\' . $next;
            switch ($next) {
                case 'b': $field .= "\x08"; break;
                case 'f': $field .= "\x0C"; break;
                case 'n': $field .= "\n"; break;
                case 'r': $field .= "\r"; break;
                case 't': $field .= "\t"; break;
                case 'v': $field .= "\x0B"; break;
                case 'x':
                    $hex = '';
                    while (strlen($hex) < 2 && $i + 1 < $length && ctype_xdigit($line[$i + 1])) {
                        $hex .= $line[++$i];
                    }
                    if ($hex === '') {
                        $field .= 'x';
                    } else {
                        $field .= chr((int) hexdec($hex));
                        $raw .= $hex;
                    }
                    break;
                default:
                    if ($next >= '0' && $next <= '7') {
                        $octal = $next;
                        while (strlen($octal) < 3 && $i + 1 < $length && $line[$i + 1] >= '0' && $line[$i + 1] <= '7') {
                            $octal .= $line[++$i];
                        }
                        $field .= chr(((int) octdec($octal)) & 0xFF);
                        $raw .= substr($octal, 1);
                    } else {
                        $field .= $next;
                    }
            }
        }
        $values[] = $raw === '\N' ? null : $field;
        return $values;
    }
}
