<?php

declare(strict_types=1);

namespace MiracleDB\Tests;

use MiracleDB\Connection;
use MiracleDB\ConnectionConfig;
use MiracleDB\MiracleDB;
use MiracleDB\QueryException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Query observability (docs/guide/sdk-observability.md) against the real
 * server, over PDO pgsql and the native protocol. Needs MDB_SERVER_BIN
 * (skipped without it, failed with MDB_REQUIRE_E2E=1).
 */
final class QueryObserverE2ETest extends TestCase
{
    private const SCHEMA = <<<'YAML'
version: 1
entities:
  obs_items:
    fields:
      id: { type: string, primary: true, required: true }
      label: { type: string }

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
        $dir = sys_get_temp_dir() . '/mdb-php-obs-' . bin2hex(random_bytes(4));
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

    /** @param list<array<string, mixed>> $events */
    private static function db(string $protocol, array &$events): MiracleDB
    {
        $config = new ConnectionConfig(
            host: '127.0.0.1',
            port: $protocol === 'native' ? self::$nativePort : self::$pgPort,
            database: 'app',
            user: 'miracle',
            sslMode: 'disable',
            protocol: $protocol,
        );
        return new MiracleDB($config, ['on_query' => static function (array $event) use (&$events): void {
            $events[] = $event;
        }]);
    }

    /**
     * @param list<array<string, mixed>> $events
     * @return array<string, mixed>
     */
    private static function only(array &$events): array
    {
        self::assertCount(1, $events, var_export(array_column($events, 'sql'), true));
        $event = $events[0];
        $events = [];
        return $event;
    }

    /**
     * @param list<array<string, mixed>> $events
     * @return list<string>
     */
    private static function shape(array $events): array
    {
        return array_map(
            static fn (array $e): string => $e['kind'] . ':' . strtok(ltrim($e['sql']), " \n"),
            $events,
        );
    }

    #[DataProvider('protocols')]
    public function testSuccessFailureAndParams(string $protocol): void
    {
        $events = [];
        $db = self::db($protocol, $events);
        $secret = "s3cr3t-{$protocol}";
        self::assertSame(1, $db->connection->execute(
            'INSERT INTO obs_items (id, label) VALUES (?, ?)',
            ["obs-{$protocol}-1", $secret],
        ));
        $insert = self::only($events);
        self::assertSame('query', $insert['kind']);
        self::assertSame(2, $insert['param_count']);
        self::assertSame(1, $insert['row_count']);

        $sql = 'SELECT id, label FROM obs_items WHERE label = ?';
        self::assertCount(1, $db->connection->query($sql, [$secret]));
        $select = self::only($events);
        self::assertSame($sql, $select['sql']);
        self::assertSame(1, $select['param_count']);
        self::assertSame(1, $select['row_count']);
        self::assertNull($select['error']);
        self::assertSame('query', $select['kind']);
        self::assertFalse($select['in_transaction']);
        self::assertGreaterThanOrEqual(0.0, $select['duration_ms']);
        self::assertIsFloat($select['start_time']);
        foreach ([$insert, $select] as $event) {
            self::assertStringNotContainsString($secret, var_export($event, true));
        }

        try {
            $db->connection->query('SELEC 1');
            self::fail('syntax error accepted');
        } catch (QueryException $e) {
            self::assertSame('42601', $e->sqlState);
        }
        $failed = self::only($events);
        self::assertInstanceOf(QueryException::class, $failed['error']);
        self::assertSame('42601', $failed['error']->sqlState);
        self::assertNull($failed['row_count']);

        // Prepared statements report their runs, not the prepare.
        $stmt = $db->prepare('SELECT id FROM obs_items WHERE id = ?');
        self::assertSame([], $events);
        $stmt->query(["obs-{$protocol}-1"]);
        $run = self::only($events);
        self::assertSame('execute', $run['kind']);
        self::assertSame(1, $run['param_count']);
        $stmt->close();
        $events = [];

        // No observer: nothing reported.
        $db->setQueryObserver(null);
        $db->connection->query('SELECT 1 AS one');
        self::assertSame([], $events);
    }

    #[DataProvider('protocols')]
    public function testThrowingObserverLeavesTheQueryAndConnectionUsable(string $protocol): void
    {
        $calls = 0;
        $db = new MiracleDB(new ConnectionConfig(
            host: '127.0.0.1',
            port: $protocol === 'native' ? self::$nativePort : self::$pgPort,
            database: 'app',
            user: 'miracle',
            sslMode: 'disable',
            protocol: $protocol,
        ));
        $db->setQueryObserver(static function () use (&$calls): void {
            $calls++;
            throw new \RuntimeException('observer failure');
        });
        self::assertSame([['one' => 1]], $db->connection->query('SELECT 1 AS one'));
        self::assertSame([['one' => 1]], $db->connection->query('SELECT 1 AS one'));
        self::assertSame(2, $calls);
    }

    #[DataProvider('protocols')]
    public function testTransactionHelperAndSavepoint(string $protocol): void
    {
        $events = [];
        $db = self::db($protocol, $events);
        $db->transaction(static function (MiracleDB $tx): void {
            $tx->connection->query('SELECT id FROM obs_items');
            $tx->savepoint(static fn (MiracleDB $inner) => $inner->connection->query('SELECT 1 AS one'));
        });
        self::assertSame(
            ['transaction:BEGIN', 'query:SELECT', 'transaction:SAVEPOINT', 'query:SELECT',
                'transaction:RELEASE', 'transaction:COMMIT'],
            self::shape($events),
        );
        foreach ($events as $event) {
            self::assertTrue($event['in_transaction']);
        }
        $events = [];
        try {
            $db->transaction(static fn (MiracleDB $tx) => $tx->connection->query('SELEC 1'));
            self::fail('syntax error accepted');
        } catch (QueryException) {
        }
        self::assertSame(['transaction:BEGIN', 'query:SELEC', 'transaction:ROLLBACK'], self::shape($events));
        self::assertNull($events[2]['error']);
        $events = [];
        $db->connection->query('SELECT 1 AS one');
        self::assertFalse(self::only($events)['in_transaction']);
    }

    #[DataProvider('protocols')]
    public function testStreamAndCopy(string $protocol): void
    {
        $events = [];
        $db = self::db($protocol, $events);
        $result = $db->queryEach('SELECT id FROM obs_items', [], static function (): void {
        });
        $stream = self::only($events);
        self::assertSame('stream', $stream['kind']);
        self::assertSame($result->rowCount, $stream['row_count']);

        if ($protocol === 'native') {
            try {
                $db->copyTo('obs_items', static function (): void {
                });
                self::fail('COPY accepted over native');
            } catch (QueryException $e) {
                self::assertSame('0A000', $e->sqlState);
            }
            self::assertSame([], $events, 'a refused COPY sends nothing');
            return;
        }
        self::assertSame(2, $db->copyFrom('obs_items', ['id', 'label'], [["obs-copy-1", 'a'], ["obs-copy-2", 'b']]));
        $copyIn = self::only($events);
        self::assertSame('copy', $copyIn['kind']);
        self::assertSame(2, $copyIn['row_count']);
        self::assertStringStartsWith('COPY ', $copyIn['sql']);
        $copied = $db->copyTo('obs_items', static function (): void {
        });
        $copyOut = self::only($events);
        self::assertSame('copy', $copyOut['kind']);
        self::assertSame($copied, $copyOut['row_count']);
    }

    #[DataProvider('protocols')]
    public function testListenAndUnlistenAreReported(string $protocol): void
    {
        $events = [];
        $db = self::db($protocol, $events);
        $jobs = $db->listen('obs_jobs', static function (): void {
        });
        $again = $db->listen('obs_jobs', static function (): void {
        });
        $jobs->unsubscribe();
        $again->unsubscribe();
        self::assertSame(['query:LISTEN "obs_jobs"', 'query:UNLISTEN "obs_jobs"'], array_map(
            static fn (array $e): string => $e['kind'] . ':' . $e['sql'],
            $events,
        ));
        foreach ($events as $event) {
            self::assertFalse($event['in_transaction']);
            self::assertNull($event['error']);
            self::assertNull($event['row_count']);
        }
    }

    public function testUnknownOptionIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Connection::observerOption(['onQuery' => 'strlen']);
    }
}
