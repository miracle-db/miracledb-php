<?php

declare(strict_types=1);

namespace MiracleDB\Tests;

use MiracleDB\Connection;
use MiracleDB\QueryBuilder;
use MiracleDB\RevertBuilder;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class QueryBuilderTest extends TestCase
{
    #[Test]
    public function constructorRejectsUnsafePrimaryKeyBeforeFindCanInterpolateIt(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new QueryBuilder(new FakeQueryConnection(), 'customers', 'id); DROP TABLE customers; --');
    }

    #[Test]
    public function asOfAcceptsDateTimeInterface(): void
    {
        $connection = new FakeQueryConnection();
        $timestamp = new \DateTimeImmutable('2026-01-02 03:04:05.123', new \DateTimeZone('UTC'));

        (new QueryBuilder($connection, 'customers'))
            ->asOf($timestamp)
            ->where('id', 'c-1')
            ->get();

        self::assertSame(
            'SELECT * FROM "customers" FOR SYSTEM_TIME AS OF \'2026-01-02 03:04:05.123\' WHERE "id" = ?',
            $connection->queries[0]['sql'],
        );
        self::assertSame(['c-1'], $connection->queries[0]['params']);
    }

    #[Test]
    public function fieldHistoryProjectsPrimaryKeyAndFieldOverHistoryWindow(): void
    {
        $connection = new FakeQueryConnection([
            ['id' => 'c-1', 'age' => '25'],
            ['id' => 'c-1', 'age' => '42'],
        ]);
        $from = new \DateTimeImmutable('2026-01-02 03:04:05.000', new \DateTimeZone('UTC'));
        $to = new \DateTimeImmutable('2026-01-02 03:05:05.000', new \DateTimeZone('UTC'));

        $rows = (new QueryBuilder($connection, 'customers'))
            ->select('country')
            ->limit(1)
            ->where('id', 'c-1')
            ->fieldHistory('age', $from, $to);

        self::assertSame([
            ['id' => 'c-1', 'age' => '25'],
            ['id' => 'c-1', 'age' => '42'],
        ], $rows);
        self::assertSame(
            'SELECT "id", "age" FROM "customers" FOR SYSTEM_TIME BETWEEN \'2026-01-02 03:04:05.000\' AND \'2026-01-02 03:05:05.000\' WHERE "id" = ?',
            $connection->queries[0]['sql'],
        );
        self::assertSame(['c-1'], $connection->queries[0]['params']);
    }

    #[Test]
    public function fieldHistoryRejectsInvalidFieldBeforeQuery(): void
    {
        $connection = new FakeQueryConnection();
        $builder = new QueryBuilder($connection, 'customers');

        $this->expectException(\InvalidArgumentException::class);

        try {
            $builder->fieldHistory('age; drop table customers');
        } finally {
            self::assertSame([], $connection->queries);
        }
    }

    #[Test]
    public function whereJsonBuildsTextPathPredicateWithBoundValue(): void
    {
        $connection = new FakeQueryConnection();

        (new QueryBuilder($connection, 'payment_logs'))
            ->whereJson('processor_response.response_code', '00')
            ->get();

        self::assertSame(
            'SELECT * FROM "payment_logs" WHERE ("processor_response" #>> ARRAY[\'response_code\']::text[]) = ?',
            $connection->queries[0]['sql'],
        );
        self::assertSame(['00'], $connection->queries[0]['params']);
    }

    #[Test]
    public function whereJsonSupportsOrAndNormalizesBooleanText(): void
    {
        $connection = new FakeQueryConnection();

        (new QueryBuilder($connection, 'payment_logs'))
            ->whereJson('processor_response.response_code', '00')
            ->orWhereJson('processor_response.approved', '!=', true)
            ->get();

        self::assertSame(
            'SELECT * FROM "payment_logs" WHERE ("processor_response" #>> ARRAY[\'response_code\']::text[]) = ? OR ("processor_response" #>> ARRAY[\'approved\']::text[]) != ?',
            $connection->queries[0]['sql'],
        );
        self::assertSame(['00', 'true'], $connection->queries[0]['params']);
    }

    #[Test]
    public function whereJsonRejectsUnsafePathBeforeQuery(): void
    {
        $connection = new FakeQueryConnection();
        $builder = new QueryBuilder($connection, 'payment_logs');

        $this->expectException(\InvalidArgumentException::class);

        try {
            $builder->whereJson("processor_response.response_code'); DROP TABLE customers; --", '00');
        } finally {
            self::assertSame([], $connection->queries);
        }
    }

    #[Test]
    public function whereJsonRejectsUnsupportedValueBeforeQuery(): void
    {
        $connection = new FakeQueryConnection();
        $builder = new QueryBuilder($connection, 'payment_logs');

        $this->expectException(\InvalidArgumentException::class);

        try {
            $builder->whereJson('processor_response.response_code', null);
        } finally {
            self::assertSame([], $connection->queries);
        }
    }

    /** @return array<string, array{string, list<mixed>}> */
    public static function refusedJsonFilters(): array
    {
        return [
            'no segment' => ['processor_response', ['00']],
            'empty segment' => ['processor_response..code', ['00']],
            'trailing dot' => ['processor_response.', ['00']],
            'quote in segment' => ["processor_response.co'de", ['00']],
            'space in segment' => ['processor_response.co de', ['00']],
            'invalid field' => ['Processor.code', ['00']],
            'operator <' => ['processor_response.code', ['<', '00']],
            'operator LIKE' => ['processor_response.code', ['LIKE', '00']],
            'non-string operator' => ['processor_response.code', [['='], '00']],
            'null value (op form)' => ['processor_response.code', ['=', null]],
            'array value' => ['processor_response.code', [['00']]],
            'map value' => ['processor_response.code', [['a' => 1]]],
            'NaN' => ['processor_response.code', [NAN]],
            'infinity' => ['processor_response.code', [INF]],
        ];
    }

    /** @param list<mixed> $args */
    #[Test]
    #[\PHPUnit\Framework\Attributes\DataProvider('refusedJsonFilters')]
    public function whereJsonRefusalsHappenBeforeSql(string $path, array $args): void
    {
        foreach (['whereJson', 'orWhereJson'] as $method) {
            $connection = new FakeQueryConnection();
            $builder = new QueryBuilder($connection, 'payment_logs');
            try {
                $builder->{$method}($path, ...$args);
                self::fail("{$method} accepted `{$path}`");
            } catch (\InvalidArgumentException) {
            }
            self::assertSame([], $connection->queries);
        }
    }

    #[Test]
    public function whereJsonSendsValuesAsText(): void
    {
        $connection = new FakeQueryConnection();

        (new QueryBuilder($connection, 'payment_logs'))
            ->whereJson('processor_response.a.b', 42)
            ->whereJson('processor_response.c', 1.0)
            ->whereJson('processor_response.d', 0.1)
            ->whereJson('processor_response.e', false)
            ->get();

        self::assertSame(
            'SELECT * FROM "payment_logs" WHERE ("processor_response" #>> ARRAY[\'a\',\'b\']::text[]) = ? AND ("processor_response" #>> ARRAY[\'c\']::text[]) = ? AND ("processor_response" #>> ARRAY[\'d\']::text[]) = ? AND ("processor_response" #>> ARRAY[\'e\']::text[]) = ?',
            $connection->queries[0]['sql'],
        );
        self::assertSame(['42', '1.0', '0.1', 'false'], $connection->queries[0]['params']);
    }

    #[Test]
    public function orderByNullsClauseAndRefusal(): void
    {
        $connection = new FakeQueryConnection();

        (new QueryBuilder($connection, 'scores'))
            ->orderBy('v', 'asc', 'first')
            ->orderBy('w', 'DESC', 'LAST')
            ->orderBy('x')
            ->get();

        self::assertSame(
            'SELECT * FROM "scores" ORDER BY "v" ASC NULLS FIRST, "w" DESC NULLS LAST, "x" ASC',
            $connection->queries[0]['sql'],
        );

        $connection = new FakeQueryConnection();
        try {
            (new QueryBuilder($connection, 'scores'))->orderBy('v', 'ASC', 'MIDDLE')->get();
            self::fail('MIDDLE accepted');
        } catch (\InvalidArgumentException) {
        }
        self::assertSame([], $connection->queries);
    }

    #[Test]
    public function planSendsExplainWithTheSameSqlAndParamsAsGet(): void
    {
        $connection = new FakeQueryConnection();
        $builder = (new QueryBuilder($connection, 'customers'))->where('country', 'FR')->orderBy('age')->limit(3);

        $builder->get();
        $builder->plan();

        self::assertSame('EXPLAIN ' . $connection->queries[0]['sql'], $connection->queries[1]['sql']);
        self::assertSame($connection->queries[0]['params'], $connection->queries[1]['params']);
    }

    #[Test]
    public function fieldHistoryKeepsOnlyPredicatesAndDefaultsTheWindow(): void
    {
        $connection = new FakeQueryConnection();

        (new QueryBuilder($connection, 'customers'))
            ->where('id', 'c-1')
            ->orderBy('age')
            ->groupBy('id')
            ->asOf('2026-01-01 00:00:00')
            ->fieldHistory('id');

        self::assertMatchesRegularExpression(
            '/\ASELECT "id" FROM "customers" FOR SYSTEM_TIME BETWEEN \'1970-01-01 00:00:00\' AND \'\d{4}-\d\d-\d\d \d\d:\d\d:\d\d\.\d{3}\' WHERE "id" = \?\z/',
            $connection->queries[0]['sql'],
        );
        self::assertSame(['c-1'], $connection->queries[0]['params']);
    }

    #[Test]
    public function revertActorRefusesEmptyAndNulBeforeSql(): void
    {
        $connection = new FakeQueryConnection();
        foreach (['', "ad\0min", "\0"] as $actor) {
            try {
                (new RevertBuilder($connection, 'wallets'))->actor($actor);
                self::fail('actor accepted: ' . bin2hex($actor));
            } catch (\InvalidArgumentException) {
            }
        }
        $sql = (new RevertBuilder($connection, 'wallets'))
            ->actor('admin')->actor(null)
            ->between('2026-01-02 00:00:00', '2026-01-02 00:00:01')
            ->toSql();
        self::assertSame("REVERT FROM wallets BETWEEN '2026-01-02 00:00:00' AND '2026-01-02 00:00:01'", $sql);
        self::assertSame([], $connection->executes);
    }

    #[Test]
    public function revertBuilderRefusesReversedWindowAndBadEntityBeforeSql(): void
    {
        $connection = new FakeQueryConnection();
        foreach (['Wallets', 'wal-lets', '', '1wallets'] as $entity) {
            try {
                new RevertBuilder($connection, $entity);
                self::fail("entity `{$entity}` accepted");
            } catch (\InvalidArgumentException) {
            }
        }
        $utc = new \DateTimeZone('UTC');
        $windows = [
            ['2026-01-02 00:00:01', '2026-01-02 00:00:00'],
            [new \DateTimeImmutable('2026-01-02 00:00:01', $utc), new \DateTimeImmutable('2026-01-02 00:00:00', $utc)],
            // Same instant written in two zones: 01:00+01:00 == 00:00 UTC, so 00:30 UTC follows it.
            ['2026-01-02T00:30:00Z', new \DateTimeImmutable('2026-01-02 01:00:00', new \DateTimeZone('+01:00'))],
        ];
        foreach ($windows as [$from, $to]) {
            try {
                (new RevertBuilder($connection, 'wallets'))->between($from, $to);
                self::fail('reversed window accepted');
            } catch (\InvalidArgumentException) {
            }
        }
        $sql = (new RevertBuilder($connection, 'wallets'))
            ->between('2026-01-02 00:00:00', '2026-01-02 00:00:00')
            ->toSql();
        self::assertSame("REVERT FROM wallets BETWEEN '2026-01-02 00:00:00' AND '2026-01-02 00:00:00'", $sql);
        self::assertSame([], $connection->executes);
        self::assertSame([], $connection->queries);
    }

    #[Test]
    public function filteredUpdateAndDeleteKeepSqlAndParametersScoped(): void
    {
        $connection = new FakeQueryConnection();

        (new QueryBuilder($connection, 'customers'))
            ->where('country', 'FR')
            ->update(['status' => 'active']);
        (new QueryBuilder($connection, 'customers'))
            ->where('age', '>=', 18)
            ->delete();

        self::assertSame([
            ['sql' => 'UPDATE "customers" SET "status" = ? WHERE "country" = ?', 'params' => ['active', 'FR']],
            ['sql' => 'DELETE FROM "customers" WHERE "age" >= ?', 'params' => [18]],
        ], $connection->executes);
    }

    #[Test]
    public function allRowsExplicitlyAllowsWholeTableMutations(): void
    {
        $connection = new FakeQueryConnection();

        (new QueryBuilder($connection, 'customers'))
            ->allRows()
            ->update(['status' => 'inactive']);
        (new QueryBuilder($connection, 'customers'))
            ->allRows()
            ->delete();

        self::assertSame([
            ['sql' => 'UPDATE "customers" SET "status" = ?', 'params' => ['inactive']],
            ['sql' => 'DELETE FROM "customers"', 'params' => []],
        ], $connection->executes);
    }

    #[Test]
    public function allRowsMutatesAndReturnsSameBuilderWithoutClearingFilters(): void
    {
        $connection = new FakeQueryConnection();
        $builder = (new QueryBuilder($connection, 'customers'))->where('id', 'c-1');

        self::assertSame($builder, $builder->allRows());
        $builder->update(['age' => 42]);

        self::assertSame([
            ['sql' => 'UPDATE "customers" SET "age" = ? WHERE "id" = ?', 'params' => [42, 'c-1']],
        ], $connection->executes);
    }

    #[Test]
    public function unscopedUpdateFailsBeforeConnectionIo(): void
    {
        $connection = new FakeQueryConnection();

        try {
            (new QueryBuilder($connection, 'customers'))->update(['status' => 'inactive']);
            self::fail('unscoped update must fail');
        } catch (\LogicException $error) {
            self::assertSame(
                'update requires a predicate or explicit allRows()',
                $error->getMessage(),
            );
        }

        self::assertSame([], $connection->executes);
        self::assertSame([], $connection->queries);
    }

    #[Test]
    public function unscopedDeleteFailsBeforeConnectionIo(): void
    {
        $connection = new FakeQueryConnection();

        try {
            (new QueryBuilder($connection, 'customers'))->delete();
            self::fail('unscoped delete must fail');
        } catch (\LogicException $error) {
            self::assertSame(
                'delete requires a predicate or explicit allRows()',
                $error->getMessage(),
            );
        }

        self::assertSame([], $connection->executes);
        self::assertSame([], $connection->queries);
    }

    #[Test]
    public function temporalMutationsFailBeforeConnectionIoEvenWithScope(): void
    {
        $connection = new FakeQueryConnection();
        $timestamp = new \DateTimeImmutable('2026-01-02 03:04:05', new \DateTimeZone('UTC'));

        foreach ([
            static fn (): int => (new QueryBuilder($connection, 'customers'))
                ->asOf($timestamp)
                ->where('id', 'c-1')
                ->update(['age' => 42]),
            static fn (): int => (new QueryBuilder($connection, 'customers'))
                ->history($timestamp, $timestamp)
                ->allRows()
                ->delete(),
        ] as $mutation) {
            try {
                $mutation();
                self::fail('temporal mutation must fail');
            } catch (\LogicException $error) {
                self::assertSame('temporal builders cannot perform mutations', $error->getMessage());
            }
        }

        self::assertSame([], $connection->executes);
        self::assertSame([], $connection->queries);
    }

    #[Test]
    public function readClausesCannotBeSilentlyIgnoredByUpdateOrDelete(): void
    {
        $connection = new FakeQueryConnection();
        $builders = [
            (new QueryBuilder($connection, 'customers'))->select('id'),
            (new QueryBuilder($connection, 'customers'))->selectAgg('COUNT', '*', 'n'),
            (new QueryBuilder($connection, 'customers'))->distinct(),
            (new QueryBuilder($connection, 'customers'))->groupBy('country'),
            (new QueryBuilder($connection, 'customers'))->having('age', '>', 18),
            (new QueryBuilder($connection, 'customers'))->orderBy('id'),
            (new QueryBuilder($connection, 'customers'))->limit(1),
            (new QueryBuilder($connection, 'customers'))->where('id', 'c-1')->limit(1),
        ];

        foreach ($builders as $builder) {
            foreach ([
                static fn () => $builder->allRows()->update(['age' => 42]),
                static fn () => $builder->allRows()->delete(),
            ] as $mutation) {
                try {
                    $mutation();
                    self::fail('read clauses on mutation must fail');
                } catch (\LogicException $error) {
                    self::assertStringContainsString('cannot use select', $error->getMessage());
                }
            }
        }

        self::assertSame([], $connection->executes);
        self::assertSame([], $connection->queries);
    }

    #[Test]
    public function insertRejectsIgnoredBuilderStateBeforeConnectionIo(): void
    {
        $connection = new FakeQueryConnection();
        $builders = [
            (new QueryBuilder($connection, 'customers'))->where('id', 'c-1'),
            (new QueryBuilder($connection, 'customers'))->allRows(),
            (new QueryBuilder($connection, 'customers'))->select('id'),
            (new QueryBuilder($connection, 'customers'))->asOf('2026-01-02 03:04:05.000'),
        ];

        foreach ($builders as $builder) {
            try {
                $builder->insert(['id' => 'c-1']);
                self::fail('insert with ignored builder state must fail');
            } catch (\LogicException $error) {
                self::assertStringContainsString('insert cannot use', $error->getMessage());
            }
        }

        self::assertSame([], $connection->executes);
        self::assertSame([], $connection->queries);
    }

    #[Test]
    public function revertAcceptsDateTimeInterfaceAndQuotesActor(): void
    {
        $connection = new FakeQueryConnection();
        $from = new \DateTimeImmutable('2026-01-02 03:04:05.000', new \DateTimeZone('UTC'));
        $to = new \DateTimeImmutable('2026-01-02 03:05:05.000', new \DateTimeZone('UTC'));

        (new QueryBuilder($connection, 'customers'))
            ->revert("ops'oops", $from, $to);

        self::assertSame(
            "REVERT FROM customers WHERE actor = 'ops''oops' BETWEEN '2026-01-02 03:04:05.000' AND '2026-01-02 03:05:05.000'",
            $connection->executes[0]['sql'],
        );
        self::assertSame([], $connection->executes[0]['params']);
    }

    #[Test]
    public function revertQuotesSingleQuoteActorBeforeQuery(): void
    {
        $connection = new FakeQueryConnection();

        (new QueryBuilder($connection, 'customers'))
            ->revert("ops'oops", '2026-01-02 03:04:05.000', '2026-01-02 03:05:05.000');

        self::assertSame(
            "REVERT FROM customers WHERE actor = 'ops''oops' BETWEEN '2026-01-02 03:04:05.000' AND '2026-01-02 03:05:05.000'",
            $connection->executes[0]['sql'],
        );
        self::assertSame([], $connection->executes[0]['params']);
    }

    #[Test]
    public function revertBuilderExecutesTypedResultAndQuotesActor(): void
    {
        $connection = new FakeQueryConnection(executeRowCount: 7);
        $from = new \DateTimeImmutable('2026-01-02 03:04:05.000', new \DateTimeZone('UTC'));
        $to = new \DateTimeImmutable('2026-01-02 03:05:05.000', new \DateTimeZone('UTC'));

        $result = (new RevertBuilder($connection, 'customers'))
            ->actor("ops'oops")
            ->between($from, $to)
            ->execute();

        self::assertSame(7, $result->applied);
        self::assertSame(0, $result->skippedConflicts);
        // Not a native session: the count of a REVERT tag is not read (libpq).
        self::assertFalse($result->appliedKnown);
        self::assertTrue((new \MiracleDB\RevertResult(3))->appliedKnown);
        self::assertSame(
            "REVERT FROM customers WHERE actor = 'ops''oops' BETWEEN '2026-01-02 03:04:05.000' AND '2026-01-02 03:05:05.000'",
            $connection->executes[0]['sql'],
        );
        self::assertSame([], $connection->executes[0]['params']);
    }

    #[Test]
    public function revertBuilderQuotesSingleQuoteActorBeforeQuery(): void
    {
        $connection = new FakeQueryConnection();

        (new RevertBuilder($connection, 'customers'))
            ->actor("ops'oops")
            ->between('2026-01-02 03:04:05.000', '2026-01-02 03:05:05.000')
            ->execute();

        self::assertSame(
            "REVERT FROM customers WHERE actor = 'ops''oops' BETWEEN '2026-01-02 03:04:05.000' AND '2026-01-02 03:05:05.000'",
            $connection->executes[0]['sql'],
        );
        self::assertSame([], $connection->executes[0]['params']);
    }

    #[Test]
    public function revertBuilderPreviewSendsExecuteSqlPlusPreviewAndDecodesRows(): void
    {
        $connection = new FakeQueryConnection([
            ['primary_key' => 'a', 'action' => 'delete', 'current_values' => '{"id":"a","balance":1}', 'restored_values' => null],
            ['primary_key' => 'b', 'action' => 'restore', 'current_values' => null, 'restored_values' => '{"id":"b","balance":2}'],
            ['primary_key' => 'c', 'action' => 'update', 'current_values' => '{"id":"c","balance":9}', 'restored_values' => '{"id":"c","balance":3}'],
            ['primary_key' => 'd', 'action' => 'delete', 'current_values' => null, 'restored_values' => null],
        ]);
        $builder = (new RevertBuilder($connection, 'customers'))
            ->actor("ops'oops")
            ->between('2026-01-02 03:04:05.000', '2026-01-02 03:05:05.000');

        $preview = $builder->preview();

        self::assertSame([['sql' => $builder->toSql() . ' PREVIEW', 'params' => []]], $connection->queries);
        self::assertSame([], $connection->executes);
        self::assertSame(4, $preview->count);
        self::assertSame(['a', 'b', 'c', 'd'], array_map(fn ($r): string => $r->primaryKey, $preview->rows));
        self::assertSame(['delete', 'restore', 'update', 'delete'], array_map(fn ($r): string => $r->action, $preview->rows));
        self::assertSame(['id' => 'a', 'balance' => 1], $preview->rows[0]->current);
        self::assertNull($preview->rows[0]->restored);
        self::assertNull($preview->rows[1]->current);
        self::assertSame(['id' => 'c', 'balance' => 3], $preview->rows[2]->restored);
        self::assertNull($preview->rows[3]->current);
        self::assertNull($preview->rows[3]->restored);
    }

    #[Test]
    public function revertBuilderPreviewRequiresWindowWithoutQuery(): void
    {
        $connection = new FakeQueryConnection();
        try {
            (new RevertBuilder($connection, 'customers'))->preview();
            self::fail('preview without between() accepted');
        } catch (\InvalidArgumentException) {
        }
        self::assertSame([], $connection->queries);
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function malformedPreviewRows(): array
    {
        $row = ['primary_key' => 'a', 'action' => 'delete', 'current_values' => null, 'restored_values' => null];
        return [
            'missing column' => [['primary_key' => 'a', 'action' => 'delete', 'current_values' => null]],
            'unknown action' => [['action' => 'drop'] + $row],
            'non-text key' => [['primary_key' => 1] + $row],
            'invalid json' => [['current_values' => '{nope'] + $row],
            'json array' => [['restored_values' => '[1,2]'] + $row],
            'json scalar' => [['current_values' => '3'] + $row],
        ];
    }

    /** @param array<string, mixed> $row */
    #[Test]
    #[\PHPUnit\Framework\Attributes\DataProvider('malformedPreviewRows')]
    public function revertBuilderPreviewRejectsMalformedRows(array $row): void
    {
        $this->expectException(\MiracleDB\MalformedResponseException::class);
        (new RevertBuilder(new FakeQueryConnection([$row]), 'customers'))
            ->between('2026-01-02 03:04:05.000', '2026-01-02 03:05:05.000')
            ->preview();
    }

    #[Test]
    public function revertBuilderRequiresWindowBeforeExecuteWithoutQuery(): void
    {
        $connection = new FakeQueryConnection();

        $this->expectException(\InvalidArgumentException::class);

        try {
            (new RevertBuilder($connection, 'customers'))
                ->actor('admin')
                ->execute();
        } finally {
            self::assertSame([], $connection->executes);
            self::assertSame([], $connection->queries);
        }
    }
}

final class FakeQueryConnection extends Connection
{
    /** @var list<array{sql:string, params:array<int|string, mixed>}> */
    public array $queries = [];

    /** @var list<array{sql:string, params:array<int|string, mixed>}> */
    public array $executes = [];

    /**
     * @param array<int, array<string, mixed>> $queryRows
     */
    public function __construct(
        private readonly array $queryRows = [],
        private readonly int $executeRowCount = 1,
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

        return $this->executeRowCount;
    }
}
