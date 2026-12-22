<?php

declare(strict_types=1);

namespace MiracleDB\Tests;

use MiracleDB\Connection;
use MiracleDB\MalformedResponseException;
use MiracleDB\MiracleDB;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class MiracleDBTest extends TestCase
{
    #[Test]
    public function globalFindUsesBoundParameterAndMapsOccurrences(): void
    {
        $connection = new FakeMiracleConnection(queryRows: [
            ['entity' => 'customers', 'field' => 'token', 'primary_key' => 'c-001'],
            ['entity' => 'payments', 'field' => 'metadata#/token', 'primary_key' => 'p-009'],
        ]);
        $db = new MiracleDB($connection);

        $rows = $db->find("a;b'--");

        self::assertCount(2, $rows);
        self::assertSame('customers', $rows[0]->entity);
        self::assertSame('token', $rows[0]->field);
        self::assertSame('c-001', $rows[0]->primaryKey);
        self::assertSame('payments', $rows[1]->entity);
        self::assertSame('metadata#/token', $rows[1]->field);
        self::assertSame('p-009', $rows[1]->primaryKey);
        self::assertSame([
            [
                'sql' => 'FIND VALUE ?',
                'params' => ["a;b'--"],
            ],
        ], $connection->queries);
    }

    #[Test]
    public function globalFindReturnsEmptyList(): void
    {
        $connection = new FakeMiracleConnection(queryRows: []);
        $db = new MiracleDB($connection);

        self::assertSame([], $db->find('missing'));
        self::assertSame([
            ['sql' => 'FIND VALUE ?', 'params' => ['missing']],
        ], $connection->queries);
    }

    #[Test]
    public function globalFindRejectsUnsupportedNeedleBeforeQuery(): void
    {
        $connection = new FakeMiracleConnection();
        $db = new MiracleDB($connection);

        $this->expectException(\InvalidArgumentException::class);

        try {
            $db->find(null);
        } finally {
            self::assertSame([], $connection->queries);
        }
    }

    #[Test]
    public function globalFindRejectsMalformedRowsWithoutPartialResult(): void
    {
        foreach ([
            [
                ['entity' => 'customers', 'field' => 'token', 'primary_key' => 'c-001'],
                ['entity' => 'payments', 'primary_key' => 'p-009'],
            ],
            [['entity' => 'customers', 'field' => 'token', 'primary_key' => 7]],
        ] as $rows) {
            $db = new MiracleDB(new FakeMiracleConnection(queryRows: $rows));

            try {
                $db->find('needle');
                self::fail('Malformed FIND VALUE response accepted');
            } catch (MalformedResponseException $error) {
                self::assertStringContainsString('missing or not text', $error->getMessage());
            }
        }
    }

    #[Test]
    public function revertFacadeExecutesTypedBuilder(): void
    {
        $connection = new FakeMiracleConnection(rowCount: 7);
        $db = new MiracleDB($connection);

        $result = $db->revert('customers')
            ->actor("ops'oops")
            ->between('2026-01-02 03:04:05.000', '2026-01-02 03:05:05.000')
            ->execute();

        self::assertSame(7, $result->applied);
        self::assertSame(0, $result->skippedConflicts);
        self::assertSame([
            [
                'sql' => "REVERT FROM customers WHERE actor = 'ops''oops' BETWEEN '2026-01-02 03:04:05.000' AND '2026-01-02 03:05:05.000'",
                'params' => [],
            ],
        ], $connection->executes);
    }

    /** @return array<string, array{string, int|string}> */
    public static function invalidLimits(): array
    {
        $cases = [];
        foreach (['setMaxQueryCost', 'setMaxBytesRead', 'setMaxTemporalWindow', 'setStatementTimeout'] as $setter) {
            $cases["{$setter} negative int"] = [$setter, -1];
            $cases["{$setter} negative string"] = [$setter, '-1'];
            $cases["{$setter} unknown unit"] = [$setter, '10 parsecs'];
            $cases["{$setter} fraction"] = [$setter, '1.5s'];
            $cases["{$setter} digits overflow"] = [$setter, '9223372036854775808'];
            $cases["{$setter} unit overflow"] = [$setter, '9223372036854775807' . ($setter === 'setMaxBytesRead' ? 'kb' : 's')];
            $cases["{$setter} empty"] = [$setter, ''];
        }

        return $cases;
    }

    #[Test]
    #[\PHPUnit\Framework\Attributes\DataProvider('invalidLimits')]
    public function guardrailSettersRefuseInvalidInputBeforeSql(string $setter, int|string $limit): void
    {
        $connection = new FakeMiracleConnection();
        $db = new MiracleDB($connection);

        try {
            $db->{$setter}($limit);
            self::fail("{$setter} accepted " . var_export($limit, true));
        } catch (\InvalidArgumentException) {
        }
        self::assertSame([], $connection->executes);
    }

    #[Test]
    public function guardrailSettersAcceptEveryContractUnit(): void
    {
        $connection = new FakeMiracleConnection();
        $db = new MiracleDB($connection);

        $durations = [
            '7' => 7, '7ms' => 7, '7 MS' => 7,
            '2s' => 2000, '2 sec' => 2000, '2secs' => 2000, '2 second' => 2000, '2 Seconds' => 2000,
            '3m' => 180000, '3min' => 180000, '3 mins' => 180000, '3 minute' => 180000, '3 minutes' => 180000,
            '1h' => 3600000, '1hr' => 3600000, '1 hour' => 3600000, '1 HOURS' => 3600000,
            '9223372036854775807' => PHP_INT_MAX,
        ];
        foreach ($durations as $input => $ms) {
            $db->setMaxQueryCost((string) $input);
            self::assertSame("SET miracle.max_query_cost_ms = {$ms}", array_pop($connection->executes)['sql'], (string) $input);
        }
        $sizes = [
            '5' => 5, '5b' => 5, '5 byte' => 5, '5 bytes' => 5,
            '1 KB' => 1024, '1kib' => 1024, '1MB' => 1048576, '1 mib' => 1048576,
            '1gb' => 1073741824, '1GiB' => 1073741824, '1tb' => 1099511627776, '1 TiB' => 1099511627776,
        ];
        foreach ($sizes as $input => $bytes) {
            $db->setMaxBytesRead((string) $input);
            self::assertSame("SET miracle.max_bytes_read = {$bytes}", array_pop($connection->executes)['sql'], (string) $input);
        }
    }

    #[Test]
    public function guardrailSettersUseSetLocalInsideTransaction(): void
    {
        $connection = new FakeMiracleConnection();
        $db = new MiracleDB($connection);

        $db->transaction(function (MiracleDB $tx): void {
            $tx->setMaxQueryCost('2s')
                ->setMaxBytesRead('1 KB')
                ->setMaxTemporalWindow('1m')
                ->setStatementTimeout(500);
        });
        $db->setMaxQueryCost(10);

        self::assertSame([
            'BEGIN',
            'SET LOCAL miracle.max_query_cost_ms = 2000',
            'SET LOCAL miracle.max_bytes_read = 1024',
            'SET LOCAL miracle.max_temporal_window_ms = 60000',
            'SET LOCAL statement_timeout = 500',
            'COMMIT',
            'SET miracle.max_query_cost_ms = 10',
        ], array_column($connection->executes, 'sql'));
    }

    #[Test]
    public function clearingAGuardrailInsideTransactionIsRefusedBeforeSql(): void
    {
        $connection = new FakeMiracleConnection();
        $db = new MiracleDB($connection);
        $refused = [];

        $db->transaction(function (MiracleDB $tx) use (&$refused): void {
            foreach (['setMaxQueryCost', 'setMaxBytesRead', 'setMaxTemporalWindow', 'setStatementTimeout'] as $setter) {
                try {
                    $tx->{$setter}(null);
                } catch (\LogicException $e) {
                    $refused[] = $e->getMessage();
                }
            }
        });
        $db->setMaxQueryCost(null);

        self::assertCount(4, $refused);
        self::assertStringContainsString('SET LOCAL value already ends with the transaction', $refused[0]);
        self::assertSame(['BEGIN', 'COMMIT', 'RESET miracle.max_query_cost_ms'], array_column($connection->executes, 'sql'));
    }

    #[Test]
    public function revertBuilderRefusesInsideTransactionBeforeSql(): void
    {
        $connection = new FakeMiracleConnection();
        $db = new MiracleDB($connection);
        $refused = null;

        $db->transaction(function (MiracleDB $tx) use (&$refused): void {
            try {
                $tx->revert('wallets')->between('2026-01-01 00:00:00', '2026-01-01 00:01:00')->execute();
            } catch (\MiracleDB\QueryException $e) {
                $refused = $e;
            }
        });

        self::assertInstanceOf(\MiracleDB\QueryException::class, $refused);
        self::assertSame('0A000', $refused->sqlState);
        self::assertSame(['BEGIN', 'COMMIT'], array_column($connection->executes, 'sql'));
    }

    #[Test]
    public function setMaxBytesReadSetsAndResetsSessionGuc(): void
    {
        $connection = new FakeMiracleConnection();
        $db = new MiracleDB($connection);

        $db->setMaxBytesRead('1 MB')
            ->setMaxBytesRead(0)
            ->setMaxBytesRead(null);

        self::assertSame([
            ['sql' => 'SET miracle.max_bytes_read = 1048576', 'params' => []],
            ['sql' => 'SET miracle.max_bytes_read = 0', 'params' => []],
            ['sql' => 'RESET miracle.max_bytes_read', 'params' => []],
        ], $connection->executes);
    }

    #[Test]
    public function setMaxBytesReadRejectsInvalidSizeBeforeQuery(): void
    {
        $connection = new FakeMiracleConnection();
        $db = new MiracleDB($connection);

        $this->expectException(\InvalidArgumentException::class);

        try {
            $db->setMaxBytesRead('large');
        } finally {
            self::assertSame([], $connection->executes);
        }
    }

    #[Test]
    public function setMaxTemporalWindowSetsAndResetsSessionGuc(): void
    {
        $connection = new FakeMiracleConnection();
        $db = new MiracleDB($connection);

        $db->setMaxTemporalWindow('1m')
            ->setMaxTemporalWindow('2s')
            ->setMaxTemporalWindow(null);

        self::assertSame([
            ['sql' => 'SET miracle.max_temporal_window_ms = 60000', 'params' => []],
            ['sql' => 'SET miracle.max_temporal_window_ms = 2000', 'params' => []],
            ['sql' => 'RESET miracle.max_temporal_window_ms', 'params' => []],
        ], $connection->executes);
    }

    #[Test]
    public function setMaxTemporalWindowRejectsInvalidDurationBeforeQuery(): void
    {
        $connection = new FakeMiracleConnection();
        $db = new MiracleDB($connection);

        $this->expectException(\InvalidArgumentException::class);

        try {
            $db->setMaxTemporalWindow('later');
        } finally {
            self::assertSame([], $connection->executes);
        }
    }

    #[Test]
    public function setMaxTemporalWindowRejectsOverflowBeforeQuery(): void
    {
        $connection = new FakeMiracleConnection();
        $db = new MiracleDB($connection);

        $this->expectException(\InvalidArgumentException::class);

        try {
            $db->setMaxTemporalWindow(((string) PHP_INT_MAX) . 'h');
        } finally {
            self::assertSame([], $connection->executes);
        }
    }

    #[Test]
    public function setStatementTimeoutSetsAndResetsSessionGuc(): void
    {
        $connection = new FakeMiracleConnection();
        $db = new MiracleDB($connection);

        $db->setStatementTimeout('2s')
            ->setStatementTimeout(0)
            ->setStatementTimeout(null);

        self::assertSame([
            ['sql' => 'SET statement_timeout = 2000', 'params' => []],
            ['sql' => 'SET statement_timeout = 0', 'params' => []],
            ['sql' => 'RESET statement_timeout', 'params' => []],
        ], $connection->executes);
    }

    #[Test]
    public function setStatementTimeoutRejectsInvalidDurationBeforeQuery(): void
    {
        $connection = new FakeMiracleConnection();
        $db = new MiracleDB($connection);

        $this->expectException(\InvalidArgumentException::class);

        try {
            $db->setStatementTimeout('soon');
        } finally {
            self::assertSame([], $connection->executes);
        }
    }
}

final class FakeMiracleConnection extends Connection
{
    /** @var list<array{sql:string, params:array<int|string, mixed>}> */
    public array $queries = [];

    /** @var list<array{sql:string, params:array<int|string, mixed>}> */
    public array $executes = [];

    /**
     * @param array<int, array<string, mixed>> $queryRows
     */
    public function __construct(
        private readonly int $rowCount = 0,
        private readonly array $queryRows = [],
    )
    {
    }

    /**
     * @param array<int|string, mixed> $params
     * @return array<int, array<string, mixed>>
     */
    public function query(string $sql, array $params = []): array
    {
        $this->queries[] = ['sql' => $sql, 'params' => $params];

        return $this->queryRows;
    }

    /**
     * @param array<int|string, mixed> $params
     */
    public function execute(string $sql, array $params = []): int
    {
        $this->executes[] = ['sql' => $sql, 'params' => $params];

        return $this->rowCount;
    }

    public function executeTransactionControl(string $sql): int
    {
        $this->executes[] = ['sql' => $sql, 'params' => []];

        return 0;
    }
}
