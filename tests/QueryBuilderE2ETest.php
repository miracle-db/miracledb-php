<?php

declare(strict_types=1);

namespace MiracleDB\Tests;

use MiracleDB\ConnectionConfig;
use MiracleDB\EstimatedPlan;
use MiracleDB\MiracleDB;
use MiracleDB\QueryException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Tests E2E qui lancent un vrai serveur `miracledb serve` et y connectent
 * le SDK PHP via PDO pgsql.
 *
 * Si le binaire n'a pas été compilé (`cargo build --bin miracledb`), ces
 * tests sont marqués SKIPPED. Sinon ils tournent.
 */
final class QueryBuilderE2ETest extends TestCase
{
    private static ?ServerHandle $server = null;
    private static ?string $tempDir = null;
    private static ?string $binaryPath = null;
    private MiracleDB $db;

    public static function setUpBeforeClass(): void
    {
        self::$binaryPath = ServerHandle::findBinary();
        if (self::$binaryPath === null) {
            return;
        }

        self::$tempDir = sys_get_temp_dir() . '/miracledb-sdk-test-' . bin2hex(random_bytes(4));
        mkdir(self::$tempDir, 0o755, true);
        $wal = self::$tempDir . '/wal.log';
        $schema = self::$tempDir . '/schema.yaml';
        file_put_contents($schema, <<<'YAML'
version: 1
entities:
  customers:
    fields:
      id:
        type: string
        primary: true
        required: true
      country:
        type: iso_country_code
        required: true
      age:
        type: int64
  payment_logs:
    fields:
      id:
        type: string
        primary: true
        required: true
      processor_response:
        type: json
        required: true
  accounts:
    fields:
      id:
        type: string
        primary: true
        required: true
      user:
        type: string
YAML);

        $port = self::findFreePort();
        self::$server = new ServerHandle($port, $wal, $schema);
        self::$server->start(self::$binaryPath);
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$server !== null) {
            self::$server->stop();
            self::$server = null;
        }
        if (self::$tempDir !== null && is_dir(self::$tempDir)) {
            self::removeDir(self::$tempDir);
            self::$tempDir = null;
        }
    }

    protected function setUp(): void
    {
        if (self::$server === null) {
            $this->markTestSkipped(
                'miracledb binary not found; run `cargo build --bin miracledb` to enable E2E tests'
            );
        }
        $this->db = new MiracleDB(new ConnectionConfig(
            host: self::$server->host,
            port: self::$server->port,
            database: 'miracledb',
            user: 'miracle',
        ));
        // Vider l'état entre tests : DELETE FROM customers (sans WHERE) traduit
        // en WHERE true côté SQL → translator §3.1a accepte UPDATE/DELETE
        // sans WHERE pour signifier "tout". DELETE FROM customers WHERE ...
        // est ce qu'on veut ici. Comme on n'a pas de TRUNCATE, on supprime
        // tout via un prédicat toujours vrai sur la PK.
        foreach (['customers', 'payment_logs', 'accounts'] as $entity) {
            $existing = $this->db->entity($entity)->get();
            foreach ($existing as $row) {
                $this->db->entity($entity)
                    ->where('id', $row['id'])
                    ->delete();
            }
        }
    }

    #[Test]
    public function insert_then_find_round_trips(): void
    {
        $affected = $this->db->entity('customers')->insert([
            'id' => 'c-001',
            'country' => 'FR',
            'age' => 25,
        ]);
        self::assertSame(1, $affected);

        $row = $this->db->entity('customers')->find('c-001');
        self::assertNotNull($row);
        self::assertSame('c-001', $row['id']);
        self::assertSame('FR', $row['country']);
        // PG envoie l'INT8 en text ; PDO le renvoie en string par défaut.
        self::assertSame('25', (string) $row['age']);
    }

    #[Test]
    public function column_named_user_is_not_read_as_current_user(): void
    {
        $accounts = fn () => $this->db->entity('accounts');
        $accounts()->insert(['id' => 'a-1', 'user' => 'alice']);
        $accounts()->insert(['id' => 'a-2', 'user' => 'bob']);

        // Unquoted, `user` would be current_user ('miracle'): no row would
        // match here, and `select('user')` would return the login name.
        self::assertSame(['alice', 'bob'], array_column(
            $accounts()->select('user')->orderBy('user')->get(),
            'user',
        ));
        self::assertSame(1, $accounts()->where('user', 'alice')->delete());
        self::assertSame(['a-2'], array_column($accounts()->get(), 'id'));
    }

    #[Test]
    public function find_keeps_where_filters(): void
    {
        $this->db->entity('customers')->insert(['id' => 'c-f', 'country' => 'FR']);

        self::assertNull($this->db->entity('customers')->where('country', 'DE')->find('c-f'));
        self::assertNotNull($this->db->entity('customers')->where('country', 'FR')->find('c-f'));
    }

    #[Test]
    public function where_null_compares_with_is_null(): void
    {
        $this->db->entity('customers')->insert(['id' => 'c-n', 'country' => 'FR']);
        $this->db->entity('customers')->insert(['id' => 'c-a', 'country' => 'FR', 'age' => 3]);

        self::assertSame(['c-n'], array_column($this->db->entity('customers')->where('age', null)->get(), 'id'));
        self::assertSame(['c-a'], array_column(
            $this->db->entity('customers')->where('age', '!=', null)->get(),
            'id',
        ));
    }

    #[Test]
    public function transaction_with_a_caught_failure_is_rolled_back_and_reported(): void
    {
        $this->db->entity('customers')->insert(['id' => 'c-dup', 'country' => 'FR']);
        try {
            $this->db->transaction(function (MiracleDB $db): string {
                $db->entity('customers')->insert(['id' => 'c-tx', 'country' => 'FR']);
                try {
                    $db->entity('customers')->insert(['id' => 'c-dup', 'country' => 'FR']);
                } catch (QueryException) {
                    // Swallowed by the application: the transaction is still failed.
                }
                return 'done';
            });
            self::fail('a failed statement inside transaction() must not report success');
        } catch (QueryException $e) {
            self::assertSame('25P02', $e->sqlState);
        }
        self::assertNull($this->db->entity('customers')->find('c-tx'));
    }

    #[Test]
    public function nested_transaction_is_refused(): void
    {
        $this->expectException(\LogicException::class);
        $this->db->transaction(fn (MiracleDB $db) => $db->transaction(fn () => null));
    }

    #[Test]
    public function global_find_returns_occurrences(): void
    {
        for ($i = 0; $i < 105; $i++) {
            $this->db->entity('customers')->insert([
                'id' => sprintf('c-global-%03d', $i),
                'country' => 'FR',
                'age' => 20 + ($i % 50),
            ]);
        }

        $matches = $this->findWithIndexRetry('c-global-042');

        self::assertNotEmpty($matches);
        $hit = null;
        foreach ($matches as $match) {
            if ($match->entity === 'customers'
                && $match->field === 'id'
                && $match->primaryKey === 'c-global-042'
            ) {
                $hit = $match;
                break;
            }
        }

        self::assertNotNull($hit, 'global find should return the primary-key occurrence');
    }

    #[Test]
    public function where_filter_returns_matching_rows(): void
    {
        $this->db->entity('customers')->insert(['id' => 'c-001', 'country' => 'FR', 'age' => 25]);
        $this->db->entity('customers')->insert(['id' => 'c-002', 'country' => 'DE', 'age' => 30]);
        $this->db->entity('customers')->insert(['id' => 'c-003', 'country' => 'FR', 'age' => 40]);

        $rows = $this->db->entity('customers')
            ->where('country', 'FR')
            ->get();

        self::assertCount(2, $rows);
        $ids = array_column($rows, 'id');
        sort($ids);
        self::assertSame(['c-001', 'c-003'], $ids);
    }

    #[Test]
    public function where_json_filters_nested_json_path(): void
    {
        $this->db->entity('payment_logs')->insert([
            'id' => 'p-001',
            'processor_response' => '{"response_code":"00","nested":{"approved":true}}',
        ]);
        $this->db->entity('payment_logs')->insert([
            'id' => 'p-002',
            'processor_response' => '{"response_code":"05","nested":{"approved":false}}',
        ]);

        $rows = $this->db->entity('payment_logs')
            ->select('id')
            ->whereJson('processor_response.response_code', '00')
            ->get();

        self::assertCount(1, $rows);
        self::assertSame('p-001', $rows[0]['id']);
    }

    #[Test]
    public function where_with_comparison_operator(): void
    {
        $this->db->entity('customers')->insert(['id' => 'a', 'country' => 'FR', 'age' => 18]);
        $this->db->entity('customers')->insert(['id' => 'b', 'country' => 'FR', 'age' => 35]);
        $this->db->entity('customers')->insert(['id' => 'c', 'country' => 'FR', 'age' => 50]);

        $rows = $this->db->entity('customers')
            ->where('age', '>=', 30)
            ->get();

        self::assertCount(2, $rows);
    }

    #[Test]
    public function update_changes_matching_rows(): void
    {
        $this->db->entity('customers')->insert(['id' => 'c-001', 'country' => 'FR', 'age' => 25]);
        $this->db->entity('customers')->insert(['id' => 'c-002', 'country' => 'FR', 'age' => 40]);

        $affected = $this->db->entity('customers')
            ->where('country', 'FR')
            ->update(['country' => 'BE']);

        self::assertSame(2, $affected);

        $remaining_fr = $this->db->entity('customers')->where('country', 'FR')->get();
        self::assertCount(0, $remaining_fr);

        $now_be = $this->db->entity('customers')->where('country', 'BE')->get();
        self::assertCount(2, $now_be);
    }

    #[Test]
    public function delete_removes_matching_rows(): void
    {
        $this->db->entity('customers')->insert(['id' => 'c-001', 'country' => 'FR', 'age' => 25]);
        $this->db->entity('customers')->insert(['id' => 'c-002', 'country' => 'DE', 'age' => 30]);

        $affected = $this->db->entity('customers')
            ->where('country', 'FR')
            ->delete();

        self::assertSame(1, $affected);

        $remaining = $this->db->entity('customers')->get();
        self::assertCount(1, $remaining);
        self::assertSame('c-002', $remaining[0]['id']);
    }

    #[Test]
    public function unscoped_mutations_fail_without_changing_rows(): void
    {
        $this->db->entity('customers')->insert(['id' => 'c-001', 'country' => 'FR', 'age' => 25]);
        $this->db->entity('customers')->insert(['id' => 'c-002', 'country' => 'DE', 'age' => 30]);

        foreach ([
            fn (): int => $this->db->entity('customers')->update(['country' => 'BE']),
            fn (): int => $this->db->entity('customers')->delete(),
        ] as $mutation) {
            try {
                $mutation();
                self::fail('unscoped mutation must fail');
            } catch (\LogicException $error) {
                self::assertStringContainsString('explicit allRows()', $error->getMessage());
            }
        }

        $remaining = $this->db->entity('customers')->orderBy('id')->get();
        self::assertSame(['c-001', 'c-002'], array_column($remaining, 'id'));
        self::assertSame(['FR', 'DE'], array_column($remaining, 'country'));
    }

    #[Test]
    public function all_rows_explicitly_updates_then_deletes_every_row(): void
    {
        $this->db->entity('customers')->insert(['id' => 'c-001', 'country' => 'FR', 'age' => 25]);
        $this->db->entity('customers')->insert(['id' => 'c-002', 'country' => 'DE', 'age' => 30]);

        $updated = $this->db->entity('customers')
            ->allRows()
            ->update(['country' => 'BE']);
        self::assertSame(2, $updated);
        self::assertCount(2, $this->db->entity('customers')->where('country', 'BE')->get());

        $deleted = $this->db->entity('customers')->allRows()->delete();
        self::assertSame(2, $deleted);
        self::assertSame([], $this->db->entity('customers')->get());
    }

    #[Test]
    public function find_returns_null_for_missing_row(): void
    {
        $row = $this->db->entity('customers')->find('nope');
        self::assertNull($row);
    }

    #[Test]
    public function select_specific_columns(): void
    {
        $this->db->entity('customers')->insert(['id' => 'c-001', 'country' => 'FR', 'age' => 25]);

        $rows = $this->db->entity('customers')
            ->select('id', 'age')
            ->get();

        self::assertCount(1, $rows);
        self::assertSame(['id', 'age'], array_keys($rows[0]));
    }

    // SDK PHP enrichi : nouvelles méthodes Builder

    #[Test]
    public function order_by_and_limit_compose(): void
    {
        $this->db->entity('customers')->insert(['id' => 'a', 'country' => 'FR', 'age' => 40]);
        $this->db->entity('customers')->insert(['id' => 'b', 'country' => 'FR', 'age' => 25]);
        $this->db->entity('customers')->insert(['id' => 'c', 'country' => 'FR', 'age' => 35]);

        $rows = $this->db->entity('customers')
            ->select('id', 'age')
            ->orderBy('age', 'ASC')
            ->limit(2)
            ->get();

        self::assertCount(2, $rows);
        self::assertSame('b', $rows[0]['id']);
        self::assertSame('c', $rows[1]['id']);
    }

    #[Test]
    public function order_by_desc_with_offset(): void
    {
        $this->db->entity('customers')->insert(['id' => 'a', 'country' => 'FR', 'age' => 40]);
        $this->db->entity('customers')->insert(['id' => 'b', 'country' => 'FR', 'age' => 25]);
        $this->db->entity('customers')->insert(['id' => 'c', 'country' => 'FR', 'age' => 35]);

        $rows = $this->db->entity('customers')
            ->select('id')
            ->orderBy('age', 'DESC')
            ->limit(1, 1)
            ->get();

        // ordres : age 40 (a), 35 (c), 25 (b) → offset 1 limit 1 = c
        self::assertCount(1, $rows);
        self::assertSame('c', $rows[0]['id']);
    }

    #[Test]
    public function distinct_returns_unique_countries(): void
    {
        $this->db->entity('customers')->insert(['id' => 'a', 'country' => 'FR', 'age' => 30]);
        $this->db->entity('customers')->insert(['id' => 'b', 'country' => 'FR', 'age' => 40]);
        $this->db->entity('customers')->insert(['id' => 'c', 'country' => 'DE', 'age' => 35]);

        $rows = $this->db->entity('customers')
            ->select('country')
            ->distinct()
            ->orderBy('country')
            ->get();

        self::assertCount(2, $rows);
        self::assertSame('DE', $rows[0]['country']);
        self::assertSame('FR', $rows[1]['country']);
    }

    #[Test]
    public function or_where_chains_conditions(): void
    {
        $this->db->entity('customers')->insert(['id' => 'a', 'country' => 'FR', 'age' => 20]);
        $this->db->entity('customers')->insert(['id' => 'b', 'country' => 'DE', 'age' => 35]);
        $this->db->entity('customers')->insert(['id' => 'c', 'country' => 'IT', 'age' => 50]);

        $rows = $this->db->entity('customers')
            ->select('id')
            ->where('country', 'FR')
            ->orWhere('country', 'IT')
            ->get();

        self::assertCount(2, $rows);
        $ids = array_column($rows, 'id');
        sort($ids);
        self::assertSame(['a', 'c'], $ids);
    }

    #[Test]
    public function having_count_star_direct_via_builder(): void
    {
        $this->db->entity('customers')->insert(['id' => 'a', 'country' => 'FR', 'age' => 20]);
        $this->db->entity('customers')->insert(['id' => 'b', 'country' => 'FR', 'age' => 30]);
        $this->db->entity('customers')->insert(['id' => 'c', 'country' => 'DE', 'age' => 40]);

        // `having('COUNT(*)', '>', 1)` direct, sans alias dans le SELECT.
        // Le serveur §2.x-fp hisse COUNT(*) en agg synthétique invisible
        // côté wire → on ne voit que `country` côté client.
        $rows = $this->db->entity('customers')
            ->select('country')
            ->groupBy('country')
            ->having('COUNT(*)', '>', 1)
            ->orderBy('country')
            ->get();

        self::assertCount(1, $rows);
        self::assertSame('FR', $rows[0]['country']);
        self::assertSame(['country'], array_keys($rows[0]));
    }

    #[Test]
    public function count_immediate_returns_int(): void
    {
        $this->db->entity('customers')->insert(['id' => 'a', 'country' => 'FR', 'age' => 20]);
        $this->db->entity('customers')->insert(['id' => 'b', 'country' => 'FR', 'age' => 30]);
        $this->db->entity('customers')->insert(['id' => 'c', 'country' => 'DE', 'age' => 40]);

        self::assertSame(3, $this->db->entity('customers')->count());
        self::assertSame(2, $this->db->entity('customers')->where('country', 'FR')->count());
    }

    #[Test]
    public function min_and_max_immediate(): void
    {
        $this->db->entity('customers')->insert(['id' => 'a', 'country' => 'FR', 'age' => 18]);
        $this->db->entity('customers')->insert(['id' => 'b', 'country' => 'FR', 'age' => 65]);
        $this->db->entity('customers')->insert(['id' => 'c', 'country' => 'FR', 'age' => 32]);

        // PG retourne INT8 en string par défaut côté PDO.
        self::assertSame('18', (string) $this->db->entity('customers')->min('age'));
        self::assertSame('65', (string) $this->db->entity('customers')->max('age'));
    }

    #[Test]
    public function explain_returns_estimated_plan(): void
    {
        $this->db->entity('customers')->insert(['id' => 'a', 'country' => 'FR', 'age' => 25]);

        $plan = $this->db->entity('customers')
            ->where('country', 'FR')
            ->explain();

        // 7 champs côté EstimatedPlan : plan_kind, rows_scanned,
        // rows_returned, bytes_read, duration_ms, cloud_cost_usd,
        // confidence. On vérifie 3 clés au minimum.
        self::assertArrayHasKey('plan_kind', $plan);
        self::assertArrayHasKey('rows_scanned', $plan);
        self::assertArrayHasKey('confidence', $plan);
    }

    #[Test]
    public function plan_returns_typed_estimated_plan(): void
    {
        $this->db->entity('customers')->insert(['id' => 'a', 'country' => 'FR', 'age' => 25]);

        $plan = $this->db->entity('customers')
            ->where('country', 'FR')
            ->plan();

        self::assertInstanceOf(EstimatedPlan::class, $plan);
        self::assertNotSame('', $plan->planKind);
        self::assertGreaterThanOrEqual(1, $plan->rowsScanned);
        self::assertSame($plan->durationMs, $plan->estimatedDurationMs);
        self::assertContains($plan->confidence, ['low', 'medium', 'high', 'unknown']);
        self::assertArrayHasKey('duration_ms', $plan->raw);
    }

    #[Test]
    public function set_max_query_cost_refuses_then_reset_allows(): void
    {
        $this->db->entity('customers')->insert(['id' => 'a', 'country' => 'FR', 'age' => 25]);

        $this->db->setMaxQueryCost('0ms');
        try {
            $this->db->entity('customers')->get();
            self::fail('setMaxQueryCost(0ms) should reject a non-empty scan');
        } catch (QueryException $e) {
            self::assertSame('54000', $e->sqlState);
            self::assertStringContainsString('max_query_cost_ms = 0', $e->getMessage());
        }

        $this->db->setMaxQueryCost(null);
        $rows = $this->db->entity('customers')->get();
        self::assertCount(1, $rows);
    }

    #[Test]
    public function as_of_reads_past_state(): void
    {
        $this->db->entity('customers')->insert(['id' => 'c-001', 'country' => 'FR', 'age' => 25]);
        self::waitNextMillisecond();
        $t1 = self::utcTimestamp();
        self::waitNextMillisecond();
        $this->db->entity('customers')
            ->where('id', 'c-001')
            ->update(['age' => 99]);

        // À t1, age était 25 (avant l'update).
        $row_past = $this->db->entity('customers')
            ->asOf(self::utcDateTime($t1))
            ->find('c-001');

        self::assertNotNull($row_past);
        self::assertSame('25', (string) $row_past['age']);

        // Au présent, age est 99.
        $row_now = $this->db->entity('customers')->find('c-001');
        self::assertNotNull($row_now);
        self::assertSame('99', (string) $row_now['age']);
    }

    #[Test]
    public function history_returns_versions_between_bounds(): void
    {
        $from = self::utcTimestamp();
        self::waitNextMillisecond();
        $this->db->entity('customers')
            ->insert(['id' => 'c-history', 'country' => 'FR', 'age' => 25]);
        self::waitNextMillisecond();
        $this->db->entity('customers')
            ->where('id', 'c-history')
            ->update(['age' => 42]);
        self::waitNextMillisecond();
        $to = self::utcTimestamp();

        $rows = $this->db->entity('customers')
            ->history($from, $to)
            ->where('id', 'c-history')
            ->get();

        self::assertSame(
            ['25', '42'],
            array_map(static fn (array $row): string => (string) $row['age'], $rows),
        );
    }

    #[Test]
    public function field_history_returns_versions_for_one_field(): void
    {
        $from = self::utcTimestamp();
        self::waitNextMillisecond();
        $this->db->entity('customers')
            ->insert(['id' => 'c-field-history', 'country' => 'FR', 'age' => 25]);
        self::waitNextMillisecond();
        $this->db->entity('customers')
            ->where('id', 'c-field-history')
            ->update(['age' => 42]);
        self::waitNextMillisecond();
        $to = self::utcTimestamp();

        $rows = $this->db->entity('customers')
            ->where('id', 'c-field-history')
            ->fieldHistory('age', self::utcDateTime($from), self::utcDateTime($to));

        self::assertSame(
            ['25', '42'],
            array_map(static fn (array $row): string => (string) $row['age'], $rows),
        );
        self::assertSame(
            ['c-field-history', 'c-field-history'],
            array_map(static fn (array $row): string => (string) $row['id'], $rows),
        );
    }

    #[Test]
    public function revert_deletes_window_write(): void
    {
        $from = self::utcTimestamp();
        self::waitNextMillisecond();
        $this->db->entity('customers')
            ->insert(['id' => 'c-revert', 'country' => 'FR', 'age' => 7]);
        self::waitNextMillisecond();
        $to = self::utcTimestamp();

        $this->db->entity('customers')->revert(null, $from, $to);
        self::assertNull($this->db->entity('customers')->find('c-revert'));
    }

    #[Test]
    public function transaction_commits_callback_result(): void
    {
        $result = $this->db->transaction(function (MiracleDB $db): string {
            $db->entity('customers')->insert([
                'id' => 'c-txn-commit',
                'country' => 'FR',
                'age' => 21,
            ]);

            return 'done';
        });

        self::assertSame('done', $result);
        $row = $this->db->entity('customers')->find('c-txn-commit');
        self::assertNotNull($row);
        self::assertSame('21', (string) $row['age']);
    }

    #[Test]
    public function transaction_rolls_back_on_exception(): void
    {
        try {
            $this->db->transaction(function (MiracleDB $db): void {
                $db->entity('customers')->insert([
                    'id' => 'c-txn-rollback',
                    'country' => 'FR',
                    'age' => 22,
                ]);

                throw new \RuntimeException('boom');
            });
            self::fail('transaction() should rethrow callback exception');
        } catch (\RuntimeException $e) {
            self::assertSame('boom', $e->getMessage());
        }

        self::assertNull($this->db->entity('customers')->find('c-txn-rollback'));
    }

    #[Test]
    public function as_of_and_history_are_mutually_exclusive(): void
    {
        $this->expectException(\LogicException::class);
        $this->db->entity('customers')
            ->asOf('2025-01-01 00:00:00')
            ->history('2024-01-01 00:00:00', '2024-12-31 23:59:59');
    }

    #[Test]
    public function find_ignores_unrelated_builder_clauses(): void
    {
        // find() ignore limit/offset/groupBy/having/orderBy/distinct hérités
        // du builder courant (->limit(0)->find('x') ne renvoie pas null).
        // Les filtres where() sont gardés : voir find_keeps_where_filters.
        $this->db->entity('customers')->insert(['id' => 'c-001', 'country' => 'FR', 'age' => 25]);

        $row = $this->db->entity('customers')
            ->limit(0)                    // ne doit pas s'appliquer
            ->orderBy('age', 'DESC')      // ne doit pas s'appliquer
            ->find('c-001');

        self::assertNotNull($row, 'find() doit ignorer les clauses non-PK');
        self::assertSame('c-001', $row['id']);
    }

    /** @return list<\MiracleDB\FindOccurrence> */
    private function findWithIndexRetry(string $value): array
    {
        $deadline = microtime(true) + 8.0;
        $last = null;
        do {
            try {
                return $this->db->find($value);
            } catch (QueryException $e) {
                if ($e->sqlState !== '55000') {
                    throw $e;
                }
                $last = $e;
                usleep(100_000);
            }
        } while (microtime(true) < $deadline);

        throw $last ?? new \RuntimeException('global find index did not become ready');
    }

    // SelectAgg : close dette HAVING+alias

    #[Test]
    public function select_agg_count_star_with_alias(): void
    {
        $this->db->entity('customers')->insert(['id' => 'a', 'country' => 'FR', 'age' => 25]);
        $this->db->entity('customers')->insert(['id' => 'b', 'country' => 'FR', 'age' => 30]);
        $this->db->entity('customers')->insert(['id' => 'c', 'country' => 'DE', 'age' => 40]);

        $rows = $this->db->entity('customers')
            ->select('country')
            ->selectAgg('COUNT', '*', 'n')
            ->groupBy('country')
            ->orderBy('country')
            ->get();

        self::assertCount(2, $rows);
        self::assertSame('DE', $rows[0]['country']);
        self::assertSame('1', (string) $rows[0]['n']);
        self::assertSame('FR', $rows[1]['country']);
        self::assertSame('2', (string) $rows[1]['n']);
    }

    #[Test]
    public function select_agg_alias_referenceable_in_having(): void
    {
        // Le but original du chantier : `HAVING n > 1` doit marcher
        // quand `n` est défini via selectAgg dans le SELECT.
        $this->db->entity('customers')->insert(['id' => 'a', 'country' => 'FR', 'age' => 25]);
        $this->db->entity('customers')->insert(['id' => 'b', 'country' => 'FR', 'age' => 30]);
        $this->db->entity('customers')->insert(['id' => 'c', 'country' => 'DE', 'age' => 40]);

        $rows = $this->db->entity('customers')
            ->select('country')
            ->selectAgg('COUNT', '*', 'n')
            ->groupBy('country')
            ->having('n', '>', 1)
            ->get();

        // Seul FR a > 1 customers.
        self::assertCount(1, $rows);
        self::assertSame('FR', $rows[0]['country']);
        self::assertSame('2', (string) $rows[0]['n']);
    }

    #[Test]
    public function select_agg_min_max_with_alias(): void
    {
        $this->db->entity('customers')->insert(['id' => 'a', 'country' => 'FR', 'age' => 18]);
        $this->db->entity('customers')->insert(['id' => 'b', 'country' => 'FR', 'age' => 65]);
        $this->db->entity('customers')->insert(['id' => 'c', 'country' => 'FR', 'age' => 32]);

        $rows = $this->db->entity('customers')
            ->select('country')
            ->selectAgg('MIN', 'age', 'min_age')
            ->selectAgg('MAX', 'age', 'max_age')
            ->groupBy('country')
            ->get();

        self::assertCount(1, $rows);
        self::assertSame('FR', $rows[0]['country']);
        self::assertSame('18', (string) $rows[0]['min_age']);
        self::assertSame('65', (string) $rows[0]['max_age']);
    }

    #[Test]
    public function select_agg_sum_avg_with_alias(): void
    {
        // SUM(age) and AVG(age) of a bigint column are numeric, like PostgreSQL.
        $this->db->entity('customers')->insert(['id' => 'a', 'country' => 'FR', 'age' => 100]);
        $this->db->entity('customers')->insert(['id' => 'b', 'country' => 'FR', 'age' => 200]);
        $this->db->entity('customers')->insert(['id' => 'c', 'country' => 'FR', 'age' => 300]);

        $rows = $this->db->entity('customers')
            ->select('country')
            ->selectAgg('SUM', 'age', 'sum_age')
            ->selectAgg('AVG', 'age', 'avg_age')
            ->groupBy('country')
            ->get();

        self::assertCount(1, $rows);
        self::assertSame('FR', $rows[0]['country']);
        self::assertSame('600', (string) $rows[0]['sum_age']);
        self::assertSame(200.0, (float) $rows[0]['avg_age']);
    }

    #[Test]
    public function select_agg_stddev_variance_with_alias(): void
    {
        // VAR_POP/STDDEV_POP sur age. Dataset [2,4,4,4,5,5,7,9] :
        // var_pop = 4, stddev_pop = 2.
        foreach ([2, 4, 4, 4, 5, 5, 7, 9] as $i => $age) {
            $this->db->entity('customers')
                ->insert(['id' => "r{$i}", 'country' => 'FR', 'age' => $age]);
        }

        $rows = $this->db->entity('customers')
            ->selectAgg('VAR_POP', 'age', 'vp')
            ->selectAgg('STDDEV_POP', 'age', 'sp')
            ->get();

        self::assertCount(1, $rows);
        self::assertEqualsWithDelta(4.0, (float) $rows[0]['vp'], 1e-9);
        self::assertEqualsWithDelta(2.0, (float) $rows[0]['sp'], 1e-9);
    }

    #[Test]
    public function select_agg_refuses_invalid_function(): void
    {
        // STRING_AGG n'est pas supporté (SUM/AVG V0.17, STDDEV/VARIANCE V0.19 le sont).
        $this->expectException(\InvalidArgumentException::class);
        $this->db->entity('customers')->selectAgg('STRING_AGG', 'age', 'total');
    }

    #[Test]
    public function select_agg_refuses_star_except_count(): void
    {
        // Validation générique : seul COUNT accepte `*`. On vérifie que
        // CHAQUE autre agrégat rejette `*` (pas juste un représentant).
        foreach (['MIN', 'MAX', 'SUM', 'AVG', 'VAR_POP', 'STDDEV_SAMP', 'VARIANCE'] as $func) {
            try {
                $this->db->entity('customers')->selectAgg($func, '*', 'x');
                self::fail("{$func}(*) doit être rejeté");
            } catch (\InvalidArgumentException $e) {
                self::assertStringContainsString('*', $e->getMessage());
            }
        }
    }

    #[Test]
    public function select_agg_refuses_invalid_column(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->db->entity('customers')->selectAgg('COUNT', 'BadCol; DROP', 'n');
    }

    #[Test]
    public function select_agg_refuses_invalid_alias(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->db->entity('customers')->selectAgg('COUNT', '*', 'Bad-Alias');
    }

    private static function findFreePort(): int
    {
        $sock = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        if ($sock === false) {
            throw new \RuntimeException("failed to bind ephemeral port: {$errstr}");
        }
        $name = stream_socket_get_name($sock, false);
        fclose($sock);
        if ($name === false) {
            throw new \RuntimeException('failed to read ephemeral port name');
        }
        $parts = explode(':', $name);
        return (int) end($parts);
    }

    private static function waitNextMillisecond(): void
    {
        $start = (int) floor(microtime(true) * 1000);
        do {
            usleep(1_000);
        } while ((int) floor(microtime(true) * 1000) <= $start);
    }

    private static function utcTimestamp(): string
    {
        return \DateTimeImmutable::createFromFormat('U.u', sprintf('%.6F', microtime(true)))
            ->setTimezone(new \DateTimeZone('UTC'))
            ->format('Y-m-d H:i:s.v');
    }

    private static function utcDateTime(string $timestamp): \DateTimeImmutable
    {
        $dt = \DateTimeImmutable::createFromFormat(
            'Y-m-d H:i:s.v',
            $timestamp,
            new \DateTimeZone('UTC'),
        );
        if ($dt === false) {
            throw new \RuntimeException("failed to parse timestamp {$timestamp}");
        }

        return $dt;
    }

    private static function removeDir(string $dir): void
    {
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($items as $item) {
            if ($item->isDir()) {
                rmdir($item->getPathname());
            } else {
                unlink($item->getPathname());
            }
        }
        rmdir($dir);
    }
}
