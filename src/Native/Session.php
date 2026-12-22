<?php

declare(strict_types=1);

namespace MiracleDB\Native;

use MiracleDB\ConnectionConfig;
use MiracleDB\ConnectionException;
use MiracleDB\QueryException;
use MiracleDB\QueryTimeoutException;

/**
 * One connection over the MiracleDB native protocol (port 7777): TLS per
 * libpq's sslmode (prefer: TLS then clear text, allow: the reverse, require
 * verifies only with a root certificate, verify-ca, verify-full), ALPN
 * miracledb/1, SCRAM-SHA-256(-PLUS), one statement at a time. Server errors
 * are QueryExceptions with the server's SQLSTATE.
 *
 * `connectionTimeoutMillis` bounds the whole connection (every transport
 * attempt, TLS, authentication). `statementTimeoutMillis` bounds each
 * statement from its call: on expiry CANCEL is sent for its stream and its
 * answer drained (up to CANCEL_DRAIN_SECONDS, otherwise the connection is
 * closed), so the next statement starts on a clean stream.
 *
 * @internal
 */
final class Session
{
    private const ALPN = 'miracledb/1';
    private const PRE_AUTH_MAX_FRAME = 16384;
    private const MAX_FRAME = 268435456;

    private const HELLO = 0x01;
    private const AUTH = 0x02;
    private const AUTH_RESPONSE = 0x03;
    private const QUERY_SQL = 0x10;
    private const CANCEL = 0x20;
    private const GOODBYE = 0x22;
    private const HELLO_ACK = 0x81;
    private const AUTH_CONTINUE = 0x82;
    private const AUTH_OK = 0x83;
    private const READY = 0x84;
    private const COLUMNS = 0x90;
    private const ROWS = 0x91;
    private const COMPLETE = 0x92;
    private const ERROR = 0x93;
    private const NOTIFY = 0x95;

    /** After CANCEL, how long the statement's answer may take before the connection is closed. */
    private const CANCEL_DRAIN_SECONDS = 10.0;
    /** "No timeout" for stream reads: one year. */
    private const NO_TIMEOUT_SECONDS = 31536000;

    /** @var resource */
    private $socket;
    private int $maxFrame = self::PRE_AUTH_MAX_FRAME;
    private int $nextStream = 1;
    private bool $closed = false;
    /** Bytes read but not yet consumed as a whole frame. */
    private string $inbox = '';
    private int $statementTimeoutMillis = 0;
    /** @var list<array{channel: string, payload: string, pid: int}> NOTIFY frames not yet taken. */
    private array $notifications = [];

    /** @param resource $socket */
    private function __construct($socket)
    {
        $this->socket = $socket;
    }

    public static function connect(ConnectionConfig $config): self
    {
        $deadline = $config->connectionTimeoutMillis > 0
            ? microtime(true) + $config->connectionTimeoutMillis / 1000
            : null;
        $session = self::connectWithin($config, $deadline);
        $session->statementTimeoutMillis = $config->statementTimeoutMillis;
        return $session;
    }

    private static function timeoutError(ConnectionConfig $config, ?\Throwable $previous): ConnectionException
    {
        return new ConnectionException(
            "failed to connect to MiracleDB at {$config->host}:{$config->port}: "
            . "connection timeout after {$config->connectionTimeoutMillis} ms",
            previous: $previous,
        );
    }

    /**
     * The deadline has passed (a socket timeout set to the time left can
     * fire a few microseconds early).
     */
    private static function expired(?float $deadline): bool
    {
        return $deadline !== null && microtime(true) >= $deadline - 0.005;
    }

    private static function connectWithin(ConnectionConfig $config, ?float $deadline): self
    {
        $order = match ($config->sslMode ?? 'prefer') {
            'disable' => [false],
            'allow' => [false, true],
            'prefer' => [true, false],
            'require', 'verify-ca', 'verify-full' => [true],
            default => throw new \InvalidArgumentException("invalid sslMode {$config->sslMode}"),
        };
        $last = null;
        foreach ($order as $tls) {
            if (!$tls && !self::isLoopback($config->host)) {
                // The server refuses clear text off loopback; refusing here
                // keeps the user name and SCRAM away from a peer posing as it.
                $last ??= new ConnectionException(
                    'the native protocol requires TLS (sslMode) outside loopback addresses',
                );
                continue;
            }
            if (self::expired($deadline)) {
                throw self::timeoutError($config, $last);
            }
            try {
                return self::open($config, $tls, $deadline);
            } catch (ScramException $e) {
                // The server failed to prove it knows the password: final,
                // never retried in clear text.
                throw new ConnectionException(
                    "failed to connect to MiracleDB at {$config->host}:{$config->port}: " . $e->getMessage(),
                    previous: $e,
                );
            } catch (QueryException $e) {
                // Refused by the server itself (wrong password…): final,
                // except "TLS required" which lets the next transport try.
                if ($e->sqlState !== '28000') {
                    throw new ConnectionException(
                        "failed to connect to MiracleDB at {$config->host}:{$config->port}: " . $e->getMessage(),
                        previous: $e,
                    );
                }
                $last = $e;
            } catch (\Throwable $e) {
                if ($e instanceof TimeoutException || self::expired($deadline)) {
                    // The deadline is shared: no other transport is tried.
                    throw self::timeoutError($config, $e);
                }
                $last = $e;
            }
        }
        if ($last instanceof ConnectionException) {
            throw $last;
        }
        throw new ConnectionException(
            "failed to connect to MiracleDB at {$config->host}:{$config->port}: " . ($last?->getMessage() ?? 'unknown error'),
            previous: $last,
        );
    }

    public static function isLoopback(string $host): bool
    {
        if ($host === 'localhost') {
            return true;
        }
        $bare = trim($host, '[]');
        if (filter_var($bare, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            return str_starts_with($bare, '127.');
        }
        if (filter_var($bare, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
            $packed = inet_pton($bare);
            return $packed === inet_pton('::1')
                || (str_starts_with(bin2hex($packed), '00000000000000000000ffff7f'));
        }
        return false;
    }

    private static function open(ConnectionConfig $config, bool $tls, ?float $deadline): self
    {
        $mode = $config->sslMode ?? 'prefer';
        $timeout = $deadline === null ? (float) self::NO_TIMEOUT_SECONDS : max(0.001, $deadline - microtime(true));
        $address = (str_contains($config->host, ':') ? "[{$config->host}]" : $config->host) . ':' . $config->port;
        $root = $config->sslRootCert;
        $verify = $mode === 'verify-ca' || $mode === 'verify-full' || ($mode === 'require' && $root !== null);
        if ($tls && ($mode === 'verify-ca' || $mode === 'verify-full') && $root === null) {
            // Like libpq: a verified mode needs its root certificate (the
            // system store would accept any public CA's certificate).
            throw new ConnectionException("sslMode={$mode} needs sslRootCert");
        }
        $ssl = [
            'verify_peer' => $verify,
            'verify_peer_name' => $mode === 'verify-full',
            'allow_self_signed' => false,
            'peer_name' => $config->host,
            'SNI_enabled' => filter_var($config->host, FILTER_VALIDATE_IP) === false,
            'alpn_protocols' => self::ALPN,
            'capture_peer_cert' => true,
            'crypto_method' => STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT,
        ];
        if ($verify && $root !== null) {
            $ssl['cafile'] = $root;
        }
        // Keepalive like libpq: a dead peer does not block a read forever.
        $context = stream_context_create(['ssl' => $ssl, 'socket' => ['tcp_nodelay' => true, 'so_keepalive' => true]]);
        $socket = @stream_socket_client("tcp://{$address}", $errno, $error, $timeout, STREAM_CLIENT_CONNECT, $context);
        if ($socket === false) {
            throw new ConnectionException("connection to {$address} failed: {$error}");
        }
        self::armTimeout($socket, $deadline);
        $binding = null;
        if ($tls) {
            if (@stream_socket_enable_crypto($socket, true, $ssl['crypto_method']) !== true) {
                fclose($socket);
                throw new ConnectionException('TLS handshake failed: ' . (error_get_last()['message'] ?? 'unknown'));
            }
            $meta = stream_get_meta_data($socket);
            if (($meta['crypto']['alpn_protocol'] ?? null) !== self::ALPN) {
                fclose($socket);
                throw new ConnectionException('the server did not negotiate ALPN ' . self::ALPN);
            }
            $certificate = stream_context_get_params($socket)['options']['ssl']['peer_certificate'] ?? null;
            if ($certificate instanceof \OpenSSLCertificate) {
                $binding = Scram::tlsServerEndPoint($certificate);
            }
        }
        $session = new self($socket);
        try {
            $session->handshake($config, $binding, $tls, $deadline);
        } catch (\Throwable $e) {
            if (is_resource($socket)) {
                fclose($socket);
            }
            throw $e;
        }
        stream_set_timeout($socket, self::NO_TIMEOUT_SECONDS);
        return $session;
    }

    /**
     * Read timeout of the next socket operation: what is left before the
     * deadline, or none. Returns false when the deadline has passed.
     *
     * @param resource $socket
     */
    private static function armTimeout($socket, ?float $deadline): bool
    {
        if ($deadline === null) {
            stream_set_timeout($socket, self::NO_TIMEOUT_SECONDS);
            return true;
        }
        $left = $deadline - microtime(true);
        if ($left <= 0) {
            return false;
        }
        $seconds = (int) floor($left);
        stream_set_timeout($socket, $seconds, max(1, (int) (($left - $seconds) * 1_000_000)));
        return true;
    }

    private function send(int $kind, int $stream, mixed $body): void
    {
        $frame = Cbor::frame($kind, $stream, $body);
        if (strlen($frame) - 4 > $this->maxFrame) {
            // Refused before sending: the connection stays usable.
            throw new QueryException(
                sprintf('SQLSTATE[54000]: statement of %d bytes exceeds the %d-byte frame limit', strlen($frame), $this->maxFrame),
                sqlState: '54000',
            );
        }
        // Writes are not bounded by the statement deadline: a read may
        // have left a short timeout on the socket, which would fail a large
        // write that the server drains normally.
        stream_set_timeout($this->socket, self::NO_TIMEOUT_SECONDS);
        $written = 0;
        while ($written < strlen($frame)) {
            $chunk = @fwrite($this->socket, substr($frame, $written));
            if ($chunk === false || $chunk === 0) {
                $this->closeSocket();
                throw new ConnectionException('writing to the server failed');
            }
            $written += $chunk;
        }
    }

    /**
     * Buffers at least `$length` bytes. False when the deadline passes
     * first: what was read stays buffered, the stream stays in sync.
     */
    private function fill(int $length, ?float $deadline): bool
    {
        while (strlen($this->inbox) < $length) {
            if (!self::armTimeout($this->socket, $deadline)) {
                return false;
            }
            $chunk = fread($this->socket, min(65536, $length - strlen($this->inbox)));
            if ($chunk === false || $chunk === '') {
                $meta = stream_get_meta_data($this->socket);
                if ($meta['timed_out'] && $deadline !== null && !$meta['eof']) {
                    return false;
                }
                $this->closeSocket();
                throw new ConnectionException($meta['timed_out'] ? 'reading from the server timed out'
                    : 'the server closed the connection');
            }
            $this->inbox .= $chunk;
        }
        return true;
    }

    /**
     * Next whole frame, or null when the deadline passes first.
     *
     * @return array{0: int, 1: int, 2: array<string, mixed>}|null
     */
    private function read(?float $deadline = null): ?array
    {
        try {
            if (!$this->fill(4, $deadline)) {
                return null;
            }
            $length = Cbor::frameLength(substr($this->inbox, 0, 4), $this->maxFrame);
            if (!$this->fill(4 + $length, $deadline)) {
                return null;
            }
            $frame = substr($this->inbox, 4, $length);
            $this->inbox = (string) substr($this->inbox, 4 + $length);
            [$kind, $stream, $body] = Cbor::parseFrame($frame);
            $message = Cbor::decode($body);
            if (!is_array($message)) {
                throw new CborException('message body is not a map');
            }
        } catch (CborException $e) {
            // The stream can no longer be trusted.
            $this->closeSocket();
            throw new ConnectionException($e->getMessage(), previous: $e);
        }
        return [$kind, $stream, $message];
    }

    /** @param array<string, mixed> $body */
    private static function serverError(array $body): QueryException
    {
        $text = static fn (string $key): ?string => is_string($body[$key] ?? null) ? $body[$key] : null;
        return new QueryException(
            sprintf('SQLSTATE[%s]: %s: %s', $body['sqlstate'] ?? '', $body['severity'] ?? 'ERROR', $body['message'] ?? ''),
            sqlState: (string) ($body['sqlstate'] ?? ''),
            detail: $text('detail'),
            hint: $text('hint'),
            severity: $text('severity'),
            retryable: is_bool($body['retryable'] ?? null) ? $body['retryable'] : null,
            constraint: $text('constraint'),
            table: $text('table'),
            column: $text('column'),
            serverMessage: $text('message'),
            schema: $text('schema'),
        );
    }

    /** @return array<string, mixed> */
    private function expect(int $kind, ?float $deadline = null): array
    {
        $frame = $this->read($deadline);
        if ($frame === null) {
            throw new TimeoutException('connection timeout');
        }
        [$got, , $body] = $frame;
        if ($got === self::ERROR) {
            throw self::serverError($body);
        }
        if ($got !== $kind) {
            throw new ConnectionException(sprintf('native protocol: expected message 0x%02x, got 0x%02x', $kind, $got));
        }
        return $body;
    }

    private function handshake(ConnectionConfig $config, ?string $binding, bool $tls, ?float $deadline): void
    {
        $this->send(self::HELLO, 0, [
            'magic' => 'MDB',
            'versions' => [1],
            'client' => ['name' => 'miracledb-php', 'version' => '1'],
            'user' => $config->user,
            'database' => $config->database,
        ]);
        $ack = $this->expect(self::HELLO_ACK, $deadline);
        $limit = $ack['limits']['max_frame_bytes'] ?? null;
        if (!is_int($limit) || $limit < self::PRE_AUTH_MAX_FRAME) {
            throw new ConnectionException('native protocol: invalid frame limit');
        }
        $offered = array_values(array_filter($ack['auth'] ?? [], 'is_string'));
        $channelBinding = $config->channelBinding ?? 'prefer';
        $usedPlus = false;
        if ($offered === []) {
            if ($channelBinding === 'require') {
                throw new ConnectionException(
                    'channel binding required, but the server authenticated the client without channel binding',
                );
            }
            self::checkRequireAuth($config->requireAuth, 'none');
        } else {
            self::checkRequireAuth($config->requireAuth, 'scram-sha-256');
            if ($config->password === null || $config->password === '') {
                throw new ConnectionException('the server requires a password');
            }
            $mechanism = Scram::choose($offered, $binding, $channelBinding);
            $scram = new Scram($mechanism, $config->password, $binding,
                $tls && $binding !== null && $channelBinding !== 'disable');
            $this->send(self::AUTH, 0, ['mechanism' => $mechanism, 'data' => new Bytes($scram->first())]);
            $first = $this->expect(self::AUTH_CONTINUE, $deadline);
            $this->send(self::AUTH_RESPONSE, 0, ['data' => new Bytes($scram->final(self::bytes($first['data'] ?? null)))]);
            $last = $this->expect(self::AUTH_OK, $deadline);
            $scram->verify(self::bytes($last['data'] ?? null));
            $usedPlus = $mechanism === Scram::PLUS;
        }
        if ($channelBinding === 'require' && !$usedPlus) {
            throw new ConnectionException('channel binding required but not used');
        }
        $this->expect(self::READY, $deadline);
        $this->maxFrame = min($limit, self::MAX_FRAME);
    }

    private static function checkRequireAuth(?string $requireAuth, string $method): void
    {
        if ($requireAuth === null || $requireAuth === '') {
            return;
        }
        $accepted = [];
        $refused = [];
        foreach (explode(',', $requireAuth) as $item) {
            $item = trim($item);
            if (str_starts_with($item, '!')) {
                $refused[] = substr($item, 1);
            } elseif ($item !== '') {
                $accepted[] = $item;
            }
        }
        if (in_array($method, $refused, true) || ($accepted !== [] && !in_array($method, $accepted, true))) {
            throw new ConnectionException("authentication method {$method} refused by require_auth={$requireAuth}");
        }
    }

    private static function bytes(mixed $value): string
    {
        if ($value instanceof Bytes) {
            return $value->bytes;
        }
        throw new ConnectionException('native protocol: expected bytes');
    }

    /**
     * Runs one statement.
     *
     * @param list<mixed> $params already encoded
     * @return array{columns: list<array{name: string, type: string}>, rows: list<list<mixed>>, tag: string, affected: ?int}
     */
    public function execute(string $sql, array $params): array
    {
        $rows = [];
        $result = $this->run($sql, $params, static function (array $row) use (&$rows): bool {
            $rows[] = $row;
            return true;
        });
        $result['rows'] = $rows;
        return $result;
    }

    /**
     * Runs one statement and hands its rows to `$onRow` one at a time, as
     * each `ROWS` frame is read: only the frame being read is held. When
     * `$onRow` returns false, the rest of the statement's answer is read and
     * discarded (`stopped` is then true) so the next statement starts on a
     * clean stream; if that fails the connection is closed. The time spent
     * in `$onRow` does not count against `statementTimeoutMillis`.
     *
     * @param list<mixed> $params already encoded
     * @param callable(list<mixed>, list<array{name: string, type: string}>): bool $onRow
     * @return array{columns: list<array{name: string, type: string}>, tag: string, affected: ?int, stopped: bool}
     */
    public function stream(string $sql, array $params, callable $onRow): array
    {
        return $this->run($sql, $params, $onRow);
    }

    /**
     * @param list<mixed> $params
     * @param callable(list<mixed>, list<array{name: string, type: string}>): bool $onRow
     * @return array{columns: list<array{name: string, type: string}>, tag: string, affected: ?int, stopped: bool}
     */
    private function run(string $sql, array $params, callable $onRow): array
    {
        if ($this->closed) {
            throw new ConnectionException('the connection is closed');
        }
        $stream = $this->nextStream;
        // Stream ids are increasing: retire the connection before they wrap.
        if ($stream > 0x7FFFFFF0) {
            $this->close();
            throw new ConnectionException('connection exhausted its stream ids; reconnect');
        }
        $this->nextStream += 2;
        $message = ['sql' => $sql];
        if ($params !== []) {
            $message['params'] = $params;
        }
        $deadline = $this->statementTimeoutMillis > 0
            ? microtime(true) + $this->statementTimeoutMillis / 1000
            : null;
        $this->send(self::QUERY_SQL, $stream, $message);
        $columns = [];
        $stopped = false;
        while (true) {
            $frame = $this->read($deadline);
            if ($frame === null) {
                if ($stopped) {
                    // Rows nobody reads any more: not worth a CANCEL.
                    $this->closeSocket();
                    return ['columns' => $columns, 'tag' => '', 'affected' => null, 'stopped' => true];
                }
                $this->cancelAndDrain($stream, $sql);
            }
            [$kind, $from, $body] = $frame;
            if ($from === 0) {
                if ($kind === self::ERROR) {
                    $this->closeSocket();
                    if ($stopped) {
                        return ['columns' => $columns, 'tag' => '', 'affected' => null, 'stopped' => true];
                    }
                    throw self::serverError($body);
                }
                $this->keepNotification($kind, $body);
                continue;
            }
            if ($from !== $stream) {
                continue;
            }
            switch ($kind) {
                case self::COLUMNS:
                    foreach ((array) ($body['columns'] ?? []) as $column) {
                        if (!is_array($column) || !is_string($column['name'] ?? null) || !is_string($column['type'] ?? null)) {
                            $this->closeSocket();
                            throw new ConnectionException('native protocol: malformed column description');
                        }
                        $columns[] = ['name' => $column['name'], 'type' => $column['type']];
                    }
                    break;
                case self::ROWS:
                    if ($stopped) {
                        break;
                    }
                    foreach ((array) ($body['rows'] ?? []) as $row) {
                        if (!is_array($row)) {
                            $this->closeSocket();
                            throw new ConnectionException('native protocol: malformed row');
                        }
                        $started = microtime(true);
                        $more = $onRow($row, $columns);
                        if ($deadline !== null) {
                            $deadline += microtime(true) - $started;
                        }
                        if ($more === false) {
                            $stopped = true;
                            break;
                        }
                    }
                    break;
                case self::COMPLETE:
                    return [
                        'columns' => $columns,
                        'tag' => (string) ($body['tag'] ?? ''),
                        'affected' => isset($body['affected']) ? (int) $body['affected'] : null,
                        'stopped' => $stopped,
                    ];
                case self::ERROR:
                    if ($stopped) {
                        return ['columns' => $columns, 'tag' => '', 'affected' => null, 'stopped' => true];
                    }
                    throw self::serverError($body);
                default:
                    break;
            }
        }
    }

    /**
     * `statementTimeoutMillis` expired: CANCEL the statement, wait for its
     * answer, then report the timeout with what that answer says.
     */
    private function cancelAndDrain(int $stream, string $sql): never
    {
        $limit = $this->statementTimeoutMillis;
        try {
            $this->send(self::CANCEL, 0, ['stream' => $stream]);
        } catch (\Throwable $e) {
            $this->closeSocket();
            throw new QueryTimeoutException(
                "statement timeout after {$limit} ms; sending CANCEL failed, the connection is closed",
                sql: $sql,
                connectionClosed: true,
                previous: $e,
            );
        }
        $deadline = microtime(true) + self::CANCEL_DRAIN_SECONDS;
        while (true) {
            try {
                $frame = $this->read($deadline);
            } catch (ConnectionException $e) {
                throw new QueryTimeoutException(
                    "statement timeout after {$limit} ms; the connection was lost while cancelling",
                    sql: $sql,
                    connectionClosed: true,
                    previous: $e,
                );
            }
            if ($frame === null) {
                $this->closeSocket();
                throw new QueryTimeoutException(
                    "statement timeout after {$limit} ms; the cancelled statement did not finish, the connection is closed",
                    sql: $sql,
                    connectionClosed: true,
                );
            }
            [$kind, $from, $body] = $frame;
            if ($from === 0 && $kind === self::ERROR) {
                $this->closeSocket();
                throw new QueryTimeoutException(
                    "statement timeout after {$limit} ms; the connection is closed",
                    sql: $sql,
                    connectionClosed: true,
                    previous: self::serverError($body),
                );
            }
            if ($from === 0) {
                $this->keepNotification($kind, $body);
            }
            if ($from !== $stream) {
                continue;
            }
            if ($kind === self::COMPLETE) {
                throw new QueryTimeoutException(
                    "statement timeout after {$limit} ms; the statement completed on the server meanwhile",
                    sql: $sql,
                );
            }
            if ($kind === self::ERROR) {
                $error = self::serverError($body);
                throw new QueryTimeoutException(
                    $error->sqlState === '57014'
                        ? "statement timeout after {$limit} ms; cancelled on the server (SQLSTATE 57014)"
                        : "statement timeout after {$limit} ms; the statement failed on the server meanwhile (SQLSTATE {$error->sqlState})",
                    sqlState: $error->sqlState,
                    sql: $sql,
                    previous: $error,
                );
            }
        }
    }

    /** @param array<string, mixed> $body */
    private function keepNotification(int $kind, array $body): void
    {
        if ($kind !== self::NOTIFY) {
            return;
        }
        if (!is_string($body['channel'] ?? null)) {
            $this->closeSocket();
            throw new ConnectionException('native protocol: malformed NOTIFY');
        }
        $this->notifications[] = [
            'channel' => $body['channel'],
            'payload' => is_string($body['payload'] ?? null) ? $body['payload'] : '',
            'pid' => is_int($body['pid'] ?? null) ? $body['pid'] : 0,
        ];
    }

    /**
     * NOTIFY frames received (on stream 0, pushed by the server while the
     * session is idle or read with a statement's answer), oldest first.
     * When none is buffered, reads the socket until one arrives or
     * `$deadline` passes (at least one non-blocking look).
     *
     * @return list<array{channel: string, payload: string, pid: int}>
     */
    public function waitNotifications(float $deadline): array
    {
        if ($this->closed) {
            throw new ConnectionException('the connection is closed');
        }
        $deadline = max($deadline, microtime(true) + 0.001);
        while ($this->notifications === []) {
            $frame = $this->read($deadline);
            if ($frame === null) {
                break;
            }
            [$kind, $from, $body] = $frame;
            if ($from !== 0) {
                // Leftovers of an earlier, already answered stream.
                continue;
            }
            if ($kind === self::ERROR) {
                $this->closeSocket();
                throw self::serverError($body);
            }
            $this->keepNotification($kind, $body);
        }
        return $this->takeNotifications();
    }

    /**
     * NOTIFY frames read so far, oldest first.
     *
     * @return list<array{channel: string, payload: string, pid: int}>
     */
    public function takeNotifications(): array
    {
        $taken = $this->notifications;
        $this->notifications = [];
        return $taken;
    }

    private function closeSocket(): void
    {
        $this->closed = true;
        if (is_resource($this->socket)) {
            fclose($this->socket);
        }
    }

    public function close(): void
    {
        if ($this->closed) {
            return;
        }
        try {
            $this->send(self::GOODBYE, 0, (object) []);
        } catch (\Throwable) {
            // Closing anyway.
        }
        $this->closeSocket();
    }

    public function __destruct()
    {
        $this->close();
    }
}
