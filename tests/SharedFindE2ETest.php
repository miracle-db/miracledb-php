<?php

declare(strict_types=1);

namespace MiracleDB\Tests;

use MiracleDB\ConnectionConfig;
use MiracleDB\FindOccurrence;
use MiracleDB\MiracleDB;
use MiracleDB\QueryException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/** Positive global FIND proof against the shared external SDK fixture. */
final class SharedFindE2ETest extends TestCase
{
    private MiracleDB $db;
    private string $target;

    protected function setUp(): void
    {
        $keys = ['HOST', 'PORT', 'USER', 'DB'];
        $values = [];
        foreach ($keys as $key) {
            $value = getenv("MDB_TEST_{$key}");
            $values[$key] = $value === false ? null : $value;
        }
        $target = getenv('MDB_FIND_SHARED_TARGET');
        $configured = array_filter($values, static fn (?string $value): bool => $value !== null) !== []
            || $target !== false;
        $required = getenv('MDB_REQUIRE_E2E') === '1';

        if (!$configured && !$required) {
            $this->markTestSkipped('MDB_TEST_* shared FIND fixture not set');
        }
        foreach ($keys as $key) {
            if ($values[$key] === null || $values[$key] === '') {
                throw new \RuntimeException("MDB_TEST_{$key} is required for shared FIND E2E");
            }
        }
        if ($target === false || $target === '') {
            throw new \RuntimeException('MDB_FIND_SHARED_TARGET is required for shared FIND E2E');
        }
        if (!ctype_digit($values['PORT']) || (int) $values['PORT'] < 1 || (int) $values['PORT'] > 65535) {
            throw new \RuntimeException('MDB_TEST_PORT must be an integer between 1 and 65535');
        }

        $password = getenv('MDB_TEST_PASSWORD');
        $this->target = $target;
        $this->db = new MiracleDB(new ConnectionConfig(
            host: $values['HOST'],
            port: (int) $values['PORT'],
            database: $values['DB'],
            user: $values['USER'],
            password: $password === false ? null : $password,
        ));
        $this->db->connection->execute('SET statement_timeout = 2000');
    }

    #[Test]
    public function finds_exact_shared_occurrence_through_global_find_helper(): void
    {
        $matches = $this->findWithIndexRetry($this->target);
        $exact = array_values(array_filter(
            $matches,
            fn (FindOccurrence $match): bool => $match->entity === 'customers'
                && $match->field === 'id'
                && $match->primaryKey === $this->target,
        ));

        self::assertEquals(
            [new FindOccurrence('customers', 'id', $this->target)],
            $exact,
        );
    }

    /** @return list<FindOccurrence> */
    private function findWithIndexRetry(string $value): array
    {
        $deadline = microtime(true) + 8.0;
        $lastNotReady = null;
        do {
            try {
                $matches = $this->db->find($value);
                if ($matches !== []) {
                    return $matches;
                }
            } catch (QueryException $e) {
                if ($e->sqlState !== '55000') {
                    throw $e;
                }
                $lastNotReady = $e;
            }
            usleep(100_000);
        } while (microtime(true) < $deadline);

        if ($lastNotReady !== null) {
            throw $lastNotReady;
        }
        throw new \RuntimeException("FIND VALUE index returned no occurrence for {$value}");
    }
}
