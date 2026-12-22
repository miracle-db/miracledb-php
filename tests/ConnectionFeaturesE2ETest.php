<?php

declare(strict_types=1);

namespace MiracleDB\Tests;

use MiracleDB\Connection;
use MiracleDB\ConnectionConfig;
use MiracleDB\MiracleDB;
use MiracleDB\QueryException;
use MiracleDB\QueryTimeoutException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Connection URLs, timeouts, cancellation and public prepared statements
 * against the real binary (MDB_SERVER_BIN), over both protocols.
 */
final class ConnectionFeaturesE2ETest extends TestCase
{
    private const SCHEMA = <<<'YAML'
version: 1
entities:
  items:
    fields:
      id: { type: string, primary: true, required: true }
      qty: { type: int64 }

YAML;

    /** Long enough for every timeout here; the server cancels it between rows. */
    private const SLOW = 'SELECT count(*) FROM generate_series(1, 5000) a, generate_series(1, 5000) b';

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
        $dir = sys_get_temp_dir() . '/mdb-php-conn-' . bin2hex(random_bytes(4));
        mkdir($dir);
        file_put_contents($dir . '/schema.yaml', self::SCHEMA);
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        self::$nativePort = (int) substr((string) strrchr(stream_socket_get_name($probe, false), ':'), 1);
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

    private static function port(string $protocol): int
    {
        return $protocol === 'native' ? self::$nativePort : self::$pgPort;
    }

    /** @param array<string, mixed> $options */
    private static function connection(string $protocol, array $options = []): Connection
    {
        return new Connection(new ConnectionConfig(...[
            'host' => '127.0.0.1',
            'port' => self::port($protocol),
            'database' => 'app',
            'user' => 'miracle',
            'sslMode' => 'disable',
            'protocol' => $protocol,
            ...$options,
        ]));
    }

    private static function id(string $label): string
    {
        return $label . '-' . bin2hex(random_bytes(4));
    }

    // ------------------------------------------------------------ URLs

    #[Test]
    #[DataProvider('protocols')]
    public function connectsFromAUrl(string $protocol): void
    {
        $port = self::port($protocol);
        foreach (['miracledb', 'postgres', 'postgresql'] as $scheme) {
            $url = "{$scheme}://miracle@127.0.0.1:{$port}/app?sslmode=disable&protocol={$protocol}";
            $db = new MiracleDB($url);
            self::assertEquals([['one' => 1]], $db->connection->query('SELECT 1 AS one'), $scheme);
            self::assertEquals([['one' => 1]], (new Connection($url))->query('SELECT 1 AS one'), $scheme);
        }
    }

    #[Test]
    public function urlOptionsReachTheConnection(): void
    {
        $db = new MiracleDB(
            'miracledb://miracle@127.0.0.1:' . self::$nativePort
            . '/app?protocol=native&sslmode=disable&statementTimeoutMillis=200&connectionTimeoutMillis=5000',
        );
        $this->expectException(QueryTimeoutException::class);
        $db->connection->query(self::SLOW);
    }

    // ------------------------------------------------------------ timeouts

    #[Test]
    #[DataProvider('protocols')]
    public function serverStatementTimeoutCancelsWith57014(string $protocol): void
    {
        $connection = self::connection($protocol, ['serverStatementTimeoutMillis' => 200]);
        $started = microtime(true);
        try {
            $connection->query(self::SLOW);
            self::fail('slow statement not cancelled');
        } catch (QueryException $e) {
            self::assertNotInstanceOf(QueryTimeoutException::class, $e);
            self::assertSame('57014', $e->sqlState);
            self::assertLessThan(5.0, microtime(true) - $started);
        }
        // Per connection, kept for the next statements.
        self::assertEquals([['one' => 1]], $connection->query('SELECT 1 AS one'));
        try {
            $connection->query(self::SLOW);
            self::fail('second slow statement not cancelled');
        } catch (QueryException $e) {
            self::assertSame('57014', $e->sqlState);
        }
    }

    #[Test]
    public function serverStatementTimeoutLeavesFastStatementsAlone(): void
    {
        foreach (['postgres', 'native'] as $protocol) {
            $connection = self::connection($protocol, ['serverStatementTimeoutMillis' => 60_000]);
            self::assertEquals([['n' => 3]], $connection->query('SELECT count(*) AS n FROM generate_series(1, 3)'));
        }
    }

    #[Test]
    public function nativeStatementTimeoutCancelsOnTheServerAndKeepsTheConnection(): void
    {
        $connection = self::connection('native', ['statementTimeoutMillis' => 200]);
        $started = microtime(true);
        try {
            $connection->query(self::SLOW);
            self::fail('slow statement not timed out');
        } catch (QueryTimeoutException $e) {
            self::assertSame('57014', $e->sqlState);
            self::assertFalse($e->connectionClosed);
            self::assertSame(self::SLOW, $e->sql);
            self::assertLessThan(5.0, microtime(true) - $started);
        }
        self::assertEquals([['one' => 1]], $connection->query('SELECT 1 AS one'));
    }

    #[Test]
    public function nativeStatementTimeoutInsideATransactionRollsItBack(): void
    {
        $db = new MiracleDB(self::connection('native', ['statementTimeoutMillis' => 200]));
        $id = self::id('tx-timeout');
        try {
            $db->transaction(function (MiracleDB $tx) use ($id): void {
                $tx->entity('items')->insert(['id' => $id, 'qty' => 1]);
                $tx->connection->query(self::SLOW);
            });
            self::fail('slow statement not timed out');
        } catch (QueryTimeoutException $e) {
            self::assertSame('57014', $e->sqlState);
        }
        self::assertSame([], $db->connection->query('SELECT id FROM items WHERE id = ?', [$id]));
    }

    // ------------------------------------------------------------ prepared statements

    #[Test]
    #[DataProvider('protocols')]
    public function preparedStatementsRunManyTimes(string $protocol): void
    {
        $db = new MiracleDB(self::connection($protocol));
        $prefix = self::id('prep');
        $insert = $db->prepare('INSERT INTO items (id, qty) VALUES (?, ?)');
        for ($i = 1; $i <= 3; $i++) {
            self::assertSame(1, $insert->execute(["{$prefix}-{$i}", $i * 10]));
        }
        $select = $db->prepare('SELECT id, qty FROM items WHERE id = :id');
        self::assertEquals([['id' => "{$prefix}-2", 'qty' => 20]], $select->query(['id' => "{$prefix}-2"]));
        self::assertEquals([['id' => "{$prefix}-3", 'qty' => 30]], $select->query([':id' => "{$prefix}-3"]));
        self::assertSame([], $select->query(['id' => 'missing']));
        $update = $db->prepare('UPDATE items SET qty = qty + ? WHERE id = ?');
        self::assertSame(1, $update->execute([1, "{$prefix}-1"]));
        self::assertEquals([['qty' => 11]], $db->connection->query('SELECT qty FROM items WHERE id = ?', ["{$prefix}-1"]));

        // Bindings are checked per run, like query().
        try {
            $insert->execute(['only-one']);
            self::fail('wrong parameter count accepted');
        } catch (QueryException) {
            self::addToAssertionCount(1);
        }
        // A server error leaves the statement usable.
        try {
            $insert->execute(["{$prefix}-1", 1]);
            self::fail('duplicate key accepted');
        } catch (QueryException $e) {
            self::assertSame('23505', $e->sqlState);
        }
        self::assertSame(1, $insert->execute(["{$prefix}-4", 40]));

        foreach ([$insert, $select, $update] as $statement) {
            $statement->close();
            $statement->close();
            self::assertTrue($statement->isClosed());
        }
        try {
            $insert->execute(["{$prefix}-5", 50]);
            self::fail('closed statement ran');
        } catch (\LogicException $e) {
            self::assertSame('prepared statement is closed', $e->getMessage());
        }
        self::assertEquals([['n' => 4]], $db->connection->query(
            'SELECT count(*) AS n FROM items WHERE id LIKE ?', ["{$prefix}-%"],
        ));
    }

    #[Test]
    #[DataProvider('protocols')]
    public function preparedStatementsFollowTransactions(string $protocol): void
    {
        $db = new MiracleDB(self::connection($protocol));
        $insert = $db->prepare('INSERT INTO items (id, qty) VALUES (?, ?)');
        $kept = self::id('tx-kept');
        $dropped = self::id('tx-dropped');
        $db->transaction(fn () => $insert->execute([$kept, 1]));
        try {
            $db->transaction(function () use ($insert, $dropped): void {
                $insert->execute([$dropped, 1]);
                throw new \RuntimeException('abort');
            });
        } catch (\RuntimeException) {
        }
        // A failed prepared run the callback swallows still fails the transaction.
        try {
            $db->transaction(function () use ($insert, $kept): void {
                try {
                    $insert->execute([$kept, 2]);
                } catch (QueryException) {
                }
            });
            self::fail('transaction with a failed statement committed');
        } catch (QueryException $e) {
            self::assertSame('25P02', $e->sqlState);
        }
        $rows = $db->connection->query('SELECT id FROM items WHERE id = ? OR id = ?', [$kept, $dropped]);
        self::assertSame([['id' => $kept]], $rows);

        // Transaction control stays the SDK's inside transaction().
        $commit = $db->prepare('COMMIT');
        $this->expectException(QueryException::class);
        $db->transaction(fn () => $commit->execute());
    }

    #[Test]
    public function closeDeallocatesTheServerSideStatement(): void
    {
        // PDO pgsql names its statements pdo_stmt_<n> per connection, from 1.
        $control = self::connection('postgres');
        $control->prepare('SELECT ?::int AS x')->query([1]);
        $kept = $control->prepare('SELECT ?::int AS x');
        $kept->query([1]);
        // Still prepared on the server: DEALLOCATE by its name succeeds.
        self::assertSame(0, $control->pdo()->exec('DEALLOCATE pdo_stmt_00000002'));

        $connection = self::connection('postgres');
        $statement = $connection->prepare('SELECT ?::int AS x');
        self::assertEquals([['x' => 7]], $statement->query([7]));
        self::assertEquals([['x' => 8]], $statement->query([8]));
        // Prepared once: the second run created no second server statement.
        try {
            $connection->pdo()->exec('DEALLOCATE pdo_stmt_00000002');
            self::fail('a second statement was prepared');
        } catch (\PDOException $e) {
            self::assertSame('26000', $e->errorInfo[0] ?? null);
        }
        $statement->close();
        try {
            $connection->pdo()->exec('DEALLOCATE pdo_stmt_00000001');
            self::fail('statement still prepared after close()');
        } catch (\PDOException $e) {
            self::assertSame('26000', $e->errorInfo[0] ?? null);
        }
        self::assertEquals([['one' => 1]], $connection->query('SELECT 1 AS one'));
    }

    #[Test]
    public function nativePreparedStatementsCheckPlaceholdersOnce(): void
    {
        $connection = self::connection('native');
        try {
            $connection->prepare('SELECT ?, :named');
            self::fail('mixed placeholders accepted');
        } catch (QueryException $e) {
            self::assertSame('HY093', $e->sqlState);
        }
    }
}
