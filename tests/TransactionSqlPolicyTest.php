<?php

declare(strict_types=1);

namespace MiracleDB\Tests;

use MiracleDB\Connection;
use MiracleDB\ConnectionConfig;
use MiracleDB\QueryException;
use MiracleDB\TransactionSqlPolicy;
use PDO;
use PHPUnit\Framework\TestCase;

final class TransactionSqlPolicyTest extends TestCase
{
    public function testRefusesTransactionControlSql(): void
    {
        foreach ([
            'COMMIT', 'commit work', 'ROLLBACK', "  -- comment\n BEGIN", '/* x */ END',
            'SAVEPOINT a', 'RELEASE SAVEPOINT a', 'START TRANSACTION', "PREPARE TRANSACTION 'x'",
            'SET TRANSACTION ISOLATION LEVEL SERIALIZABLE', "SET LOCAL transaction_isolation = 'serializable'",
            'SET SESSION CHARACTERISTICS AS TRANSACTION READ ONLY', 'RESET ALL', 'ABORT',
            'UPDATE t SET a = 1; COMMIT', 'SELECT 1;', "SELECT 'open", '/* open',
        ] as $sql) {
            self::assertNotNull(TransactionSqlPolicy::refusal($sql), $sql);
        }
    }

    public function testConnectionRefusesItInsideTransactionWithoutSendingIt(): void
    {
        $pdo = $this->createMock(PDO::class);
        $pdo->expects(self::never())->method('prepare');
        $connection = new Connection(new ConnectionConfig(), $pdo);
        $connection->enterTransaction();
        foreach (['execute', 'query'] as $method) {
            try {
                $connection->{$method}('COMMIT');
                self::fail("{$method} must refuse COMMIT");
            } catch (QueryException $e) {
                self::assertStringContainsString('managed by the SDK', $e->getMessage());
            }
        }
        self::assertSame(0, $connection->failedStatementCount());
    }

    public function testAcceptsApplicationSql(): void
    {
        foreach ([
            "SELECT 'COMMIT; ROLLBACK'", 'INSERT INTO t (a) VALUES ($1)', "UPDATE t SET note = 'it''s; fine'",
            'SELECT $$;COMMIT;$$', "-- COMMIT\nSELECT 1", 'SELECT "commit" FROM t', 'SET search_path = public',
            'SELECT pg_advisory_xact_lock(1)', 'SELECT * FROM t WHERE a = :a AND b = ?',
        ] as $sql) {
            self::assertNull(TransactionSqlPolicy::refusal($sql), $sql);
        }
    }
}
