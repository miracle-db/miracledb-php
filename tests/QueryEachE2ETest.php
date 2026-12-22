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
 * The real-server tests of the progressive reading contract
 * (docs/guide/sdk-streaming.md), over PDO pgsql and the native protocol.
 * Needs MDB_SERVER_BIN (skipped without it, failed with MDB_REQUIRE_E2E=1).
 */
final class QueryEachE2ETest extends TestCase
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
        $dir = sys_get_temp_dir() . '/mdb-php-each-' . bin2hex(random_bytes(4));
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

    private static function assertUsable(MiracleDB $db): void
    {
        self::assertSame([['one' => 1]], $db->connection->query('SELECT 1 AS one'));
    }

    // 1. 10,000 rows visited in order; columns and row count returned.
    #[DataProvider('protocols')]
    public function testVisitsTenThousandRowsInOrder(string $protocol): void
    {
        $db = self::db($protocol);
        $expected = 1;
        $result = $db->queryEach(
            'SELECT g AS n, g * 2 AS doubled FROM generate_series(1, 10000) g ORDER BY g',
            [],
            static function (array $row) use (&$expected): void {
                self::assertSame(['n' => $expected, 'doubled' => $expected * 2], $row);
                $expected++;
            },
        );
        self::assertSame(10001, $expected);
        self::assertSame(['n', 'doubled'], $result->columns);
        self::assertSame(10000, $result->rowCount);
    }

    // 2. A callback throwing at row 100 stops iteration; its error is the
    // one raised and the connection keeps working.
    #[DataProvider('protocols')]
    public function testCallbackErrorStopsIteration(string $protocol): void
    {
        $db = self::db($protocol);
        // A QueryException of the callback's own, to check it is not
        // counted as a failed statement.
        $thrown = new QueryException('stop at 100', sqlState: 'P0001');
        $visited = 0;
        try {
            $db->queryEach('SELECT g FROM generate_series(1, 10000) g ORDER BY g', [], static function (array $row) use (&$visited, $thrown): void {
                $visited++;
                if ($row['g'] === 100) {
                    throw $thrown;
                }
            });
            self::fail('the callback error was not raised');
        } catch (QueryException $e) {
            self::assertSame($thrown, $e);
        }
        self::assertSame(100, $visited);
        self::assertUsable($db);

        // About 3 MB of rows: several native ROWS frames, several FETCHes,
        // the rest left unread when the callback stops at row 100.
        $visited = 0;
        try {
            $db->queryEach("SELECT g, repeat('x', 300) AS pad FROM generate_series(1, 10000) g ORDER BY g", [], static function (array $row) use (&$visited): void {
                $visited++;
                if ($row['g'] === 100) {
                    throw new \DomainException('stop');
                }
            });
            self::fail('the callback error was not raised');
        } catch (\DomainException) {
        }
        self::assertSame(100, $visited);
        self::assertUsable($db);
        self::assertSame(0, $db->connection->failedStatementCount());

        // The connection is busy while the callback runs.
        try {
            $db->queryEach('SELECT 1 AS a', [], static fn () => $db->connection->query('SELECT 2'));
            self::fail('a nested query was accepted');
        } catch (\LogicException $e) {
            self::assertStringContainsString('busy', $e->getMessage());
        }
        self::assertUsable($db);
    }

    // 3. A database error inside the result carries its SQLSTATE.
    #[DataProvider('protocols')]
    public function testDatabaseErrorInsideResult(string $protocol): void
    {
        $db = self::db($protocol);
        try {
            $db->queryEach('SELECT 100 / (50 - g) AS v FROM generate_series(1, 100) g', [], static fn () => null);
            self::fail('division by zero not raised');
        } catch (QueryException $e) {
            self::assertSame('22012', $e->sqlState);
        }
        self::assertUsable($db);
    }

    // 4. Inside a transaction it sees the transaction's uncommitted writes.
    #[DataProvider('protocols')]
    public function testSeesOwnUncommittedWrites(string $protocol): void
    {
        $db = self::db($protocol);
        $p = "each4-{$protocol}-";
        $other = self::db($protocol);
        $seen = $db->transaction(static function (MiracleDB $tx) use ($p, $other): array {
            $tx->connection->execute('INSERT INTO ledger (id, balance) VALUES (?, ?), (?, ?)', ["{$p}a", 1, "{$p}b", 2]);
            $seen = [];
            $tx->queryEach('SELECT id, balance FROM ledger WHERE id LIKE ? ORDER BY id', [$p . '%'], static function (array $row) use (&$seen): void {
                $seen[] = $row;
            });
            // Not committed yet: invisible from another connection.
            self::assertSame([], $other->connection->query('SELECT id FROM ledger WHERE id LIKE ?', [$p . '%']));
            return $seen;
        });
        self::assertSame([['id' => "{$p}a", 'balance' => 1], ['id' => "{$p}b", 'balance' => 2]], $seen);
        self::assertCount(2, $other->connection->query('SELECT id FROM ledger WHERE id LIKE ?', [$p . '%']));
    }

    // 5. The PHP SDK has no pool: the connection is released once iteration
    // and cleanup end (server cursor closed, next statement accepted), after
    // a success as after each kind of failure.
    #[DataProvider('protocols')]
    public function testConnectionReleasedAfterIteration(string $protocol): void
    {
        $pdo = $protocol === 'postgres' ? self::recordingPdo() : null;
        $db = $pdo !== null ? new MiracleDB(new Connection(new ConnectionConfig(), $pdo)) : self::db($protocol);
        $db->queryEach('SELECT g FROM generate_series(1, 1200) g', [], static fn () => null);
        self::assertCursorClosed($db, $pdo);
        self::assertUsable($db);

        try {
            $db->queryEach('SELECT g FROM generate_series(1, 1200) g', [], static function (): never {
                throw new \DomainException('stop');
            });
        } catch (\DomainException) {
        }
        self::assertCursorClosed($db, $pdo);
        self::assertUsable($db);

        try {
            $db->queryEach('SELECT 1 / 0 AS v', [], static fn () => null);
        } catch (QueryException) {
        }
        self::assertUsable($db);
        $result = $db->queryEach('SELECT 7 AS seven', [], static fn () => null);
        self::assertSame(1, $result->rowCount);
    }

    private static function recordingPdo(): RecordingPgPdo
    {
        return new RecordingPgPdo(
            'pgsql:host=127.0.0.1;port=' . self::$pgPort . ';dbname=app;sslmode=disable',
            'miracle',
            null,
            ConnectionConfig::defaultPdoOptions(),
        );
    }

    private static function assertCursorClosed(MiracleDB $db, ?RecordingPgPdo $pdo): void
    {
        if ($pdo === null) {
            return;
        }
        $declares = array_values(array_filter($pdo->prepared, static fn (string $sql): bool => str_starts_with($sql, 'DECLARE ')));
        self::assertNotEmpty($declares);
        self::assertSame(1, preg_match('/^DECLARE (mdb_each_[0-9a-f]{16}) /', end($declares), $m));
        try {
            $db->connection->execute("CLOSE {$m[1]}");
            self::fail("cursor {$m[1]} was left open");
        } catch (QueryException $e) {
            self::assertSame('34000', $e->sqlState);
        }
    }

    // Parameters are bound, not spliced: queryEach() sees the same values
    // as query(), including an integer compared with a text column.
    #[DataProvider('protocols')]
    public function testSameValuesAsQuery(string $protocol): void
    {
        $db = self::db($protocol);
        $id = $protocol === 'native' ? '4242' : '42';
        if ($db->connection->query('SELECT id FROM ledger WHERE id = ?', [$id]) === []) {
            $db->connection->execute('INSERT INTO ledger (id, balance) VALUES (?, 1)', [$id]);
        }
        foreach (['SELECT ? AS v', 'SELECT ?::text AS v', 'SELECT id, ? AS v FROM ledger ORDER BY id', 'SELECT id FROM ledger WHERE id = ?'] as $sql) {
            foreach ([(int) $id, true, 'x', null] as $value) {
                $label = $sql . ' with ' . var_export($value, true);
                if ($protocol === 'postgres' && $sql === 'SELECT ? AS v') {
                    // query() refuses a bare untyped parameter (0A000); the
                    // server refuses it in a cursor with another SQLSTATE
                    // (08P01): both fail, neither returns a value.
                    self::assertArrayHasKey('error', self::outcome(static fn (): array => $db->connection->query($sql, [$value])), $label);
                    self::assertArrayHasKey('error', self::outcome(static function () use ($db, $sql, $value): array {
                        $db->queryEach($sql, [$value], static fn () => null);
                        return [];
                    }), $label);
                    continue;
                }
                self::assertSame(
                    self::outcome(static fn (): array => $db->connection->query($sql, [$value])),
                    self::outcome(static function () use ($db, $sql, $value): array {
                        $rows = [];
                        $db->queryEach($sql, [$value], static function (array $row) use (&$rows): void {
                            $rows[] = $row;
                        });
                        return $rows;
                    }),
                    $label,
                );
            }
        }
        // The integer matches the text key, as with query().
        $rows = [];
        $db->queryEach('SELECT id FROM ledger WHERE id = ?', [(int) $id], static function (array $row) use (&$rows): void {
            $rows[] = $row;
        });
        self::assertSame([['id' => $id]], $rows);
    }

    /**
     * @param callable(): array<int, array<string, mixed>> $run
     * @return array{rows?: array<int, array<string, mixed>>, error?: ?string}
     */
    private static function outcome(callable $run): array
    {
        try {
            return ['rows' => $run()];
        } catch (QueryException $e) {
            return ['error' => $e->sqlState];
        }
    }

    // Several statements in one text are refused: the second never runs.
    #[DataProvider('protocols')]
    public function testMultipleStatementsRefused(string $protocol): void
    {
        $db = self::db($protocol);
        $id = "each-multi-{$protocol}";
        $db->connection->execute('INSERT INTO ledger (id, balance) VALUES (?, 1)', [$id]);
        try {
            $db->queryEach("SELECT 1 AS a; DELETE FROM ledger WHERE id = '{$id}'", [], static fn () => null);
            self::fail('a multi-statement text was accepted');
        } catch (QueryException) {
        }
        self::assertSame([['id' => $id]], $db->connection->query('SELECT id FROM ledger WHERE id = ?', [$id]));
        self::assertUsable($db);
    }

    // 6. Bound parameters, positional and named, with quotes in text.
    #[DataProvider('protocols')]
    public function testBoundParameters(string $protocol): void
    {
        $db = self::db($protocol);
        $rows = [];
        // Casts as query() needs them over pgwire (PDO sends integers as text).
        $sql = 'SELECT g AS n, ? AS label, ? AS flag FROM generate_series(1, ?::int8) g WHERE g > ?::int8 ORDER BY g';
        $params = ["it's \"quoted\" -- not a comment", true, 5, 2];
        $result = $db->queryEach($sql, $params, static function (array $row) use (&$rows): void {
            $rows[] = $row;
        });
        self::assertSame($db->connection->query($sql, $params), $rows);
        self::assertSame(3, $result->rowCount);
        self::assertSame([3, 4, 5], array_column($rows, 'n'));
        self::assertSame("it's \"quoted\" -- not a comment", $rows[0]['label']);

        $ids = [];
        $p = "each6-{$protocol}-";
        $db->connection->execute('INSERT INTO ledger (id, balance) VALUES (?, ?), (?, ?)', ["{$p}x", -3, "{$p}y", 4]);
        $db->queryEach('SELECT id FROM ledger WHERE id LIKE :prefix AND balance > :min ORDER BY id', ['prefix' => $p . '%', 'min' => -10], static function (array $row) use (&$ids): void {
            $ids[] = $row['id'];
        });
        self::assertSame(["{$p}x", "{$p}y"], $ids);

        // A missing parameter fails as it does with query().
        $missing = 'SELECT id FROM ledger WHERE id = ? OR id = ?';
        $expected = self::outcome(static fn (): array => $db->connection->query($missing, ['a']));
        self::assertArrayHasKey('error', $expected);
        self::assertSame($expected, self::outcome(static function () use ($db, $missing): array {
            $db->queryEach($missing, ['a'], static fn () => null);
            return [];
        }));
        self::assertUsable($db);
    }

    // A missing callback is refused before any SQL is sent.
    #[DataProvider('protocols')]
    public function testMissingCallbackRefused(string $protocol): void
    {
        $db = self::db($protocol);
        $p = "each7-{$protocol}";
        try {
            /** @phpstan-ignore argument.type */
            $db->queryEach('INSERT INTO ledger (id, balance) VALUES (?, 1)', [$p], null);
            self::fail('a null callback was accepted');
        } catch (\TypeError) {
        }
        self::assertSame([], $db->connection->query('SELECT id FROM ledger WHERE id = ?', [$p]));
    }
}

/** Real PDO pgsql, recording the statements it prepares. */
final class RecordingPgPdo extends \PDO
{
    /** @var list<string> */
    public array $prepared = [];

    public function prepare(string $query, array $options = []): \PDOStatement|false
    {
        $this->prepared[] = $query;
        return parent::prepare($query, $options);
    }
}
