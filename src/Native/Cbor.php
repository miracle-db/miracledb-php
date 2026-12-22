<?php

declare(strict_types=1);

namespace MiracleDB\Native;

/**
 * CBOR (RFC 8949) subset of the MiracleDB native protocol, and its frames.
 *
 * Encoder: null, bool, int, float, string (text), {@see Bytes}, list,
 * string-keyed array (map) and {@see Tag}. Decoder: every definite-length
 * item the server sends; indefinite lengths are refused like the server
 * does. Limits mirror the server's (64 levels, 262 144 items per message,
 * each counted once; lengths never exceed the remaining input). Byte
 * strings decode to {@see Bytes} so they are not confused with text.
 *
 * @internal
 */
final class Cbor
{
    public const MAX_DEPTH = 64;
    public const MAX_ITEMS = 262144;
    public const FLAG_END = 0x01;
    private const FIXED_BYTES = 6;

    private string $data = '';
    private int $pos = 0;
    private int $items = 0;

    public static function encode(mixed $value): string
    {
        return self::encodeItem($value, 0);
    }

    private static function head(int $major, int $value): string
    {
        $prefix = $major << 5;
        if ($value < 0) {
            // Unsigned 64-bit argument stored in a negative PHP int.
            return chr($prefix | 27) . pack('J', $value);
        }
        if ($value < 24) {
            return chr($prefix | $value);
        }
        if ($value <= 0xFF) {
            return chr($prefix | 24) . chr($value);
        }
        if ($value <= 0xFFFF) {
            return chr($prefix | 25) . pack('n', $value);
        }
        if ($value <= 0xFFFFFFFF) {
            return chr($prefix | 26) . pack('N', $value);
        }
        return chr($prefix | 27) . pack('J', $value);
    }

    private static function encodeItem(mixed $value, int $depth): string
    {
        if ($depth > self::MAX_DEPTH) {
            throw new CborException('value nested too deeply');
        }
        if ($value === null) {
            return "\xF6";
        }
        if ($value === true) {
            return "\xF5";
        }
        if ($value === false) {
            return "\xF4";
        }
        if (is_int($value)) {
            return $value >= 0 ? self::head(0, $value) : self::head(1, -1 - $value);
        }
        if (is_float($value)) {
            return "\xFB" . pack('E', $value);
        }
        if (is_string($value)) {
            if (!mb_check_encoding($value, 'UTF-8')) {
                throw new CborException('text values must be valid UTF-8 (use Bytes for binary data)');
            }
            return self::head(3, strlen($value)) . $value;
        }
        if ($value instanceof Bytes) {
            return self::head(2, strlen($value->bytes)) . $value->bytes;
        }
        if ($value instanceof \stdClass) {
            // An object is always a map (`(object) []` is the empty map).
            $value = (array) $value;
            $out = self::head(5, count($value));
            foreach ($value as $key => $item) {
                $out .= self::encodeItem((string) $key, $depth + 1) . self::encodeItem($item, $depth + 1);
            }
            return $out;
        }
        if ($value instanceof Tag) {
            return self::head(6, $value->tag) . self::encodeItem($value->value, $depth + 1);
        }
        if (is_array($value)) {
            $out = '';
            if (array_is_list($value)) {
                $out = self::head(4, count($value));
                foreach ($value as $item) {
                    $out .= self::encodeItem($item, $depth + 1);
                }
                return $out;
            }
            $out = self::head(5, count($value));
            foreach ($value as $key => $item) {
                $out .= self::encodeItem((string) $key, $depth + 1) . self::encodeItem($item, $depth + 1);
            }
            return $out;
        }
        throw new CborException('cannot encode ' . get_debug_type($value));
    }

    /** Decodes exactly one item filling `$data`. */
    public static function decode(string $data): mixed
    {
        $reader = new self();
        $reader->data = $data;
        $value = $reader->item(0);
        if ($reader->pos !== strlen($data)) {
            throw new CborException('trailing bytes after the CBOR item');
        }
        return $value;
    }

    private function take(int $length): string
    {
        if ($length > strlen($this->data) - $this->pos) {
            throw new CborException('truncated CBOR item');
        }
        $out = substr($this->data, $this->pos, $length);
        $this->pos += $length;
        return $out;
    }

    /** @return int Argument (an unsigned 64-bit value above PHP_INT_MAX is refused). */
    private function argument(int $info): int
    {
        if ($info < 24) {
            return $info;
        }
        switch ($info) {
            case 24:
                return ord($this->take(1));
            case 25:
                return unpack('n', $this->take(2))[1];
            case 26:
                return unpack('N', $this->take(4))[1];
            case 27:
                $value = unpack('J', $this->take(8))[1];
                if ($value < 0) {
                    throw new CborException('integer outside the signed 64-bit range');
                }
                return $value;
            case 31:
                throw new CborException('indefinite-length CBOR items are not allowed');
            default:
                throw new CborException("reserved CBOR additional information {$info}");
        }
    }

    /** Every byte, character or element takes at least one byte of input. */
    private function length(int $info): int
    {
        $length = $this->argument($info);
        if ($length > strlen($this->data) - $this->pos) {
            throw new CborException('CBOR length exceeds the message');
        }
        return $length;
    }

    private function item(int $depth): mixed
    {
        if ($depth > self::MAX_DEPTH) {
            throw new CborException('CBOR nested too deeply');
        }
        if (++$this->items > self::MAX_ITEMS) {
            throw new CborException('too many CBOR items in one message');
        }
        $initial = ord($this->take(1));
        $major = $initial >> 5;
        $info = $initial & 0x1F;
        switch ($major) {
            case 0:
                return $this->argument($info);
            case 1:
                return -1 - $this->argument($info);
            case 2:
                return new Bytes($this->take($this->length($info)));
            case 3:
                return $this->take($this->length($info));
            case 4:
                $count = $this->length($info);
                $out = [];
                for ($i = 0; $i < $count; $i++) {
                    $out[] = $this->item($depth + 1);
                }
                return $out;
            case 5:
                $count = $this->length($info);
                $out = [];
                for ($i = 0; $i < $count; $i++) {
                    $key = $this->item($depth + 1);
                    if (!is_string($key)) {
                        throw new CborException('CBOR map keys must be text');
                    }
                    $out[$key] = $this->item($depth + 1);
                }
                return $out;
            case 6:
                $tag = $this->argument($info);
                return new Tag($tag, $this->item($depth + 1));
            default:
                switch ($info) {
                    case 20:
                        return false;
                    case 21:
                        return true;
                    case 22:
                    case 23:
                        return null;
                    case 25:
                        return self::half(unpack('n', $this->take(2))[1]);
                    case 26:
                        return (float) unpack('G', $this->take(4))[1];
                    case 27:
                        return (float) unpack('E', $this->take(8))[1];
                    case 31:
                        throw new CborException('indefinite-length CBOR items are not allowed');
                    default:
                        throw new CborException("unsupported CBOR simple value {$info}");
                }
        }
    }

    private static function half(int $half): float
    {
        $exponent = ($half >> 10) & 0x1F;
        $fraction = $half & 0x3FF;
        $sign = ($half & 0x8000) !== 0 ? -1.0 : 1.0;
        if ($exponent === 0) {
            return $sign * $fraction * 2 ** -24;
        }
        if ($exponent === 0x1F) {
            return $fraction !== 0 ? NAN : $sign * INF;
        }
        return $sign * ($fraction + 1024) * 2 ** ($exponent - 25);
    }

    public static function frame(int $kind, int $stream, mixed $body): string
    {
        $payload = self::encode($body);
        return pack('NCNC', self::FIXED_BYTES + strlen($payload), $kind, $stream, self::FLAG_END) . $payload;
    }

    /** Length announced by a 4-byte frame header, checked before the body is read. */
    public static function frameLength(string $header, int $max): int
    {
        $length = unpack('N', $header)[1];
        if ($length > $max) {
            throw new CborException("frame of {$length} bytes exceeds the {$max}-byte limit");
        }
        if ($length < self::FIXED_BYTES) {
            throw new CborException("frame length {$length} is shorter than its header");
        }
        return $length;
    }

    /** @return array{0: int, 1: int, 2: string} kind, stream, body */
    public static function parseFrame(string $payload): array
    {
        $fields = unpack('Ckind/Nstream/Cflags', $payload);
        if (($fields['flags'] & ~self::FLAG_END) !== 0) {
            throw new CborException('frame sets reserved flags');
        }
        return [$fields['kind'], $fields['stream'], substr($payload, self::FIXED_BYTES)];
    }
}
