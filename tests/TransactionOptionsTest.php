<?php

declare(strict_types=1);

namespace MiracleDB\Tests;

use MiracleDB\Connection;
use MiracleDB\ConnectionConfig;
use MiracleDB\MiracleDB;
use MiracleDB\QueryException;
use MiracleDB\TransactionOptions;
use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;

/**
 * Transaction contract (docs/guide/sdk-transactions.md) without a server:
 * option validation, the BEGIN text, backoff bounds, savepoint statements and
 * retry decisions, observed on a PDO double that records every statement.
 */
final class TransactionOptionsTest extends TestCase
{
    /** @var list<string> */
    private array $sent = [];

    public function testOptionsAreValidatedAndWriteTheBegin(): void
    {
        self::assertSame('BEGIN', (new TransactionOptions())->beginSql());
        self::assertSame('BEGIN', TransactionOptions::from(null)->beginSql());
        self::assertSame('BEGIN', TransactionOptions::from([])->beginSql());
        self::assertSame(
            'BEGIN ISOLATION LEVEL SERIALIZABLE READ ONLY',
            (new TransactionOptions(isolation: 'serializable', readOnly: true))->beginSql(),
        );
        self::assertSame(
            'BEGIN ISOLATION LEVEL READ COMMITTED',
            TransactionOptions::from(['isolation' => 'READ Committed'])->beginSql(),
        );
        self::assertSame('BEGIN READ ONLY', TransactionOptions::from(['readOnly' => true])->beginSql());
        $options = TransactionOptions::from(['isolation' => TransactionOptions::REPEATABLE_READ, 'retries' => 3]);
        self::assertSame('repeatable read', $options->isolation);
        self::assertSame(3, $options->retries);
        self::assertSame($options, TransactionOptions::from($options));

        foreach ([
            static fn () => new TransactionOptions(isolation: 'snapshot'),
            static fn () => new TransactionOptions(isolation: 'serializable; COMMIT'),
            static fn () => new TransactionOptions(isolation: 'read_committed'),
            static fn () => new TransactionOptions(retries: -1),
            static fn () => TransactionOptions::from(['isolation' => 1]),
            static fn () => TransactionOptions::from(['readOnly' => 'yes']),
            static fn () => TransactionOptions::from(['retries' => '2']),
            static fn () => TransactionOptions::from(['retries' => 1.0]),
            static fn () => TransactionOptions::from(['read_only' => true]),
            static fn () => TransactionOptions::from([0 => 'serializable']),
        ] as $index => $invalid) {
            try {
                $invalid();
                self::fail("invalid options #{$index} accepted");
            } catch (\InvalidArgumentException) {
                self::assertTrue(true);
            }
        }
    }

    public function testBackoffBounds(): void
    {
        self::assertSame(10_000, TransactionOptions::backoffCeilingMicros(0));
        self::assertSame(20_000, TransactionOptions::backoffCeilingMicros(1));
        self::assertSame(160_000, TransactionOptions::backoffCeilingMicros(4));
        self::assertSame(200_000, TransactionOptions::backoffCeilingMicros(5));
        self::assertSame(200_000, TransactionOptions::backoffCeilingMicros(PHP_INT_MAX));
        foreach ([0, 1, 3, 6, 100] as $attempt) {
            for ($i = 0; $i < 200; $i++) {
                $delay = TransactionOptions::backoffMicros($attempt);
                self::assertGreaterThanOrEqual(0, $delay);
                self::assertLessThanOrEqual(TransactionOptions::backoffCeilingMicros($attempt), $delay);
            }
        }
        $this->expectException(\InvalidArgumentException::class);
        TransactionOptions::backoffCeilingMicros(-1);
    }

    public function testSavepointsHaveDistinctNamesAndReleaseInOrder(): void
    {
        $db = $this->db();
        $result = $db->transaction(static fn (MiracleDB $tx) => $tx->savepoint(
            static fn (MiracleDB $tx) => $tx->savepoint(static fn () => 'inner') . '+' . $tx->savepoint(static fn () => 'next'),
        ), ['isolation' => 'serializable']);
        self::assertSame('inner+next', $result);
        self::assertSame([
            'BEGIN ISOLATION LEVEL SERIALIZABLE', 'SAVEPOINT sp_1', 'SAVEPOINT sp_2', 'RELEASE SAVEPOINT sp_2',
            'SAVEPOINT sp_3', 'RELEASE SAVEPOINT sp_3', 'RELEASE SAVEPOINT sp_1', 'COMMIT',
        ], $this->sent);
    }

    public function testFailedSavepointIsRolledBackAndNoLongerFailsTheCommit(): void
    {
        $db = $this->db(fail: static fn (string $sql): ?string => str_starts_with($sql, 'INSERT') ? '23505' : null);
        $original = null;
        $db->transaction(static function (MiracleDB $tx) use (&$original): void {
            try {
                $tx->savepoint(static fn (MiracleDB $tx) => $tx->connection->execute('INSERT INTO t (id) VALUES (1)'));
            } catch (QueryException $e) {
                $original = $e;
            }
        });
        self::assertSame('23505', $original?->sqlState);
        self::assertSame([
            'BEGIN', 'SAVEPOINT sp_1', 'INSERT INTO t (id) VALUES (1)', 'ROLLBACK TO SAVEPOINT sp_1',
            'RELEASE SAVEPOINT sp_1', 'COMMIT',
        ], $this->sent);
    }

    public function testSavepointWhoseRollbackFailsEndsInRollbackWithTheOriginalError(): void
    {
        $db = $this->db(fail: static fn (string $sql): ?string => str_starts_with($sql, 'ROLLBACK TO') ? '08006' : null);
        try {
            $db->transaction(static function (MiracleDB $tx): void {
                try {
                    $tx->savepoint(static function (): void {
                        throw new \RuntimeException('original');
                    });
                } catch (\RuntimeException $e) {
                    self::assertSame('original', $e->getMessage());
                }
            });
            self::fail('a transaction whose savepoint rollback failed must not commit');
        } catch (QueryException $e) {
            self::assertSame('25P02', $e->sqlState);
        }
        self::assertSame(['BEGIN', 'SAVEPOINT sp_1', 'ROLLBACK TO SAVEPOINT sp_1', 'ROLLBACK'], $this->sent);
    }

    public function testSavepointOutsideTransactionIsRefused(): void
    {
        $this->expectException(\LogicException::class);
        $this->db()->savepoint(static fn () => null);
    }

    public function testRawSavepointSqlStaysRefused(): void
    {
        $db = $this->db();
        $db->transaction(static function (MiracleDB $tx): void {
            foreach (['SAVEPOINT x', 'RELEASE SAVEPOINT x', 'ROLLBACK TO SAVEPOINT x', 'COMMIT'] as $sql) {
                try {
                    $tx->connection->execute($sql);
                    self::fail("{$sql} accepted");
                } catch (QueryException $e) {
                    self::assertStringContainsString('managed by the SDK', $e->getMessage());
                }
            }
        });
        self::assertSame(['BEGIN', 'COMMIT'], $this->sent);
    }

    public function testCommitConflictIsRetriedAfterRollbackThenReported(): void
    {
        $commits = 0;
        $db = $this->db(fail: static function (string $sql) use (&$commits): ?string {
            return $sql === 'COMMIT' && ++$commits <= 2 ? '40001' : null;
        });
        $runs = 0;
        self::assertSame('ok', $db->transaction(static function () use (&$runs): string {
            $runs++;
            return 'ok';
        }, ['retries' => 2]));
        self::assertSame(3, $runs);
        self::assertSame(['BEGIN', 'COMMIT', 'ROLLBACK', 'BEGIN', 'COMMIT', 'ROLLBACK', 'BEGIN', 'COMMIT'], $this->sent);

        $commits = 0;
        $runs = 0;
        $this->sent = [];
        try {
            $db->transaction(static function () use (&$runs): void {
                $runs++;
            }, ['retries' => 1]);
            self::fail('exhausted retries must report the last error');
        } catch (QueryException $e) {
            self::assertSame('40001', $e->sqlState);
        }
        self::assertSame(2, $runs);
    }

    public function testConflictWhoseRollbackFailsIsNotRetried(): void
    {
        // The session may still be inside the failed transaction: a second
        // BEGIN must not be sent, and the original 40001 is reported.
        $db = $this->db(fail: static fn (string $sql): ?string => match ($sql) {
            'COMMIT' => '40001',
            'ROLLBACK' => '08006',
            default => null,
        });
        $runs = 0;
        try {
            $db->transaction(static function () use (&$runs): void {
                $runs++;
            }, ['retries' => 2]);
            self::fail('conflict reported success');
        } catch (QueryException $e) {
            self::assertSame('40001', $e->sqlState);
        }
        self::assertSame(1, $runs);
        self::assertSame(['BEGIN', 'COMMIT', 'ROLLBACK'], $this->sent);
    }

    public function testDeadlockInAStatementIsRetried(): void
    {
        $updates = 0;
        $db = $this->db(fail: static function (string $sql) use (&$updates): ?string {
            return str_starts_with($sql, 'UPDATE') && ++$updates === 1 ? '40P01' : null;
        });
        $db->transaction(static fn (MiracleDB $tx) => $tx->connection->execute('UPDATE t SET a = 1'), ['retries' => 1]);
        self::assertSame(['BEGIN', 'UPDATE t SET a = 1', 'ROLLBACK', 'BEGIN', 'UPDATE t SET a = 1', 'COMMIT'], $this->sent);
    }

    public function testNotRetried(): void
    {
        // Unique violation, commit without SQLSTATE (outcome unknown), and an
        // application exception: one attempt each, even with retries.
        foreach (['23505', ''] as $state) {
            $this->sent = [];
            $db = $this->db(fail: static fn (string $sql): ?string => $sql === 'COMMIT' ? $state : null);
            $runs = 0;
            try {
                $db->transaction(static function () use (&$runs): void {
                    $runs++;
                }, ['retries' => 3]);
                self::fail('commit failure not reported');
            } catch (QueryException $e) {
                self::assertSame($state === '' ? null : $state, $e->sqlState);
            }
            self::assertSame(1, $runs, $state);
        }
        $runs = 0;
        try {
            $this->db()->transaction(static function () use (&$runs): void {
                $runs++;
                throw new \RuntimeException('40001');
            }, ['retries' => 3]);
        } catch (\RuntimeException) {
        }
        self::assertSame(1, $runs);
    }

    /**
     * A MiracleDB over a PDO double: every prepared statement is recorded;
     * `$fail` returns the SQLSTATE a statement fails with ('' = none), or null.
     *
     * @param (callable(string): ?string)|null $fail
     */
    private function db(?callable $fail = null): MiracleDB
    {
        $this->sent = [];
        $pdo = $this->createMock(PDO::class);
        $pdo->method('prepare')->willReturnCallback(function (string $sql) use ($fail): \PDOStatement {
            $this->sent[] = $sql;
            $state = $fail === null ? null : $fail($sql);
            $stmt = $this->createMock(\PDOStatement::class);
            $stmt->method('rowCount')->willReturn(0);
            $stmt->method('fetchAll')->willReturn([]);
            if ($state === null) {
                $stmt->method('execute')->willReturn(true);
            } else {
                $error = new PDOException("SQLSTATE[{$state}]: failure");
                if ($state !== '') {
                    $error->errorInfo = [$state, 7, 'failure'];
                }
                $stmt->method('execute')->willThrowException($error);
            }
            return $stmt;
        });
        return new MiracleDB(new Connection(new ConnectionConfig(), $pdo));
    }
}
