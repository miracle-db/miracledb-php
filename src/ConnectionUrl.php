<?php

declare(strict_types=1);

namespace MiracleDB;

/**
 * Parser of `miracledb://` / `postgres://` / `postgresql://` connection
 * URLs into `ConnectionConfig` constructor arguments. Strict: unknown or
 * repeated options, malformed percent-encoding, fragments and extra path
 * segments are refused. Messages name the faulty part, never its value.
 *
 * @internal Use `ConnectionConfig::fromUrl()`.
 */
final class ConnectionUrl
{
    public const SCHEMES = ['miracledb', 'postgres', 'postgresql'];

    /** URL option => `ConnectionConfig` argument. */
    private const OPTIONS = [
        'protocol' => 'protocol',
        'sslmode' => 'sslMode',
        'sslrootcert' => 'sslRootCert',
        'channel_binding' => 'channelBinding',
        'require_auth' => 'requireAuth',
        'connectionTimeoutMillis' => 'connectionTimeoutMillis',
        'statementTimeoutMillis' => 'statementTimeoutMillis',
        'serverStatementTimeoutMillis' => 'serverStatementTimeoutMillis',
        'user' => 'user',
        'password' => 'password',
        'host' => 'host',
        'port' => 'port',
        'database' => 'database',
    ];

    private const INTEGER_OPTIONS = [
        'port', 'connectionTimeoutMillis', 'statementTimeoutMillis', 'serverStatementTimeoutMillis',
    ];

    /**
     * @return array<string, string|int>
     */
    public static function parse(#[\SensitiveParameter] string $url): array
    {
        if (preg_match('/^([A-Za-z][A-Za-z0-9+.-]*):\/\/(.*)$/s', $url, $m) !== 1) {
            throw new \InvalidArgumentException(
                'connection URL must start with miracledb://, postgres:// or postgresql://',
            );
        }
        $scheme = strtolower($m[1]);
        if (!in_array($scheme, self::SCHEMES, true)) {
            throw new \InvalidArgumentException(
                'unsupported connection URL scheme: use miracledb://, postgres:// or postgresql://',
            );
        }
        $rest = $m[2];
        if (str_contains($rest, '#')) {
            throw new \InvalidArgumentException(
                'connection URL must not contain a fragment: percent-encode # as %23',
            );
        }
        if (preg_match('/[\x00-\x20\x7f]/', $rest) === 1) {
            throw new \InvalidArgumentException(
                'connection URL must not contain spaces or control characters: percent-encode them',
            );
        }

        $query = null;
        $question = strpos($rest, '?');
        if ($question !== false) {
            $query = substr($rest, $question + 1);
            $rest = substr($rest, 0, $question);
        }
        $slash = strpos($rest, '/');
        $authority = $slash === false ? $rest : substr($rest, 0, $slash);
        $path = $slash === false ? null : substr($rest, $slash + 1);

        $args = [];
        // The last @ ends the user information: an unencoded @ in the
        // password is still read as part of it.
        $at = strrpos($authority, '@');
        $hostPort = $authority;
        if ($at !== false) {
            $userInfo = substr($authority, 0, $at);
            $hostPort = substr($authority, $at + 1);
            $colon = strpos($userInfo, ':');
            $user = self::decode($colon === false ? $userInfo : substr($userInfo, 0, $colon), 'user');
            if ($user !== '') {
                $args['user'] = $user;
            }
            if ($colon !== false) {
                $args['password'] = self::decode(substr($userInfo, $colon + 1), 'password');
            }
        }

        if (str_starts_with($hostPort, '[')) {
            $close = strpos($hostPort, ']');
            if ($close === false) {
                throw new \InvalidArgumentException('connection URL has an unterminated [IPv6] host');
            }
            $host = substr($hostPort, 1, $close - 1);
            if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false) {
                throw new \InvalidArgumentException('connection URL has an invalid [IPv6] host');
            }
            $after = substr($hostPort, $close + 1);
            if ($after !== '' && !str_starts_with($after, ':')) {
                throw new \InvalidArgumentException('connection URL has an invalid host');
            }
            $port = $after === '' ? '' : substr($after, 1);
        } else {
            $colon = strrpos($hostPort, ':');
            $host = self::decode($colon === false ? $hostPort : substr($hostPort, 0, $colon), 'host');
            $port = $colon === false ? '' : substr($hostPort, $colon + 1);
        }
        if ($host !== '') {
            $args['host'] = $host;
        }
        if ($port !== '') {
            $args['port'] = self::integer($port, 'port');
        }

        if ($path !== null && $path !== '') {
            if (str_contains($path, '/')) {
                throw new \InvalidArgumentException(
                    'connection URL path must be a single database name: percent-encode / as %2F',
                );
            }
            $args['database'] = self::decode($path, 'database');
        }

        if ($query !== null && $query !== '') {
            $seen = [];
            foreach (explode('&', $query) as $pair) {
                if ($pair === '') {
                    continue;
                }
                $equals = strpos($pair, '=');
                if ($equals === false) {
                    throw new \InvalidArgumentException('connection URL option without a value');
                }
                $name = self::decode(substr($pair, 0, $equals), 'option name', true);
                if (!array_key_exists($name, self::OPTIONS)) {
                    throw new \InvalidArgumentException(
                        'unknown connection URL option ' . self::shown($name)
                        . '; accepted: ' . implode(', ', array_keys(self::OPTIONS)),
                    );
                }
                if (isset($seen[$name])) {
                    throw new \InvalidArgumentException("connection URL option {$name} is given twice");
                }
                $seen[$name] = true;
                $value = self::decode(substr($pair, $equals + 1), "option {$name}", true);
                $args[self::OPTIONS[$name]] = in_array($name, self::INTEGER_OPTIONS, true)
                    ? self::integer($value, $name)
                    : $value;
            }
        }

        return $args;
    }

    /**
     * Percent-decoding; in the query `+` is a space, as in the Node SDK's
     * URL parser (`URLSearchParams`).
     */
    private static function decode(#[\SensitiveParameter] string $text, string $part, bool $query = false): string
    {
        if (preg_match('/%(?![0-9A-Fa-f]{2})/', $text) === 1) {
            throw new \InvalidArgumentException("connection URL {$part} has an invalid percent-encoding");
        }
        return $query ? urldecode($text) : rawurldecode($text);
    }

    private static function integer(string $text, string $name): int
    {
        if (preg_match('/^\d{1,10}$/', $text) !== 1 || (int) $text > ConnectionConfig::MAX_MILLIS) {
            throw new \InvalidArgumentException("connection URL {$name} must be a non-negative integer");
        }
        return (int) $text;
    }

    /** An option name as shown in an error: printable, at most 32 characters. */
    private static function shown(string $name): string
    {
        $clean = preg_replace('/[^A-Za-z0-9_.-]/', '?', $name) ?? '';
        return '`' . (strlen($clean) > 32 ? substr($clean, 0, 32) . '…' : $clean) . '`';
    }
}
