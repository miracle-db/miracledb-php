<?php

declare(strict_types=1);

namespace MiracleDB\Tests;

use MiracleDB\Connection;
use MiracleDB\ConnectionConfig;
use MiracleDB\MiracleDB;
use MiracleDB\QueryException;
use MiracleDB\TransactionOptions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The seven real-server tests of the transaction contract
 * (docs/guide/sdk-transactions.md), over PDO pgsql and the native protocol.
 * Needs MDB_SERVER_BIN (skipped without it, failed with MDB_REQUIRE_E2E=1).
 */
final class TransactionE2ETest extends TestCase
{
    private const SCHEMA = <<<'YAML'
version: 1
entities:
  ledger:
    fields:
      id: { type: string, primary: true, required: true }
      balance: { type: int64 }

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
        $dir = sys_get_temp_dir() . '/mdb-php-tx-' . bin2hex(random_bytes(4));
        mkdir($dir);
        file_put_contents($dir . '/schema.yaml', self::SCHEMA);
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        self::$nativePort = (int) substr(strrchr(stream_socket_get_name($probe, false), ':'), 1);
        fclose($probe);
        $command = [$bin, 'serve', '--host', '127.0.0.1', '--port', '0', '--native-port', (string) self::$nativePort,
            '--data', $dir . '/data/wal.log', '--schema', $dir . '/schema.yaml', '--calibration', 'report'];
        // A fatal error skips tearDownAfterClass: stop the server anyway.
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

    private static function insert(MiracleDB $db, string $id, int $balance = 0): void
    {
        $db->connection->execute('INSERT INTO ledger (id, balance) VALUES (?, ?)', [$id, $balance]);
    }

    /** @return list<string> */
    private static function ids(MiracleDB $db, string $prefix): array
    {
        return array_column(
            $db->connection->query('SELECT id FROM ledger WHERE id LIKE ? ORDER BY id', [$prefix . '%']),
            'id',
        );
    }

    private static function balance(MiracleDB $db, string $id): int
    {
        return (int) $db->connection->query('SELECT balance FROM ledger WHERE id = ?', [$id])[0]['balance'];
    }

    private static function bump(MiracleDB $db, string $id, int $by): void
    {
        $db->connection->execute('UPDATE ledger SET balance = balance + ? WHERE id = ?', [$by, $id]);
    }

    // 1. isolation / readOnly write the BEGIN; a read-only write fails 25006.
    #[DataProvider('protocols')]
    public function testIsolationAndReadOnlyBegin(string $protocol): void
    {
        $db = self::db($protocol);
        $seen = $db->transaction(static fn (MiracleDB $tx): array => [
            array_values($tx->connection->query('SHOW transaction_isolation')[0])[0],
            array_values($tx->connection->query('SHOW transaction_read_only')[0])[0],
        ], new TransactionOptions(isolation: TransactionOptions::SERIALIZABLE, readOnly: true));
        self::assertSame(['serializable', 'on'], $seen);

        $key = "ro-{$protocol}";
        try {
            $db->transaction(static fn (MiracleDB $tx) => self::insert($tx, $key), ['readOnly' => true]);
            self::fail('write accepted in a READ ONLY transaction');
        } catch (QueryException $e) {
            self::assertSame('25006', $e->sqlState);
        }
        self::assertSame([], self::ids($db, $key));

        $db->transaction(static fn (MiracleDB $tx) => self::insert($tx, $key), ['isolation' => 'repeatable read']);
        self::assertSame([$key], self::ids($db, $key));
    }

    // 2. A failing savepoint callback is rolled back; earlier rows commit.
    #[DataProvider('protocols')]
    public function testFailedSavepointIsRolledBack(string $protocol): void
    {
        $db = self::db($protocol);
        $p = "sp2-{$protocol}-";
        $thrown = new \RuntimeException('inner failure');
        $caught = $db->transaction(static function (MiracleDB $tx) use ($p, $thrown): ?\Throwable {
            self::insert($tx, "{$p}a");
            try {
                $tx->savepoint(static function (MiracleDB $tx) use ($p, $thrown): void {
                    self::insert($tx, "{$p}b");
                    throw $thrown;
                });
            } catch (\RuntimeException $e) {
                return $e;
            }
            return null;
        });
        self::assertSame($thrown, $caught);
        self::assertSame(["{$p}a"], self::ids($db, $p));
    }

    // 3. A 23505 inside a savepoint, caught, leaves a transaction that commits.
    #[DataProvider('protocols')]
    public function testCaughtUniqueViolationInSavepointCommits(string $protocol): void
    {
        $db = self::db($protocol);
        $p = "sp3-{$protocol}-";
        self::insert($db, "{$p}dup");
        $state = $db->transaction(static function (MiracleDB $tx) use ($p): ?string {
            self::insert($tx, "{$p}c");
            $state = null;
            try {
                $tx->savepoint(static fn (MiracleDB $tx) => self::insert($tx, "{$p}dup"));
            } catch (QueryException $e) {
                $state = $e->sqlState;
            }
            self::insert($tx, "{$p}d");
            return $state;
        });
        self::assertSame('23505', $state);
        self::assertSame(["{$p}c", "{$p}d", "{$p}dup"], self::ids($db, $p));
    }

    // A statement error the savepoint callback swallowed still fails the
    // savepoint, with that statement's error, and the transaction commits.
    #[DataProvider('protocols')]
    public function testSwallowedErrorInSavepointIsRaised(string $protocol): void
    {
        $db = self::db($protocol);
        $p = "spx-{$protocol}-";
        self::insert($db, "{$p}dup");
        $state = $db->transaction(static function (MiracleDB $tx) use ($p): ?string {
            try {
                $tx->savepoint(static function (MiracleDB $tx) use ($p): void {
                    self::insert($tx, "{$p}gone");
                    try {
                        self::insert($tx, "{$p}dup");
                    } catch (QueryException) {
                        // swallowed on purpose
                    }
                });
            } catch (QueryException $e) {
                self::insert($tx, "{$p}after");
                return $e->sqlState;
            }
            return null;
        });
        self::assertSame('23505', $state);
        self::assertSame(["{$p}after", "{$p}dup"], self::ids($db, $p));
    }

    // 4. Nested savepoints release in order; an inner rollback keeps the outer.
    #[DataProvider('protocols')]
    public function testNestedSavepoints(string $protocol): void
    {
        $db = self::db($protocol);
        $p = "sp4-{$protocol}-";
        $result = $db->transaction(static function (MiracleDB $tx) use ($p): string {
            return $tx->savepoint(static function (MiracleDB $tx) use ($p): string {
                self::insert($tx, "{$p}1");
                $inner = $tx->savepoint(static function (MiracleDB $tx) use ($p): string {
                    self::insert($tx, "{$p}2");
                    return $tx->savepoint(static function (MiracleDB $tx) use ($p): string {
                        self::insert($tx, "{$p}3");
                        return 'deep';
                    });
                });
                try {
                    $tx->savepoint(static function (MiracleDB $tx) use ($p): void {
                        self::insert($tx, "{$p}4");
                        throw new \RuntimeException('undo 4');
                    });
                } catch (\RuntimeException) {
                }
                $tx->savepoint(static fn (MiracleDB $tx) => self::insert($tx, "{$p}5"));
                return $inner;
            });
        });
        self::assertSame('deep', $result);
        self::assertSame(["{$p}1", "{$p}2", "{$p}3", "{$p}5"], self::ids($db, $p));
    }

    /**
     * Runs `$loser` on its own connection; on its first attempt, after it
     * read the row, another connection updates that row and commits, so the
     * loser's own update fails with 40001.
     */
    private static function race(string $protocol, string $key, int|array $options, int &$runs): void
    {
        $loser = self::db($protocol);
        $winner = self::db($protocol);
        $loser->transaction(static function (MiracleDB $tx) use ($winner, $key, &$runs): void {
            $runs++;
            self::balance($tx, $key);
            if ($runs === 1) {
                $winner->transaction(static fn (MiracleDB $w) => self::bump($w, $key, 10));
            }
            self::bump($tx, $key, 1);
        }, is_array($options) ? $options : ['retries' => $options]);
    }

    // 5. Concurrent update with retries: both commit, the loser ran twice.
    #[DataProvider('protocols')]
    public function testConflictIsRetried(string $protocol): void
    {
        $key = "race5-{$protocol}";
        $db = self::db($protocol);
        self::insert($db, $key);
        $runs = 0;
        self::race($protocol, $key, 2, $runs);
        self::assertSame(2, $runs);
        self::assertSame(11, self::balance($db, $key));
    }

    // 6. The same race without retries reports 40001.
    #[DataProvider('protocols')]
    public function testConflictWithoutRetriesReports40001(string $protocol): void
    {
        $key = "race6-{$protocol}";
        $db = self::db($protocol);
        self::insert($db, $key);
        $runs = 0;
        try {
            self::race($protocol, $key, 0, $runs);
            self::fail('conflicting update reported success');
        } catch (QueryException $e) {
            self::assertSame('40001', $e->sqlState);
        }
        self::assertSame(1, $runs);
        self::assertSame(10, self::balance($db, $key));
    }

    // 7. A 23505 is not retried, even with retries: 3.
    #[DataProvider('protocols')]
    public function testUniqueViolationIsNotRetried(string $protocol): void
    {
        $key = "dup7-{$protocol}";
        $db = self::db($protocol);
        self::insert($db, $key);
        $runs = 0;
        try {
            $db->transaction(static function (MiracleDB $tx) use ($key, &$runs): void {
                $runs++;
                self::insert($tx, $key);
            }, ['retries' => 3]);
            self::fail('duplicate key accepted');
        } catch (QueryException $e) {
            self::assertSame('23505', $e->sqlState);
        }
        self::assertSame(1, $runs);
    }
}
