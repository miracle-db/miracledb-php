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
 * Real-server tests of docs/guide/sdk-builder-schema-parity.md, sections 1
 * to 7, over PDO pgsql and the native protocol. The server runs with
 * `--require-auth` and three SCRAM accounts: `admin` (administrator),
 * `alice` (cross-tenant, granted on the test entities) and `bob` (tenant
 * `t1`, granted on the tenant-scoped entity).
 * Needs MDB_SERVER_BIN (skipped without it, failed with MDB_REQUIRE_E2E=1).
 */
final class BuilderSchemaParityE2ETest extends TestCase
{
    private const SCHEMA = <<<'YAML'
version: 1
entities:
  plan_rows:
    fields:
      id: { type: string, primary: true, required: true }
      label: { type: string }
  shoppers:
    fields:
      id: { type: string, primary: true, required: true }
      email: { type: string }
    indexes:
      - name: shoppers_email_idx
        fields: [email]
  payment_logs:
    fields:
      id: { type: string, primary: true, required: true }
      run: { type: string }
      email: { type: string }
      processor_response: { type: json }
  scores:
    fields:
      id: { type: string, primary: true, required: true }
      run: { type: string }
      v: { type: int64 }
  wallets:
    fields:
      id: { type: string, primary: true, required: true }
      balance: { type: int64 }
  tenant_notes:
    tenant_scoped: true
    fields:
      id: { type: string, primary: true, required: true }
      tenant_id: { type: string, required: true }
      body: { type: string }

YAML;

    private const ENTITIES = ['plan_rows', 'shoppers', 'payment_logs', 'scores', 'wallets'];

    private const PASSWORDS = ['admin' => 'parity-admin-pw', 'alice' => 'parity-alice-pw', 'bob' => 'parity-bob-pw'];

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
        $dir = sys_get_temp_dir() . '/mdb-php-parity-' . bin2hex(random_bytes(4));
        mkdir($dir . '/data', 0o777, true);
        file_put_contents($dir . '/schema.yaml', self::SCHEMA);
        $wal = $dir . '/data/wal.log';

        self::cli($bin, ['auth', 'init-scram', '--data', $wal, '--username', 'admin'], self::PASSWORDS['admin']);
        self::cli($bin, ['user', 'add', '--data', $wal, '--username', 'alice'], self::PASSWORDS['alice']);
        self::cli($bin, ['user', 'add', '--data', $wal, '--username', 'bob', '--tenant', 't1'], self::PASSWORDS['bob']);
        foreach (self::ENTITIES as $entity) {
            self::cli($bin, ['user', 'grant', '--data', $wal, '--username', 'alice', '--entity', $entity,
                '--read', '--write', '--revert']);
        }
        self::cli($bin, ['user', 'grant', '--data', $wal, '--username', 'bob', '--entity', 'tenant_notes',
            '--read', '--write', '--revert']);

        $probe = stream_socket_server('tcp://127.0.0.1:0');
        self::$nativePort = (int) substr(strrchr(stream_socket_get_name($probe, false), ':'), 1);
        fclose($probe);
        $command = [$bin, 'serve', '--host', '127.0.0.1', '--port', '0', '--native-port', (string) self::$nativePort,
            '--data', $wal, '--schema', $dir . '/schema.yaml', '--require-auth', '--calibration', 'report'];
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

        // Section 1, test 1: an entity with exactly 5 rows.
        $admin = self::db('postgres');
        for ($i = 1; $i <= 5; $i++) {
            $admin->entity('plan_rows')->insert(['id' => "r{$i}", 'label' => "row {$i}"]);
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

    /** @param list<string> $args */
    private static function cli(string $bin, array $args, ?string $stdin = null): void
    {
        $proc = proc_open([$bin, ...$args], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($proc)) {
            throw new \RuntimeException('failed to run ' . implode(' ', $args));
        }
        if ($stdin !== null) {
            fwrite($pipes[0], $stdin . "\n");
        }
        fclose($pipes[0]);
        stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        if (proc_close($proc) !== 0) {
            throw new \RuntimeException(implode(' ', array_slice($args, 0, 2)) . ' failed: ' . substr($stderr, -500));
        }
    }

    private static function config(string $protocol, string $user): ConnectionConfig
    {
        return new ConnectionConfig(
            host: '127.0.0.1',
            port: $protocol === 'native' ? self::$nativePort : self::$pgPort,
            database: 'app',
            user: $user,
            password: self::PASSWORDS[$user],
            sslMode: 'disable',
            protocol: $protocol,
        );
    }

    private static function db(string $protocol, string $user = 'admin'): MiracleDB
    {
        return new MiracleDB(new Connection(self::config($protocol, $user)));
    }

    /** @return array{MiracleDB, RecordingConnection} */
    private static function recorded(string $protocol, string $user = 'admin'): array
    {
        $connection = new RecordingConnection(self::config($protocol, $user));
        return [new MiracleDB($connection), $connection];
    }

    private static function runId(string $protocol): string
    {
        return $protocol[0] . bin2hex(random_bytes(4));
    }

    private static function show(MiracleDB $db, string $variable): string
    {
        $rows = $db->connection->query("SHOW {$variable}");
        return (string) reset($rows[0]);
    }

    private static function utcNow(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }

    /** Writes and window bounds are compared at millisecond precision. */
    private static function tick(): void
    {
        usleep(5_000);
    }

    private static function assertSqlState(string $expected, callable $call): void
    {
        try {
            $call();
        } catch (QueryException $e) {
            self::assertSame($expected, $e->sqlState, $e->getMessage());
            return;
        }
        self::fail("expected SQLSTATE {$expected}");
    }

    // ---- 1. Typed EXPLAIN result -------------------------------------------

    #[DataProvider('protocols')]
    public function testPlanOfFiveRowEntity(string $protocol): void
    {
        $plan = self::db($protocol)->entity('plan_rows')->plan();

        self::assertSame('project', $plan->planKind);
        self::assertSame(5, $plan->rowsScanned);
        self::assertContains($plan->confidence, ['low', 'medium', 'high']);
    }

    #[DataProvider('protocols')]
    public function testPlanWithBoundWhereSendsTheSameSqlAsGet(string $protocol): void
    {
        [$db, $connection] = self::recorded($protocol);
        $query = $db->entity('plan_rows')->where('label', 'row 2')->orderBy('id')->limit(3);

        $rows = $query->get();
        $plan = $query->plan();

        self::assertCount(1, $rows);
        self::assertNotSame('', $plan->planKind);
        self::assertSame('EXPLAIN ' . $connection->log[0]['sql'], $connection->log[1]['sql']);
        self::assertSame(['row 2'], $connection->log[1]['params']);
        self::assertSame($connection->log[0]['params'], $connection->log[1]['params']);
    }

    #[DataProvider('protocols')]
    public function testPlanRawKeepsEveryMetric(string $protocol): void
    {
        $plan = self::db($protocol)->entity('shoppers')->where('email', 'nobody@x')->plan();

        $metrics = array_column($plan->rawRows, 'metric');
        foreach (['plan_kind', 'access_path', 'rows_scanned', 'rows_returned', 'bytes_read', 'duration_ms',
            'cloud_cost_usd', 'confidence'] as $metric) {
            self::assertContains($metric, $metrics);
        }
        self::assertSame('plan_kind', $metrics[0]);
        foreach ($plan->rawRows as $row) {
            self::assertSame($row['value'], $plan->raw[$row['metric']] ?? null, 'single-valued metric');
        }
    }

    #[DataProvider('protocols')]
    public function testPlanOnSecondaryIndexHasAccessPaths(string $protocol): void
    {
        $db = self::db($protocol);
        $run = self::runId($protocol);
        $db->entity('shoppers')->insert(['id' => "{$run}-1", 'email' => "{$run}@x"]);

        $plan = $db->entity('shoppers')->where('email', "{$run}@x")->plan();

        self::assertNotSame([], $plan->accessPaths);
        self::assertStringContainsString('shoppers_email_idx', $plan->accessPaths[0]->accessPath);
        self::assertNotNull($plan->accessPaths[0]->indexState);
    }

    // ---- 2. Session guardrails ---------------------------------------------

    #[DataProvider('protocols')]
    public function testMaxQueryCostRefusesThenResetAllows(string $protocol): void
    {
        $db = self::db($protocol);
        $plan = $db->entity('plan_rows')->plan();

        $db->setMaxQueryCost(max(0, $plan->durationMs - 1));
        self::assertSqlState('54000', fn () => $db->entity('plan_rows')->get());
        // The connection stays usable after the refusal.
        self::assertSame('1', (string) reset($db->connection->query('SELECT 1 AS one')[0]));

        $db->setMaxQueryCost(null);
        self::assertCount(5, $db->entity('plan_rows')->get());
    }

    #[DataProvider('protocols')]
    public function testMaxBytesReadSendsBytesAndShowReturnsIt(string $protocol): void
    {
        [$db, $connection] = self::recorded($protocol);
        $serverWide = self::show($db, 'miracle.max_bytes_read');

        $db->setMaxBytesRead('1 KB');
        self::assertSame('SET miracle.max_bytes_read = 1024', end($connection->log)['sql']);
        self::assertSame('1024', self::show($db, 'miracle.max_bytes_read'));

        $db->setMaxBytesRead(null);
        self::assertSame('RESET miracle.max_bytes_read', $connection->log[count($connection->log) - 1]['sql']);
        self::assertSame($serverWide, self::show($db, 'miracle.max_bytes_read'));
    }

    #[DataProvider('protocols')]
    public function testMaxTemporalWindowRefusesWideHistory(string $protocol): void
    {
        $db = self::db($protocol);
        $db->setMaxTemporalWindow('1s');
        try {
            $now = self::utcNow();
            self::assertSqlState('54000', fn () => $db->entity('plan_rows')
                ->history($now->modify('-1 minute'), $now)->get());
            $db->entity('plan_rows')->history($now->modify('-500 milliseconds'), $now)->get();
        } finally {
            $db->setMaxTemporalWindow(null);
        }
        $now = self::utcNow();
        $db->entity('plan_rows')->history($now->modify('-1 minute'), $now)->get();
        self::addToAssertionCount(1);
    }

    #[DataProvider('protocols')]
    public function testGuardrailsOnTransactionHandleUseSetLocal(string $protocol): void
    {
        [$db, $connection] = self::recorded($protocol);
        $serverWide = self::show($db, 'miracle.max_bytes_read');
        $serverCost = self::show($db, 'miracle.max_query_cost_ms');

        $inside = $db->transaction(function (MiracleDB $tx): array {
            $tx->setMaxBytesRead('2 KB')->setMaxQueryCost('3s');
            return [self::show($tx, 'miracle.max_bytes_read'), self::show($tx, 'miracle.max_query_cost_ms')];
        });

        self::assertSame(['2048', '3000'], $inside);
        self::assertContains('SET LOCAL miracle.max_bytes_read = 2048', array_column($connection->log, 'sql'));
        self::assertContains('SET LOCAL miracle.max_query_cost_ms = 3000', array_column($connection->log, 'sql'));
        self::assertSame($serverWide, self::show($db, 'miracle.max_bytes_read'));
        self::assertSame($serverCost, self::show($db, 'miracle.max_query_cost_ms'));
    }

    #[DataProvider('protocols')]
    public function testClearingOnTransactionHandleIsRefusedAndLeavesTheConnectionUnchanged(string $protocol): void
    {
        [$db, $connection] = self::recorded($protocol);
        $serverWide = self::show($db, 'miracle.max_bytes_read');

        $refused = $db->transaction(function (MiracleDB $tx) use ($connection): ?string {
            $tx->setMaxBytesRead('4 KB');
            $before = count($connection->log);
            try {
                $tx->setMaxBytesRead(null);
            } catch (\LogicException $e) {
                self::assertCount($before, $connection->log, 'the refusal sends nothing');
                self::assertSame('4096', self::show($tx, 'miracle.max_bytes_read'));
                return $e->getMessage();
            }
            return null;
        });

        self::assertNotNull($refused);
        self::assertNotContains('RESET miracle.max_bytes_read', array_column($connection->log, 'sql'));
        // The next user of this connection sees the server-wide value.
        self::assertSame($serverWide, self::show($db, 'miracle.max_bytes_read'));
        self::assertCount(5, $db->entity('plan_rows')->get());
    }

    #[DataProvider('protocols')]
    public function testInvalidGuardrailInputSendsNoSql(string $protocol): void
    {
        [$db, $connection] = self::recorded($protocol);
        foreach (['setMaxQueryCost', 'setMaxBytesRead', 'setMaxTemporalWindow', 'setStatementTimeout'] as $setter) {
            foreach ([-1, '10 parsecs', '1.5s', '99999999999999999999'] as $value) {
                try {
                    $db->{$setter}($value);
                    self::fail("{$setter} accepted " . var_export($value, true));
                } catch (\InvalidArgumentException) {
                }
            }
        }
        self::assertSame([], $connection->log);
    }

    // ---- 3. JSON path filter -----------------------------------------------

    /** @return list<string> */
    private static function seedPayments(MiracleDB $db, string $run): array
    {
        $rows = [
            'a' => ['response_code' => '00', 'card' => ['brand' => 'visa']],
            'b' => ['response_code' => '00', 'card' => ['brand' => 'mc']],
            'c' => ['response_code' => "05-{$run}", 'card' => ['brand' => 'visa']],
        ];
        foreach ($rows as $suffix => $json) {
            $db->connection->execute(
                'INSERT INTO payment_logs (id, run, processor_response) VALUES (?, ?, ?)',
                ["{$run}-{$suffix}", $run, json_encode($json, JSON_THROW_ON_ERROR)],
            );
        }
        return array_map(fn (string $s): string => "{$run}-{$s}", array_keys($rows));
    }

    /** @param list<array<string, mixed>> $rows @return list<string> */
    private static function ids(array $rows): array
    {
        $ids = array_map(fn (array $r): string => (string) $r['id'], $rows);
        sort($ids);
        return $ids;
    }

    #[DataProvider('protocols')]
    public function testWhereJsonEqualityNotEqualAndTwoLevels(string $protocol): void
    {
        $db = self::db($protocol);
        $run = self::runId($protocol);
        [$a, $b, $c] = self::seedPayments($db, $run);

        self::assertSame([$a, $b], self::ids($db->entity('payment_logs')->where('run', $run)
            ->whereJson('processor_response.response_code', '00')->get()));
        self::assertSame([$c], self::ids($db->entity('payment_logs')->where('run', $run)
            ->whereJson('processor_response.response_code', '!=', '00')->get()));
        self::assertSame([$a, $c], self::ids($db->entity('payment_logs')->where('run', $run)
            ->whereJson('processor_response.card.brand', 'visa')->get()));
    }

    #[DataProvider('protocols')]
    public function testOrWhereJsonWithPlainWhereReturnsTheUnion(string $protocol): void
    {
        $db = self::db($protocol);
        $run = self::runId($protocol);
        [$a, , $c] = self::seedPayments($db, $run);

        self::assertSame([$a, $c], self::ids($db->entity('payment_logs')->where('id', $a)
            ->orWhereJson('processor_response.response_code', "05-{$run}")->get()));
    }

    #[DataProvider('protocols')]
    public function testWhereJsonRefusalsSendNoSql(string $protocol): void
    {
        [$db, $connection] = self::recorded($protocol);
        $cases = [
            ['processor_response', '00'],
            ['processor_response..response_code', '00'],
            ["processor_response.resp'onse", '00'],
            ['processor_response.response_code', '<', '00'],
            ['processor_response.response_code', '=', null],
            ['processor_response.response_code', ['00']],
        ];
        foreach ($cases as $args) {
            try {
                $db->entity('payment_logs')->whereJson(...$args)->get();
                self::fail('accepted ' . json_encode($args));
            } catch (\InvalidArgumentException) {
            }
        }
        self::assertSame([], $connection->log);
    }

    // ---- 4. NULLS FIRST / NULLS LAST ---------------------------------------

    #[DataProvider('protocols')]
    public function testOrderByNulls(string $protocol): void
    {
        [$db, $connection] = self::recorded($protocol);
        $run = self::runId($protocol);
        foreach (['one' => 1, 'two' => 2, 'none' => null] as $suffix => $v) {
            $db->entity('scores')->insert(['id' => "{$run}-{$suffix}", 'run' => $run, 'v' => $v]);
        }
        $values = fn (array $rows): array => array_map(
            fn (array $r): ?string => $r['v'] === null ? null : (string) $r['v'],
            $rows,
        );

        self::assertSame([null, '1', '2'], $values($db->entity('scores')->where('run', $run)
            ->orderBy('v', 'ASC', 'FIRST')->get()));
        self::assertSame(['2', '1', null], $values($db->entity('scores')->where('run', $run)
            ->orderBy('v', 'desc', 'last')->get()));
        self::assertSame(['1', '2', null], $values($db->entity('scores')->where('run', $run)
            ->orderBy('v')->get()));

        $before = count($connection->log);
        try {
            $db->entity('scores')->orderBy('v', 'ASC', 'MIDDLE')->get();
            self::fail('MIDDLE accepted');
        } catch (\InvalidArgumentException) {
        }
        self::assertCount($before, $connection->log);
    }

    // ---- 5. Field history --------------------------------------------------

    #[DataProvider('protocols')]
    public function testFieldHistoryReturnsEveryVersionOfOneKey(string $protocol): void
    {
        [$db, $connection] = self::recorded($protocol);
        $run = self::runId($protocol);
        $db->entity('wallets')->insert(['id' => "{$run}-w", 'balance' => 10]);
        $db->entity('wallets')->insert(['id' => "{$run}-other", 'balance' => 99]);
        $db->entity('wallets')->where('id', "{$run}-w")->update(['balance' => 20]);
        $db->entity('wallets')->where('id', "{$run}-w")->update(['balance' => 30]);
        self::tick();

        $rows = $db->entity('wallets')
            ->where('id', "{$run}-w")
            ->select('id')
            ->orderBy('balance', 'DESC')
            ->limit(1)
            ->fieldHistory('balance');

        self::assertCount(3, $rows);
        $balances = array_map(fn (array $r): string => (string) $r['balance'], $rows);
        sort($balances);
        self::assertSame(['10', '20', '30'], $balances);
        foreach ($rows as $row) {
            self::assertSame("{$run}-w", $row['id']);
            self::assertSame(['id', 'balance'], array_keys($row));
        }

        $before = count($connection->log);
        try {
            $db->entity('wallets')->fieldHistory('Balance; DROP');
            self::fail('invalid field accepted');
        } catch (\InvalidArgumentException) {
        }
        self::assertCount($before, $connection->log);
    }

    #[DataProvider('protocols')]
    public function testFieldHistoryUnderTemporalWindowLimit(string $protocol): void
    {
        $db = self::db($protocol);
        $run = self::runId($protocol);
        $db->entity('wallets')->insert(['id' => "{$run}-w", 'balance' => 1]);
        self::tick();

        $db->setMaxTemporalWindow('1s');
        try {
            self::assertSqlState('54000', fn () => $db->entity('wallets')->where('id', "{$run}-w")
                ->fieldHistory('balance'));
            $now = self::utcNow();
            $rows = $db->entity('wallets')->where('id', "{$run}-w")
                ->fieldHistory('balance', $now->modify('-900 milliseconds'), $now);
            self::assertCount(1, $rows);
        } finally {
            $db->setMaxTemporalWindow(null);
        }
    }

    // ---- 6. REVERT ---------------------------------------------------------

    /** libpq reads no row count from a `REVERT <n>` tag: exact over native only. */
    private static function assertAppliedCount(int $expected, \MiracleDB\RevertResult $result, string $protocol): void
    {
        if ($protocol === 'native') {
            self::assertTrue($result->appliedKnown);
            self::assertSame($expected, $result->applied);
            return;
        }
        self::assertFalse($result->appliedKnown);
        self::assertSame(0, $result->applied);
    }

    #[DataProvider('protocols')]
    public function testRevertUndoesTheWindowOnly(string $protocol): void
    {
        $db = self::db($protocol);
        $run = self::runId($protocol);
        $db->entity('wallets')->insert(['id' => "{$run}-before", 'balance' => 1]);
        self::tick();
        $from = self::utcNow();
        self::tick();
        $db->entity('wallets')->insert(['id' => "{$run}-in1", 'balance' => 2]);
        $db->entity('wallets')->insert(['id' => "{$run}-in2", 'balance' => 3]);
        self::tick();
        $to = self::utcNow();

        $result = $db->revert('wallets')->between($from, $to)->execute();

        self::assertAppliedCount(2, $result, $protocol);
        self::assertNull($db->entity('wallets')->find("{$run}-in1"));
        self::assertNull($db->entity('wallets')->find("{$run}-in2"));
        self::assertNotNull($db->entity('wallets')->find("{$run}-before"));
    }

    #[DataProvider('protocols')]
    public function testRevertWithActorUndoesOnlyThatActor(string $protocol): void
    {
        $admin = self::db($protocol);
        $alice = self::db($protocol, 'alice');
        $run = self::runId($protocol);
        self::tick();
        $from = self::utcNow();
        self::tick();
        $alice->entity('wallets')->insert(['id' => "{$run}-alice", 'balance' => 1]);
        $admin->entity('wallets')->insert(['id' => "{$run}-admin", 'balance' => 2]);
        self::tick();
        $to = self::utcNow();

        $result = $admin->revert('wallets')->actor('alice')->between($from, $to)->execute();

        self::assertAppliedCount(1, $result, $protocol);
        self::assertNull($admin->entity('wallets')->find("{$run}-alice"));
        self::assertNotNull($admin->entity('wallets')->find("{$run}-admin"));
    }

    #[DataProvider('protocols')]
    public function testRevertActorWithQuoteIsDoubledAndAccepted(string $protocol): void
    {
        $db = self::db($protocol);
        $to = self::utcNow();
        $builder = $db->revert('wallets')->actor("o'brien")->between($to->modify('-1 second'), $to);

        self::assertStringContainsString("WHERE actor = 'o''brien' BETWEEN", $builder->toSql());
        self::assertAppliedCount(0, $builder->execute(), $protocol);
    }

    #[DataProvider('protocols')]
    public function testRevertRefusalsSendNoSql(string $protocol): void
    {
        [$db, $connection] = self::recorded($protocol);
        $refusals = [
            fn () => $db->revert('wallets')->execute(),
            fn () => $db->revert('wallets')->between('2026-01-02 00:00:01', '2026-01-02 00:00:00'),
            fn () => $db->revert('Wallets'),
            fn () => $db->revert('wal-lets'),
        ];
        foreach ($refusals as $i => $refusal) {
            try {
                $refusal();
                self::fail("refusal {$i} accepted");
            } catch (\InvalidArgumentException) {
            }
        }
        $insideTransaction = null;
        $db->transaction(function (MiracleDB $tx) use (&$insideTransaction): void {
            try {
                $tx->revert('wallets')->between('2026-01-02 00:00:00', '2026-01-02 00:00:01')->execute();
            } catch (QueryException $e) {
                $insideTransaction = $e;
            }
        });
        self::assertSame('0A000', $insideTransaction?->sqlState);
        self::assertSame([], $connection->log, 'BEGIN/COMMIT are transaction control, not logged');
    }

    #[DataProvider('protocols')]
    public function testNonAdminRevertOnTenantScopedEntityIs0A000(string $protocol): void
    {
        $bob = self::db($protocol, 'bob');
        $to = self::utcNow();

        self::assertSqlState('0A000', fn () => $bob->revert('tenant_notes')
            ->between($to->modify('-1 second'), $to)->execute());
        // The connection stays usable.
        self::assertSame('1', (string) reset($bob->connection->query('SELECT 1 AS one')[0]));
    }

    // ---- 6b. REVERT PREVIEW -------------------------------------------------

    /**
     * PDO pgsql sends Extended Query (Parse/Bind/Execute) by default and
     * Simple Query with emulated prepares; native is the third wire.
     *
     * @return array<string, array{string}>
     */
    public static function previewProtocols(): array
    {
        return ['extended' => ['extended'], 'simple' => ['simple'], 'native' => ['native']];
    }

    private static function previewDb(string $protocol, string $user = 'admin'): MiracleDB
    {
        $db = self::db($protocol === 'native' ? 'native' : 'postgres', $user);
        if ($protocol === 'simple') {
            $db->connection->pdo()->setAttribute(\PDO::ATTR_EMULATE_PREPARES, true);
        }
        return $db;
    }

    #[DataProvider('previewProtocols')]
    public function testRevertPreviewListsTheWindowAndChangesNothing(string $protocol): void
    {
        $db = self::previewDb($protocol);
        $run = self::runId($protocol);
        $wallets = fn () => $db->entity('wallets');
        $wallets()->insert(['id' => "{$run}-u", 'balance' => 1]);
        $wallets()->insert(['id' => "{$run}-d", 'balance' => 2]);
        self::tick();
        $from = self::utcNow();
        self::tick();
        $wallets()->where('id', "{$run}-u")->update(['balance' => 10]);
        $wallets()->where('id', "{$run}-d")->delete();
        $wallets()->insert(['id' => "{$run}-i", 'balance' => 5]);
        self::tick();
        $to = self::utcNow();
        $builder = $db->revert('wallets')->between($from, $to);

        $preview = $builder->preview();

        self::assertSame(3, $preview->count);
        self::assertSame(["{$run}-d", "{$run}-i", "{$run}-u"], array_map(fn ($r): string => $r->primaryKey, $preview->rows));
        self::assertSame(['restore', 'delete', 'update'], array_map(fn ($r): string => $r->action, $preview->rows));
        [$restore, $delete, $update] = $preview->rows;
        self::assertNull($restore->current);
        self::assertEquals(['id' => "{$run}-d", 'balance' => 2], $restore->restored);
        self::assertEquals(['id' => "{$run}-i", 'balance' => 5], $delete->current);
        self::assertNull($delete->restored);
        self::assertEquals(['id' => "{$run}-u", 'balance' => 10], $update->current);
        self::assertEquals(['id' => "{$run}-u", 'balance' => 1], $update->restored);

        // Read-only: data unchanged, and a second preview sees the same plan.
        self::assertSame(10, (int) $wallets()->find("{$run}-u")['balance']);
        self::assertNull($wallets()->find("{$run}-d"));
        self::assertNotNull($wallets()->find("{$run}-i"));
        self::assertEquals($preview, $builder->preview());

        $result = $builder->execute();

        if ($protocol === 'native') {
            self::assertTrue($result->appliedKnown);
            self::assertSame($preview->count, $result->applied);
        } else {
            self::assertFalse($result->appliedKnown);
        }
        // What execute() did is exactly what preview() listed.
        self::assertSame(1, (int) $wallets()->find("{$run}-u")['balance']);
        self::assertSame(2, (int) $wallets()->find("{$run}-d")['balance']);
        self::assertNull($wallets()->find("{$run}-i"));
    }

    #[DataProvider('previewProtocols')]
    public function testRevertPreviewCountMatchesExecuteOverNative(string $protocol): void
    {
        // Same window previewed over $protocol, executed over native, which
        // reports the exact applied count on every wire's behalf.
        $db = self::previewDb($protocol);
        $native = self::db('native');
        $run = self::runId($protocol);
        self::tick();
        $from = self::utcNow();
        self::tick();
        for ($i = 0; $i < 4; $i++) {
            $db->entity('wallets')->insert(['id' => "{$run}-{$i}", 'balance' => $i]);
        }
        $db->entity('wallets')->where('id', "{$run}-0")->update(['balance' => 100]);
        self::tick();
        $to = self::utcNow();

        $preview = $db->revert('wallets')->between($from, $to)->preview();
        $result = $native->revert('wallets')->between($from, $to)->execute();

        self::assertSame(4, $preview->count);
        self::assertSame($preview->count, $result->applied);
    }

    #[DataProvider('previewProtocols')]
    public function testRevertPreviewWithActorListsOnlyThatActor(string $protocol): void
    {
        $admin = self::previewDb($protocol);
        $alice = self::previewDb($protocol, 'alice');
        $run = self::runId($protocol);
        self::tick();
        $from = self::utcNow();
        self::tick();
        $alice->entity('wallets')->insert(['id' => "{$run}-alice", 'balance' => 1]);
        $admin->entity('wallets')->insert(['id' => "{$run}-admin", 'balance' => 2]);
        self::tick();
        $to = self::utcNow();

        $preview = $admin->revert('wallets')->actor('alice')->between($from, $to)->preview();

        self::assertSame(1, $preview->count);
        self::assertSame("{$run}-alice", $preview->rows[0]->primaryKey);
        self::assertSame('delete', $preview->rows[0]->action);
        self::assertNotNull($admin->entity('wallets')->find("{$run}-alice"));
        self::assertSame(2, $admin->revert('wallets')->between($from, $to)->preview()->count);
    }

    #[DataProvider('protocols')]
    public function testRevertPreviewInsideTransactionIs0A000AndSendsNothing(string $protocol): void
    {
        [$db, $connection] = self::recorded($protocol);
        $refusal = null;
        $db->transaction(function (MiracleDB $tx) use (&$refusal): void {
            try {
                $tx->revert('wallets')->between('2026-01-02 00:00:00', '2026-01-02 00:00:01')->preview();
            } catch (QueryException $e) {
                $refusal = $e;
            }
            // The transaction stays usable.
            $tx->connection->query('SELECT 1 AS one');
        });
        self::assertSame('0A000', $refusal?->sqlState);
        self::assertStringEndsWith(' PREVIEW', (string) $refusal?->sql);
        self::assertSame(['SELECT 1 AS one'], array_column($connection->log, 'sql'));
    }

    #[DataProvider('protocols')]
    public function testServerRefusesPreviewInsideRawTransaction(string $protocol): void
    {
        // Bypasses the SDK guard: the server itself refuses PREVIEW in BEGIN.
        $db = self::db($protocol);
        $sql = $db->revert('wallets')->between('2026-01-02 00:00:00', '2026-01-02 00:00:01')->toSql() . ' PREVIEW';
        $db->connection->executeTransactionControl('BEGIN');
        try {
            self::assertSqlState('0A000', fn () => $db->connection->query($sql));
        } finally {
            $db->connection->executeTransactionControl('ROLLBACK');
        }
        self::assertSame('1', (string) reset($db->connection->query('SELECT 1 AS one')[0]));
    }

    // ---- 7. Schema describe / findFields -----------------------------------

    #[DataProvider('protocols')]
    public function testDescribeAndFindFields(string $protocol): void
    {
        [$db, $connection] = self::recorded($protocol);
        $schema = $db->schema();

        $shoppers = $schema->describe('shoppers');
        self::assertNotNull($shoppers);
        self::assertSame('shoppers', $shoppers->entity);
        self::assertSame(2, $shoppers->fields);
        self::assertSame('id', $shoppers->primaryKey);
        self::assertFalse($shoppers->tenantScoped);
        self::assertTrue($schema->describe('tenant_notes')?->tenantScoped);
        self::assertNull($schema->describe('no_such_entity'));

        $before = count($connection->log);
        try {
            $schema->describe('Bad-Name');
            self::fail('invalid name accepted');
        } catch (\InvalidArgumentException) {
        }
        self::assertCount($before, $connection->log);

        $emails = $schema->findFields('email');
        $entities = array_map(fn ($f): string => $f->entity, $emails);
        sort($entities);
        self::assertSame(['payment_logs', 'shoppers'], $entities);
        foreach ($emails as $field) {
            self::assertSame('email', $field->field);
        }
        self::assertSame([], $schema->findFields('no_such_field'));
        self::assertSame(['SHOW ENTITIES', 'SHOW ENTITIES', 'SHOW ENTITIES', 'SHOW FIELDS', 'SHOW FIELDS'],
            array_column($connection->log, 'sql'));
    }
}

/** Records every statement the SDK sends (transaction control excluded), then runs it. */
final class RecordingConnection extends Connection
{
    /** @var list<array{sql: string, params: array<int|string, mixed>}> */
    public array $log = [];

    public function query(string $sql, array $params = []): array
    {
        $this->log[] = ['sql' => $sql, 'params' => $params];
        return parent::query($sql, $params);
    }

    public function execute(string $sql, array $params = []): int
    {
        $this->log[] = ['sql' => $sql, 'params' => $params];
        return parent::execute($sql, $params);
    }
}
