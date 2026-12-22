<?php

declare(strict_types=1);

/**
 * Scripted MiracleDB native-protocol server for timeout/cancel tests: the
 * cases a real server cannot be made to produce on demand. Prints its port,
 * then serves connections one after the other: HELLO → HELLO_ACK (no auth)
 * → READY, then per QUERY_SQL, by its text:
 *
 * - `stall-then-complete`: waits for CANCEL, then answers COMPLETE;
 * - `stall-then-cancelled`: waits for CANCEL, then answers ERROR 57014;
 * - `stall-then-close`: waits for CANCEL, then closes the connection;
 * - `stall-forever`: waits for CANCEL, then never answers;
 * - `error-with-fields`: ERROR 40001 with detail, hint and retryable;
 * - `notify-then-row`: a NOTIFY frame on stream 0, then one row `x = 1`;
 * - `notify-later`: one row `x = 1`, then 300 ms later (session idle) a
 *   NOTIFY frame on stream 0;
 * - anything else: one row `x = 1`.
 *
 * Usage: php fake_native_server.php (exits when stdin closes).
 */

use MiracleDB\Native\Cbor;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

const HELLO_ACK = 0x81;
const READY = 0x84;
const QUERY_SQL = 0x10;
const CANCEL = 0x20;
const COLUMNS = 0x90;
const ROWS = 0x91;
const COMPLETE = 0x92;
const ERROR = 0x93;
const NOTIFY = 0x95;

$server = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
if ($server === false) {
    fwrite(STDERR, "listen failed: {$error}\n");
    exit(1);
}
fwrite(STDOUT, substr((string) strrchr(stream_socket_get_name($server, false), ':'), 1) . "\n");
fflush(STDOUT);
stream_set_blocking(STDIN, false);

/** @return array{0: int, 1: int, 2: mixed}|null */
function readFrame($socket): ?array
{
    $header = readBytes($socket, 4);
    if ($header === null) {
        return null;
    }
    $payload = readBytes($socket, unpack('N', $header)[1]);
    if ($payload === null) {
        return null;
    }
    [$kind, $stream, $body] = Cbor::parseFrame($payload);
    return [$kind, $stream, Cbor::decode($body)];
}

function readBytes($socket, int $length): ?string
{
    $out = '';
    while (strlen($out) < $length) {
        $chunk = fread($socket, $length - strlen($out));
        if ($chunk === false || $chunk === '') {
            return null;
        }
        $out .= $chunk;
    }
    return $out;
}

function send($socket, int $kind, int $stream, mixed $body): void
{
    @fwrite($socket, Cbor::frame($kind, $stream, $body));
}

function serve($client): void
{
    if (readFrame($client) === null) {
        return;
    }
    send($client, HELLO_ACK, 0, ['version' => 1, 'auth' => [], 'limits' => ['max_frame_bytes' => 1 << 20]]);
    send($client, READY, 0, ['session_id' => 'fake']);
    while (($frame = readFrame($client)) !== null) {
        [$kind, $stream, $body] = $frame;
        if ($kind !== QUERY_SQL) {
            continue;
        }
        $sql = (string) ($body['sql'] ?? '');
        if (str_starts_with($sql, 'stall-')) {
            do {
                $next = readFrame($client);
                if ($next === null) {
                    return;
                }
            } while ($next[0] !== CANCEL);
            match ($sql) {
                'stall-then-complete' => send($client, COMPLETE, $stream, ['tag' => 'INSERT', 'affected' => 1]),
                'stall-then-cancelled' => send($client, ERROR, $stream,
                    ['sqlstate' => '57014', 'severity' => 'ERROR', 'message' => 'canceling statement due to user request']),
                'stall-then-close' => null,
                default => sleep(30),
            };
            if ($sql === 'stall-then-close') {
                return;
            }
            continue;
        }
        if ($sql === 'error-with-fields') {
            send($client, ERROR, $stream, [
                'sqlstate' => '40001', 'severity' => 'ERROR', 'message' => 'could not serialize access',
                'detail' => 'a concurrent transaction updated the row', 'hint' => 'retry the transaction',
                'retryable' => true, 'transaction' => 'idle',
                'constraint' => 'items_pkey', 'table' => 'items', 'column' => 'id', 'schema' => 'public',
            ]);
            continue;
        }
        if ($sql === 'notify-then-row') {
            send($client, NOTIFY, 0, ['channel' => 'jobs', 'payload' => 'p1', 'pid' => 42]);
        }
        send($client, COLUMNS, $stream, ['columns' => [['name' => 'x', 'type' => 'int64', 'nullable' => false]]]);
        send($client, ROWS, $stream, ['rows' => [[1]]]);
        send($client, COMPLETE, $stream, ['tag' => 'SELECT', 'affected' => 1]);
        if ($sql === 'notify-later') {
            usleep(300_000);
            send($client, NOTIFY, 0, ['channel' => 'jobs', 'payload' => 'idle', 'pid' => 7]);
        }
    }
}

while (true) {
    $client = @stream_socket_accept($server, 0.2);
    if ($client !== false) {
        serve($client);
        fclose($client);
    }
    if (feof(STDIN)) {
        exit(0);
    }
}
