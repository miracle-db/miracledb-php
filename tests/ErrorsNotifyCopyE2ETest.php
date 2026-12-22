<?php

declare(strict_types=1);

namespace MiracleDB\Tests;

use MiracleDB\Connection;
use MiracleDB\ConnectionConfig;
use MiracleDB\MiracleDB;
use MiracleDB\Notification;
use MiracleDB\QueryException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The real-server tests of docs/guide/sdk-errors-notify-copy.md, over PDO
 * pgsql and the native protocol. Needs MDB_SERVER_BIN (skipped without it,
 * failed with MDB_REQUIRE_E2E=1).
 */
final class ErrorsNotifyCopyE2ETest extends TestCase
{
    private const SCHEMA = <<<'YAML'
version: 1
entities:
  enc_ledger:
    fields:
      id: { type: string, primary: true, required: true }
      balance: { type: int64 }
  enc_items:
    fields:
      id: { type: int64, primary: true, required: true }
      label: { type: string }
      note: { type: string }

YAML;

    /** @var resource|null */
    private static $server = null;
    private static int $pgPort = 0;
    private static int $nativePort = 0;

    public static function setUpBeforeClass(): void
    {
        $bin = getenv('MDB_SERVER_BIN');
        if ($bin === false || $bin === '') {
            if (getenv('MDB_REQUIRE_E2E') === '1') {
                throw new \RuntimeException('MDB_SERVER_BIN is required (MDB_REQUIRE_E2E=1)');
            }
            return;
        }
        $dir = sys_get_temp_dir() . '/mdb-php-enc-' . bin2hex(random_bytes(4));
        mkdir($dir);
        file_put_contents($dir . '/schema.yaml', self::SCHEMA);
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        self::$nativePort = (int) substr(strrchr(stream_socket_get_name($probe, false), ':'), 1);
        fclose($probe);
        $command = [$bin, 'serve', '--host', '127.0.0.1', '--port', '0', '--native-port', (string) self::$nativePort,
            '--data', $dir . '/data/wal.log', '--schema', $dir . '/schema.yaml', '--calibration', 'report'];
        register_shutdown_function(static function (): void {
            if (is_resource(self::$server)) {
                proc_terminate(self::$server);
            }
        });
        self::$server = proc_open($command, [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['pipe', 'w']], $pipes);
        $native = false;
        $deadline = microtime(true) + 30;
        while (microtime(true) < $deadline && (self::$pgPort === 0 || !$native)) {
            $line = fgets($pipes[2]);
            if ($line === false) {
                break;
            }
            if (!str_contains($line, 'listening on')) {
                continue;
            }
            if (str_contains($line, 'native protocol')) {
                $native = true;
            } elseif (preg_match('/listening on \S*:(\d+)/', $line, $m) === 1) {
                self::$pgPort = (int) $m[1];
            }
        }
        stream_set_blocking($pipes[2], false);
        if (self::$pgPort === 0 || !$native) {
            throw new \RuntimeException('server did not start');
        }
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$server !== null) {
            proc_terminate(self::$server);
            proc_close(self::$server);
            self::$server = null;
        }
    }

    protected function setUp(): void
    {
        if (self::$server === null) {
            self::markTestSkipped('MDB_SERVER_BIN not set');
        }
    }

    /** @return array<string, array{string}> */
    public static function protocols(): array
    {
        return ['postgres' => ['postgres'], 'native' => ['native']];
    }

    private static function db(string $protocol): MiracleDB
    {
        return new MiracleDB(new Connection(new ConnectionConfig(
            host: '127.0.0.1',
            port: $protocol === 'native' ? self::$nativePort : self::$pgPort,
            database: 'app',
            user: 'miracle',
            sslMode: 'disable',
            protocol: $protocol,
        )));
    }

    // 1a. A unique violation: 23505, its fields, not retryable.
    #[DataProvider('protocols')]
    public function testUniqueViolationExposesItsFields(string $protocol): void
    {
        $db = self::db($protocol);
        $id = "dup-{$protocol}";
        $db->connection->execute('INSERT INTO enc_ledger (id, balance) VALUES (?, ?)', [$id, 1]);
        try {
            $db->connection->execute('INSERT INTO enc_ledger (id, balance) VALUES (?, ?)', [$id, 987654]);
            self::fail('duplicate accepted');
        } catch (QueryException $e) {
            self::assertSame('23505', $e->sqlState);
            self::assertSame('ERROR', $e->severity);
            self::assertNotSame('', (string) $e->serverMessage);
            self::assertStringContainsString((string) $e->serverMessage, $e->getMessage());
            self::assertSame("Key (id)=({$id}) already exists.", $e->detail);
            self::assertFalse($e->retryable);
            if ($protocol === 'native') {
                self::assertSame('enc_ledger_pkey', $e->constraint);
                self::assertSame('enc_ledger', $e->table);
                self::assertSame('public', $e->schema);
            } else {
                // PDO does not expose the ErrorResponse fields n / t / s.
                self::assertNull($e->constraint);
                self::assertNull($e->table);
            }
            // The SDK adds no bound value around the server's message.
            self::assertStringNotContainsString('987654', $e->getMessage());
        }
        self::assertSame([['n' => 1]], $db->connection->query('SELECT 1 AS n'));
    }

    // 1b. A serialization failure (row read before it changed) is retryable.
    #[DataProvider('protocols')]
    public function testSerializationFailureIsRetryable(string $protocol): void
    {
        $key = "race-{$protocol}";
        $loser = self::db($protocol);
        $winner = self::db($protocol);
        $loser->connection->execute('INSERT INTO enc_ledger (id, balance) VALUES (?, 0)', [$key]);
        try {
            $loser->transaction(static function (MiracleDB $tx) use ($winner, $key): void {
                $tx->connection->query('SELECT balance FROM enc_ledger WHERE id = ?', [$key]);
                $winner->transaction(static fn (MiracleDB $w) => $w->connection->execute(
                    'UPDATE enc_ledger SET balance = balance + 10 WHERE id = ?',
                    [$key],
                ));
                $tx->connection->execute('UPDATE enc_ledger SET balance = balance + 1 WHERE id = ?', [$key]);
            });
            self::fail('conflicting update reported success');
        } catch (QueryException $e) {
            self::assertSame('40001', $e->sqlState);
            self::assertTrue($e->retryable);
        }
    }

    // 2a. listen + notify from a second connection; unsubscribe stops it.
    #[DataProvider('protocols')]
    public function testListenNotifyAndUnsubscribe(string $protocol): void
    {
        $listener = self::db($protocol);
        $sender = self::db($protocol);
        $channel = "enc_jobs_{$protocol}";
        /** @var list<Notification> $got */
        $got = [];
        $subscription = $listener->listen($channel, static function (Notification $n) use (&$got): void {
            $got[] = $n;
        });
        $payload = "it's\ta \"payload\"\nwith \\ and ; DROP";
        $sender->notify($channel, $payload);
        self::assertSame(1, $listener->waitForNotifications(5000));
        self::assertCount(1, $got);
        self::assertSame($channel, $got[0]->channel);
        self::assertSame($payload, $got[0]->payload);
        self::assertIsInt($got[0]->pid);

        $subscription->unsubscribe();
        self::assertFalse($subscription->isActive());
        $sender->notify($channel, 'after');
        self::assertSame(0, $listener->waitForNotifications(300));
        self::assertCount(1, $got);
        // The connection is still a normal one.
        self::assertSame([['n' => 1]], $listener->connection->query('SELECT 1 AS n'));
    }

    // 2a'. Channel case is kept: "MixCh" and "mixch" are two channels;
    // a notification pushed while the listener is idle is read from its
    // socket by waitForNotifications() (sent by another process meanwhile).
    #[DataProvider('protocols')]
    public function testMixedCaseChannelsAndIdlePush(string $protocol): void
    {
        $listener = self::db($protocol);
        $channel = "MixCh_{$protocol}";
        $got = [];
        $listener->listen($channel, static function (Notification $n) use (&$got): void {
            $got[] = [$n->channel, $n->payload];
        });
        $lower = [];
        $listener->listen(strtolower($channel), static function (Notification $n) use (&$lower): void {
            $lower[] = $n->payload;
        });
        $port = $protocol === 'native' ? self::$nativePort : self::$pgPort;
        $script = sprintf(
            'require %s; usleep(300000); (new MiracleDB\MiracleDB(new MiracleDB\ConnectionConfig(host: "127.0.0.1", port: %d, '
            . 'database: "app", user: "miracle", sslMode: "disable", protocol: %s)))->notify(%s, "pushed");',
            var_export(dirname(__DIR__) . '/vendor/autoload.php', true),
            $port,
            var_export($protocol, true),
            var_export($channel, true),
        );
        $child = proc_open([PHP_BINARY, '-r', $script], [1 => ['file', '/dev/null', 'w'], 2 => ['pipe', 'w']], $pipes);
        $started = microtime(true);
        $delivered = $listener->waitForNotifications(10_000);
        $elapsed = microtime(true) - $started;
        $childErrors = stream_get_contents($pipes[2]);
        fclose($pipes[2]);
        self::assertSame(0, proc_close($child), $childErrors);
        self::assertSame(1, $delivered);
        self::assertSame([[$channel, 'pushed']], $got);
        self::assertGreaterThan(0.2, $elapsed);
        self::assertSame(0, $listener->waitForNotifications(200));
        self::assertSame([], $lower);
    }

    // 2a''. The server bounds pg_notify payloads (8000 bytes).
    #[DataProvider('protocols')]
    public function testOversizedPayloadIs22023(string $protocol): void
    {
        $db = self::db($protocol);
        try {
            $db->notify('enc_big', str_repeat('x', 8001));
            self::fail('8001-byte payload accepted');
        } catch (QueryException $e) {
            self::assertSame('22023', $e->sqlState);
        }
        $db->notify('enc_big', str_repeat('x', 8000));
    }

    // 2b. A notify inside a rolled-back transaction is never delivered;
    // one in a committed transaction is, after COMMIT.
    #[DataProvider('protocols')]
    public function testNotifyFollowsTheTransaction(string $protocol): void
    {
        $listener = self::db($protocol);
        $sender = self::db($protocol);
        $channel = "enc_tx_{$protocol}";
        $got = [];
        $listener->listen($channel, static function (Notification $n) use (&$got): void {
            $got[] = $n->payload;
        });
        try {
            $sender->transaction(static function (MiracleDB $tx) use ($channel): void {
                $tx->notify($channel, 'rolled-back');
                throw new \DomainException('abort');
            });
            self::fail('callback error swallowed');
        } catch (\DomainException) {
        }
        self::assertSame(0, $listener->waitForNotifications(300));
        $sender->transaction(static function (MiracleDB $tx) use ($channel, $listener, &$got): void {
            $tx->notify($channel, 'committed');
            // Not before COMMIT.
            self::assertSame(0, $listener->waitForNotifications(0));
        });
        self::assertSame(1, $listener->waitForNotifications(5000));
        self::assertSame(['committed'], $got);
    }

    // 2c. An invalid channel is refused before any SQL.
    #[DataProvider('protocols')]
    public function testInvalidChannelIsRefused(string $protocol): void
    {
        $db = self::db($protocol);
        foreach (['bad-name', '"quoted"', 'x;UNLISTEN *', str_repeat('c', 64)] as $channel) {
            try {
                $db->listen($channel, static fn () => null);
                self::fail("channel `{$channel}` accepted");
            } catch (\InvalidArgumentException) {
            }
        }
        self::assertSame(0, $db->connection->failedStatementCount());
    }

    /** @return \Generator<int, list<mixed>> */
    private static function rows(int $count, int $from = 0): \Generator
    {
        for ($i = $from; $i < $from + $count; $i++) {
            yield [$i, self::label($i), $i % 7 === 0 ? null : "n\\{$i}\r"];
        }
    }

    private static function label(int $i): string
    {
        return match ($i % 5) {
            0 => "tab\there",
            1 => "line\nbreak",
            2 => 'back\\slash \N',
            3 => '',
            default => "plain {$i} é",
        };
    }

    // 3a. 10,000 rows in with copyFrom, the same values out with copyTo.
    public function testCopyRoundTripsTenThousandRows(): void
    {
        $db = self::db('postgres');
        $db->connection->execute('DELETE FROM enc_items');
        self::assertSame(10_000, $db->copyFrom('enc_items', ['id', 'label', 'note'], self::rows(10_000)));
        $expected = self::rows(10_000);
        $count = $db->copyTo('SELECT id, label, note FROM enc_items ORDER BY id', static function (array $row) use ($expected): void {
            $want = $expected->current();
            $expected->next();
            self::assertSame([(string) $want[0], $want[1], $want[2]], $row);
        });
        self::assertSame(10_000, $count);
        self::assertFalse($expected->valid());

        // A bare table name and a map row keyed by column.
        self::assertSame(1, $db->copyFrom('enc_items', ['id', 'label', 'note'], [['note' => null, 'id' => 20_000, 'label' => 'm']]));
        $total = $db->copyTo('enc_items', static fn (array $row) => null);
        self::assertSame(10_001, $total);
    }

    // 3b. A bad row aborts the whole COPY: the table is unchanged.
    public function testBadRowAbortsTheCopy(): void
    {
        $db = self::db('postgres');
        $db->connection->execute('DELETE FROM enc_items WHERE id >= 30000');
        $before = $db->connection->query('SELECT count(*) AS n FROM enc_items')[0]['n'];
        try {
            $db->copyFrom('enc_items', ['id', 'label', 'note'], [[30_000, 'a', null], ['not-a-number', 'b', null], [30_002, 'c', null]]);
            self::fail('bad row accepted');
        } catch (QueryException $e) {
            self::assertSame('22P02', $e->sqlState);
            self::assertFalse($e->retryable);
        }
        try {
            $db->copyFrom('enc_items', ['id', 'label', 'note'], [[30_010, 'a', null], [30_010, 'dup', null]]);
            self::fail('duplicate key accepted');
        } catch (QueryException $e) {
            self::assertSame('23505', $e->sqlState);
        }
        self::assertSame($before, $db->connection->query('SELECT count(*) AS n FROM enc_items')[0]['n']);
        self::assertSame([], $db->connection->query('SELECT id FROM enc_items WHERE id >= 30000'));
    }

    // 3c. copyTo callback rules: a throwing callback stops, a database error
    // keeps its SQLSTATE, the connection stays usable.
    public function testCopyToCallbackAndErrors(): void
    {
        $db = self::db('postgres');
        $seen = 0;
        try {
            $db->copyTo('SELECT x FROM generate_series(1, 1000) AS g(x)', static function (array $row) use (&$seen): void {
                if (++$seen === 100) {
                    throw new \DomainException('stop at 100');
                }
            });
            self::fail('callback error swallowed');
        } catch (\DomainException $e) {
            self::assertSame('stop at 100', $e->getMessage());
        }
        self::assertSame(100, $seen);
        try {
            $db->copyTo('SELECT 1 / (x - 50) FROM generate_series(1, 100) AS g(x)', static fn () => null);
            self::fail('division by zero not reported');
        } catch (QueryException $e) {
            self::assertSame('22012', $e->sqlState);
        }
        // The connection is busy during the callback.
        try {
            $db->copyTo('SELECT 1', static fn () => $db->connection->query('SELECT 2'));
            self::fail('query from the callback accepted');
        } catch (\LogicException) {
        }
        self::assertSame([['n' => 1]], $db->connection->query('SELECT 1 AS n'));
    }

    // 3c'. COPY FROM inside a transaction follows it.
    public function testCopyFromInsideATransaction(): void
    {
        $db = self::db('postgres');
        $db->connection->execute('DELETE FROM enc_items WHERE id >= 40000');
        try {
            $db->transaction(static function (MiracleDB $tx): void {
                self::assertSame(2, $tx->copyFrom('enc_items', ['id', 'label', 'note'], [[40_000, 'a', null], [40_001, 'b', null]]));
                self::assertCount(2, $tx->connection->query('SELECT id FROM enc_items WHERE id >= 40000'));
                throw new \DomainException('roll back');
            });
        } catch (\DomainException) {
        }
        self::assertSame([], $db->connection->query('SELECT id FROM enc_items WHERE id >= 40000'));
        $db->transaction(static fn (MiracleDB $tx) => $tx->copyFrom('enc_items', ['id', 'label', 'note'], [[40_002, 'c', null]]));
        self::assertSame([['id' => 40_002]], $db->connection->query('SELECT id FROM enc_items WHERE id >= 40000'));
    }

    // 3c''. A row refused by the SDK inside a transaction: COMMIT refused,
    // nothing written; a DateTime goes in with its offset.
    public function testRefusedRowInsideATransactionAndDateTimes(): void
    {
        $db = self::db('postgres');
        $db->connection->execute('DELETE FROM enc_items WHERE id >= 50000');
        try {
            $db->transaction(static function (MiracleDB $tx): void {
                $tx->connection->execute("INSERT INTO enc_items (id, label) VALUES (50000, 'before')");
                try {
                    $tx->copyFrom('enc_items', ['id', 'label', 'note'], [[50_001, 'a', null], ['id' => 50_002, 'label' => 'b']]);
                } catch (\InvalidArgumentException) {
                }
            });
            self::fail('COMMIT accepted after a refused COPY row');
        } catch (QueryException $e) {
            self::assertSame('25P02', $e->sqlState);
        }
        self::assertSame([], $db->connection->query('SELECT id FROM enc_items WHERE id >= 50000'));

        $at = new \DateTimeImmutable('2026-03-04 05:06:07.25', new \DateTimeZone('-05:30'));
        self::assertSame(1, $db->copyFrom('enc_items', ['id', 'label', 'note'], [[50_010, $at, null]]));
        self::assertSame(
            [['label' => '2026-03-04 05:06:07.250000-05:30']],
            $db->connection->query('SELECT label FROM enc_items WHERE id = 50010'),
        );
        self::assertSame([], glob((string) Connection::spoolDirectory() . '/*'));
    }

    // 3d. On native, COPY is 0A000 and nothing is sent.
    public function testCopyOverNativeIs0A000(): void
    {
        $db = self::db('native');
        foreach ([
            fn () => $db->copyFrom('enc_items', ['id'], [[1]]),
            fn () => $db->copyTo('SELECT 1', static fn () => null),
        ] as $call) {
            try {
                $call();
                self::fail('COPY over native accepted');
            } catch (QueryException $e) {
                self::assertSame('0A000', $e->sqlState);
            }
        }
        self::assertSame(0, $db->connection->failedStatementCount());
        self::assertSame([['n' => 1]], $db->connection->query('SELECT 1 AS n'));
    }
}
