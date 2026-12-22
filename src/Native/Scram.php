<?php

declare(strict_types=1);

namespace MiracleDB\Native;

/**
 * SCRAM-SHA-256 and SCRAM-SHA-256-PLUS client (RFC 5802, RFC 7677) with
 * tls-server-end-point channel binding (RFC 5929). Over pgwire libpq runs
 * SCRAM; the native transport does it here. The exchange order is
 * enforced and the server's signature always verified.
 *
 * @internal
 */
final class Scram
{
    public const PLAIN = 'SCRAM-SHA-256';
    public const PLUS = 'SCRAM-SHA-256-PLUS';
    /** PBKDF2 bounds of the server's verifiers (4096..1 000 000). */
    public const MIN_ITERATIONS = 4096;
    public const MAX_ITERATIONS = 1000000;

    private string $gs2;
    private string $binding;
    private string $password;
    private string $nonce;
    private string $firstBare;
    private ?string $serverSignature = null;

    public function __construct(
        public readonly string $mechanism,
        #[\SensitiveParameter] string $password,
        ?string $binding,
        bool $bindCapable,
        ?string $nonce = null,
        string $user = '',
    ) {
        if ($mechanism === self::PLUS) {
            if ($binding === null) {
                throw new ScramException('SCRAM-SHA-256-PLUS needs TLS channel binding data');
            }
            $this->gs2 = 'p=tls-server-end-point,,';
            $this->binding = $binding;
        } else {
            // "y": could bind but the server offered no -PLUS (downgrade
            // detection); "n": cannot bind.
            $this->gs2 = $bindCapable ? 'y,,' : 'n,,';
            $this->binding = '';
        }
        $this->password = self::saslPrep($password);
        $this->nonce = $nonce ?? base64_encode(random_bytes(18));
        $this->firstBare = 'n=' . $user . ',r=' . $this->nonce;
    }

    /** Mechanism per libpq's channel_binding (disable / prefer / require). @param list<string> $offered */
    public static function choose(array $offered, ?string $binding, string $channelBinding): string
    {
        if ($channelBinding !== 'disable' && $binding !== null && in_array(self::PLUS, $offered, true)) {
            return self::PLUS;
        }
        if ($channelBinding === 'require') {
            throw new ScramException('channel binding required but SCRAM-SHA-256-PLUS is not available');
        }
        if (in_array(self::PLAIN, $offered, true)) {
            return self::PLAIN;
        }
        if (in_array(self::PLUS, $offered, true)) {
            throw new ScramException('the server only offers SCRAM-SHA-256-PLUS: connect over TLS');
        }
        throw new ScramException('no supported mechanism in ' . implode(', ', $offered));
    }

    public function first(): string
    {
        return $this->gs2 . $this->firstBare;
    }

    public function final(string $serverFirst): string
    {
        if (str_starts_with($serverFirst, 'm=')) {
            throw new ScramException('server-first carries an unsupported mandatory extension');
        }
        $attributes = [];
        foreach (explode(',', $serverFirst) as $part) {
            $eq = strpos($part, '=');
            if ($eq !== false && $eq > 0) {
                $attributes[substr($part, 0, $eq)] = substr($part, $eq + 1);
            }
        }
        $nonce = $attributes['r'] ?? '';
        $salt = base64_decode($attributes['s'] ?? '', true);
        $iterations = filter_var($attributes['i'] ?? '', FILTER_VALIDATE_INT);
        if ($nonce === '' || $salt === false || $salt === '' || $iterations === false) {
            throw new ScramException('malformed server-first message');
        }
        if ($iterations < self::MIN_ITERATIONS || $iterations > self::MAX_ITERATIONS) {
            throw new ScramException("iteration count {$iterations} out of range");
        }
        if (!str_starts_with($nonce, $this->nonce) || strlen($nonce) === strlen($this->nonce)) {
            throw new ScramException('server nonce does not extend the client nonce');
        }
        $salted = hash_pbkdf2('sha256', $this->password, $salt, $iterations, 32, true);
        $clientKey = hash_hmac('sha256', 'Client Key', $salted, true);
        $storedKey = hash('sha256', $clientKey, true);
        $withoutProof = 'c=' . base64_encode($this->gs2 . $this->binding) . ',r=' . $nonce;
        $authMessage = $this->firstBare . ',' . $serverFirst . ',' . $withoutProof;
        $signature = hash_hmac('sha256', $authMessage, $storedKey, true);
        $this->serverSignature = hash_hmac('sha256', $authMessage, hash_hmac('sha256', 'Server Key', $salted, true), true);
        return $withoutProof . ',p=' . base64_encode($clientKey ^ $signature);
    }

    public function verify(string $serverFinal): void
    {
        if ($this->serverSignature === null) {
            throw new ScramException('server-final before the client proof');
        }
        if (str_starts_with($serverFinal, 'e=')) {
            throw new ScramException('server error ' . substr($serverFinal, 2));
        }
        if (!str_starts_with($serverFinal, 'v=')) {
            throw new ScramException('malformed server-final message');
        }
        $signature = base64_decode(explode(',', substr($serverFinal, 2), 2)[0], true);
        if ($signature === false || $signature === '' || !hash_equals($this->serverSignature, $signature)) {
            throw new ScramException('server signature mismatch: the server does not know the password');
        }
    }

    /**
     * SASLprep (RFC 4013) as the server applies it: mapping, NFKC, then the
     * prohibited-output, bidirectional and unassigned checks; a password
     * that fails them is used as is (like the server and libpq).
     */
    public static function saslPrep(#[\SensitiveParameter] string $text): string
    {
        return self::saslPrepStrict($text) ?? $text;
    }

    private static function saslPrepStrict(#[\SensitiveParameter] string $text): ?string
    {
        if (!mb_check_encoding($text, 'UTF-8')) {
            return null;
        }
        $mapped = '';
        foreach (mb_str_split($text) as $char) {
            $cp = mb_ord($char);
            if ($cp === 0x00A0 || $cp === 0x1680 || ($cp >= 0x2000 && $cp <= 0x200B) || $cp === 0x202F
                || $cp === 0x205F || $cp === 0x3000) {
                $mapped .= ' ';
            } elseif (!($cp === 0x00AD || $cp === 0x034F || $cp === 0x1806 || ($cp >= 0x180B && $cp <= 0x180D)
                || $cp === 0x200C || $cp === 0x200D || $cp === 0x2060 || ($cp >= 0xFE00 && $cp <= 0xFE0F)
                || $cp === 0xFEFF)) {
                $mapped .= $char;
            }
        }
        $prepared = \Normalizer::normalize($mapped, \Normalizer::FORM_KC);
        if ($prepared === false || $prepared === '') {
            return $prepared === '' ? '' : null;
        }
        $points = array_map('mb_ord', mb_str_split($prepared));
        $randAl = false;
        $l = false;
        foreach ($points as $cp) {
            if (self::prohibited($cp) || self::unassignedIn32($cp)) {
                return null;
            }
            $direction = \IntlChar::charDirection($cp);
            if ($direction === \IntlChar::CHAR_DIRECTION_RIGHT_TO_LEFT
                || $direction === \IntlChar::CHAR_DIRECTION_RIGHT_TO_LEFT_ARABIC) {
                $randAl = true;
            } elseif ($direction === \IntlChar::CHAR_DIRECTION_LEFT_TO_RIGHT) {
                $l = true;
            }
        }
        if ($randAl && ($l || !self::isRandAl($points[0]) || !self::isRandAl($points[count($points) - 1]))) {
            return null;
        }
        return $prepared;
    }

    private static function isRandAl(int $cp): bool
    {
        $direction = \IntlChar::charDirection($cp);
        return $direction === \IntlChar::CHAR_DIRECTION_RIGHT_TO_LEFT
            || $direction === \IntlChar::CHAR_DIRECTION_RIGHT_TO_LEFT_ARABIC;
    }

    /** RFC 3454 tables C.1.2 to C.9 (C.1.1, the ASCII space, is allowed). */
    private static function prohibited(int $r): bool
    {
        return $r < 0x20 || $r === 0x7F
            || ($r >= 0x80 && $r <= 0x9F) || $r === 0x06DD || $r === 0x070F || $r === 0x180E || $r === 0x200C
            || $r === 0x200D || $r === 0x2028 || $r === 0x2029 || ($r >= 0x2060 && $r <= 0x2063)
            || ($r >= 0x206A && $r <= 0x206F) || $r === 0xFEFF || ($r >= 0xFFF9 && $r <= 0xFFFD)
            || ($r >= 0x1D173 && $r <= 0x1D17A)
            || ($r >= 0xE000 && $r <= 0xF8FF) || ($r >= 0xF0000 && $r <= 0xFFFFD) || ($r >= 0x100000 && $r <= 0x10FFFD)
            || ($r >= 0xFDD0 && $r <= 0xFDEF) || ($r & 0xFFFE) === 0xFFFE
            || ($r >= 0xD800 && $r <= 0xDFFF)
            || ($r >= 0x2FF0 && $r <= 0x2FFB)
            || $r === 0x0340 || $r === 0x0341 || $r === 0x200E || $r === 0x200F || ($r >= 0x202A && $r <= 0x202E)
            || $r === 0xE0001 || ($r >= 0xE0020 && $r <= 0xE007F)
            || ($r !== 0x20 && \IntlChar::charType($r) === \IntlChar::CHAR_CATEGORY_SPACE_SEPARATOR);
    }

    /**
     * Approximates RFC 3454 table A.1 (unassigned in Unicode 3.2):
     * unassigned today, or outside the supplementary blocks 3.2 had.
     */
    private static function unassignedIn32(int $r): bool
    {
        if (\IntlChar::charType($r) === \IntlChar::CHAR_CATEGORY_UNASSIGNED) {
            return true;
        }
        if ($r < 0x10000) {
            return false;
        }
        foreach ([[0x10300, 0x1034F], [0x10400, 0x1044F], [0x1D000, 0x1D1FF], [0x1D400, 0x1D7FF],
            [0x20000, 0x2A6DF], [0x2F800, 0x2FA1F], [0xE0000, 0xE007F], [0xF0000, 0x10FFFF]] as [$low, $high]) {
            if ($r >= $low && $r <= $high) {
                return false;
            }
        }
        return true;
    }

    /**
     * Channel binding data of the server certificate (PEM or DER): its hash
     * with the hash of its signature algorithm, null when undefined.
     */
    public static function tlsServerEndPoint(\OpenSSLCertificate $certificate): ?string
    {
        $parsed = openssl_x509_parse($certificate);
        $signature = strtolower((string) ($parsed['signatureTypeSN'] ?? ''));
        $hash = match (true) {
            str_contains($signature, 'sha384') => 'sha384',
            str_contains($signature, 'sha512') => 'sha512',
            str_contains($signature, 'sha256'), str_contains($signature, 'sha1'),
            str_contains($signature, 'md5') => 'sha256',
            default => null,
        };
        if ($hash === null || str_contains($signature, 'pss')) {
            return null;
        }
        if (!openssl_x509_export($certificate, $pem)) {
            return null;
        }
        $der = base64_decode(preg_replace('/-----[^-]+-----|\s+/', '', $pem), true);
        return $der === false ? null : hash($hash, $der, true);
    }
}
