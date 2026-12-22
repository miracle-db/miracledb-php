<?php

declare(strict_types=1);

namespace MiracleDB\Tests;

use MiracleDB\Connection;
use MiracleDB\ConnectionConfig;
use MiracleDB\CopyText;
use MiracleDB\MiracleDB;
use MiracleDB\QueryException;
use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Errors, LISTEN/NOTIFY and COPY (docs/guide/sdk-errors-notify-copy.md)
 * without a real server: COPY text escaping, channel and identifier
 * validation before any SQL, the retryable rule, libpq error parsing, and
 * the native ERROR / NOTIFY frames from the scripted server.
 */
final class ErrorsNotifyCopyTest extends TestCase
{
    /** @var list<string> */
    private array $sent = [];

    /** @var resource|null */
    private $fake = null;
    /** @var array<int, resource> */
    private array $fakePipes = [];

    protected function tearDown(): void
    {
        if (is_resource($this->fake)) {
            foreach ($this->fakePipes as $pipe) {
                fclose($pipe);
            }
            proc_terminate($this->fake);
            proc_close($this->fake);
        }
    }

    #[Test]
    public function copyValuesAreEscaped(): void
    {
        self::assertSame('\N', CopyText::encodeValue(null));
        self::assertSame('a\tb\nc\rd\\\\e', CopyText::encodeValue("a\tb\nc\rd\\e"));
        self::assertSame('\b\f\v', CopyText::encodeValue("\x08\x0C\x0B"));
        // The two-character text `\N` is a value, not NULL.
        self::assertSame('\\\\N', CopyText::encodeValue('\N'));
        self::assertSame('', CopyText::encodeValue(''));
        self::assertSame('t', CopyText::encodeValue(true));
        self::assertSame('f', CopyText::encodeValue(false));
        self::assertSame('-42', CopyText::encodeValue(-42));
        self::assertSame('1.5', CopyText::encodeValue(1.5));
        self::assertSame('1.0', CopyText::encodeValue(1.0));
        self::assertSame('Infinity', CopyText::encodeValue(INF));
        self::assertSame('NaN', CopyText::encodeValue(NAN));
        self::assertSame("1\t\\N\tx\\ty\n", CopyText::encodeRow([1, null, "x\ty"], 3, 1));
    }

    #[Test]
    public function malformedCopyRowsAreRefused(): void
    {
        try {
            CopyText::encodeRow([1, 2], 3, 7);
            self::fail('short row accepted');
        } catch (\InvalidArgumentException $e) {
            self::assertSame('copyFrom() row 7 has 2 values for 3 columns', $e->getMessage());
        }
        $this->expectException(\InvalidArgumentException::class);
        CopyText::encodeValue([1]);
    }

    #[Test]
    public function copyLinesAreDecoded(): void
    {
        self::assertSame(['1', null, "x\ty", '\N', ''], CopyText::decodeLine("1\t\\N\tx\\ty\t\\\\N\t"));
        self::assertSame(["a\nb\rc\\d"], CopyText::decodeLine('a\nb\rc\\\\d'));
        self::assertSame(["\x08\x0C\x0B"], CopyText::decodeLine('\b\f\v'));
        self::assertSame(['A', 'B', "\0"], CopyText::decodeLine("\\101\t\\x42\t\\0"));
        self::assertSame([',', 'q'], CopyText::decodeLine("\\,\t\\q"));
    }

    #[Test]
    public function encodeThenDecodeKeepsEveryValue(): void
    {
        $alphabet = ["\t", "\n", "\r", '\\', 'N', 'a', ' ', "\x08", "\x0B", "\x0C", 'é', '0', '7', 'x'];
        mt_srand(7);
        for ($i = 0; $i < 500; $i++) {
            $row = [];
            for ($f = 0; $f < 3; $f++) {
                if (mt_rand(0, 9) === 0) {
                    $row[] = null;
                    continue;
                }
                $value = '';
                for ($c = mt_rand(0, 12); $c > 0; $c--) {
                    $value .= $alphabet[mt_rand(0, count($alphabet) - 1)];
                }
                $row[] = $value;
            }
            $line = CopyText::encodeRow($row, 3, $i + 1);
            self::assertSame(1, substr_count($line, "\n"), 'one line per row');
            self::assertSame($row, CopyText::decodeLine(substr($line, 0, -1)));
        }
    }

    /** @return array<string, array{string}> */
    public static function invalidChannels(): array
    {
        return [
            'empty' => [''],
            'digit first' => ['1jobs'],
            'dash' => ['jobs-1'],
            'space' => ['jobs 1'],
            'quote' => ['jobs"'],
            'semicolon' => ['jobs;DROP'],
            'dot' => ['a.b'],
            'non-ascii' => ['jöbs'],
            '64 bytes' => [str_repeat('a', 64)],
        ];
    }

    #[Test]
    #[DataProvider('invalidChannels')]
    public function invalidChannelIsRefusedBeforeAnySql(string $channel): void
    {
        $db = $this->db();
        foreach ([
            fn () => $db->listen($channel, static fn () => null),
            fn () => $db->notify($channel, 'x'),
        ] as $call) {
            try {
                $call();
                self::fail("channel `{$channel}` accepted");
            } catch (\InvalidArgumentException $e) {
                self::assertStringContainsString('invalid channel name', $e->getMessage());
            }
        }
        self::assertSame([], $this->sent);
    }

    #[Test]
    public function validChannelsAreAccepted(): void
    {
        foreach (['jobs', '_x', 'Jobs_2', str_repeat('a', 63)] as $channel) {
            Connection::validateChannel($channel);
        }
        $db = $this->db();
        $subscription = $db->listen('Jobs_2', static fn () => null);
        $db->notify('Jobs_2', "pay'load");
        $subscription->unsubscribe();
        $subscription->unsubscribe();
        self::assertFalse($subscription->isActive());
        // Payload bound, never in the text; one UNLISTEN for two calls.
        self::assertSame(['LISTEN "Jobs_2"', 'SELECT pg_notify(?, ?)', 'UNLISTEN "Jobs_2"'], $this->sent);
    }

    #[Test]
    public function listenOncePerChannelAndUnlistenWithTheLastCallback(): void
    {
        $db = $this->db();
        $first = $db->listen('jobs', static fn () => null);
        $second = $db->listen('jobs', static fn () => null);
        $first->unsubscribe();
        self::assertSame(['LISTEN "jobs"'], $this->sent);
        $second->unsubscribe();
        self::assertSame(['LISTEN "jobs"', 'UNLISTEN "jobs"'], $this->sent);
    }

    /** @return array<string, array{0: string, 1: list<string>}> */
    public static function invalidCopyTargets(): array
    {
        return [
            'quoted table' => ['t"; DROP TABLE x; --', ['id']],
            'upper table' => ['Items', ['id']],
            'no columns' => ['items', []],
            'bad column' => ['items', ['id', 'v"']],
            'duplicate column' => ['items', ['id', 'id']],
        ];
    }

    /** @param list<string> $columns */
    #[Test]
    #[DataProvider('invalidCopyTargets')]
    public function copyIdentifiersAreValidatedBeforeAnySql(string $table, array $columns): void
    {
        $db = $this->db();
        $read = false;
        $rows = (static function () use (&$read) {
            $read = true;
            yield [1];
        })();
        try {
            $db->copyFrom($table, $columns, $rows);
            self::fail('invalid COPY target accepted');
        } catch (\InvalidArgumentException) {
        }
        self::assertFalse($read, 'rows read before validation');
        self::assertSame([], $this->sent);
    }

    #[Test]
    public function copyToRefusesSeveralStatements(): void
    {
        $db = $this->db();
        $this->expectException(\InvalidArgumentException::class);
        $db->copyTo('SELECT 1; DELETE FROM items', static fn () => null);
    }

    #[Test]
    public function badRowIsRefusedBeforeAnySql(): void
    {
        $db = $this->db();
        try {
            $db->copyFrom('items', ['id', 'v'], [[1, 'a'], ['id' => 2]]);
            self::fail('row without `v` accepted');
        } catch (\InvalidArgumentException $e) {
            self::assertSame('copyFrom() row 2 has no value for column `v`', $e->getMessage());
        }
        self::assertSame([], $this->sent);
    }

    #[Test]
    public function mappingRowsWithMissingOrExtraKeysAreRefused(): void
    {
        $db = $this->db();
        foreach ([
            [['id' => 1], 'copyFrom() row 1 has no value for column `v`'],
            [['id' => 1, 'v' => 'a', 'extra' => 2], 'copyFrom() row 1 has key `extra`, which is not a copied column'],
            [['id' => 1, 'v' => 'a', 0 => 'x'], 'copyFrom() row 1 has key `0`, which is not a copied column'],
            [[1, 'a', 'b'], 'copyFrom() row 1 has 3 values for 2 columns'],
            [[1, new \stdClass()], 'copyFrom() row 1: unsupported value of type stdClass'],
        ] as [$row, $message]) {
            try {
                $db->copyFrom('items', ['id', 'v'], [$row]);
                self::fail('row accepted: ' . json_encode($row));
            } catch (\InvalidArgumentException $e) {
                self::assertStringStartsWith($message, $e->getMessage());
            }
        }
        self::assertSame([], $this->sent);
    }

    #[Test]
    public function dateTimesAreWrittenWithTheirOffset(): void
    {
        self::assertSame(
            '2026-01-02 03:04:05.500000+01:00',
            CopyText::encodeValue(new \DateTimeImmutable('2026-01-02 03:04:05.5', new \DateTimeZone('+01:00'))),
        );
        self::assertSame(
            '2026-07-01 12:00:00.000000+02:00',
            CopyText::encodeValue(new \DateTime('2026-07-01 12:00:00', new \DateTimeZone('Europe/Paris'))),
        );
        self::assertSame('2026-01-01 00:00:00.000000+00:00', CopyText::encodeValue(new \DateTimeImmutable('2026-01-01', new \DateTimeZone('UTC'))));
    }

    #[Test]
    public function spoolFileIsPrivateAndRemoved(): void
    {
        $db = $this->db();
        $seen = [];
        $rows = (static function () use (&$seen) {
            yield [1, 'a'];
            $directory = Connection::spoolDirectory();
            self::assertNotNull($directory);
            $seen['dir'] = fileperms($directory) & 0777;
            $files = glob($directory . '/*');
            self::assertCount(1, $files);
            $seen['file'] = fileperms($files[0]) & 0777;
            $seen['under'] = str_starts_with($directory, rtrim(sys_get_temp_dir(), '/') . '/miracledb-copy-');
            throw new \DomainException('source failed');
        })();
        try {
            $db->copyFrom('items', ['id', 'v'], $rows);
            self::fail('source error swallowed');
        } catch (\DomainException $e) {
            self::assertSame('source failed', $e->getMessage());
        }
        self::assertSame(['dir' => 0700, 'file' => 0600, 'under' => true], $seen);
        $directory = Connection::spoolDirectory();
        self::assertSame([], glob($directory . '/*'), 'spool file left after the exception');
        self::assertSame([], $this->sent);
        // Shutdown cleanup removes the directory too.
        Connection::removeSpool();
        self::assertDirectoryDoesNotExist($directory);
        self::assertNull(Connection::spoolDirectory());
    }

    #[Test]
    public function spoolIsRemovedWhenTheProcessExitsMidCopy(): void
    {
        $script = sprintf(
            'require %s; $c = new MiracleDB\Connection(new MiracleDB\ConnectionConfig(), new PDO("sqlite::memory:"));'
            . '$c->copyFrom("items", ["id"], (function () { yield [1]; '
            . 'echo MiracleDB\Connection::spoolDirectory(), "\n", count(glob(MiracleDB\Connection::spoolDirectory() . "/*")), "\n"; exit(3); })());',
            var_export(dirname(__DIR__) . '/vendor/autoload.php', true),
        );
        $output = [];
        exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($script) . ' 2>&1', $output, $status);
        self::assertSame(3, $status, implode("\n", $output));
        [$directory, $files] = $output;
        self::assertSame('1', $files, 'the spool file existed during the COPY');
        self::assertDirectoryDoesNotExist($directory);
    }

    #[Test]
    public function refusedRowMarksTheTransactionFailed(): void
    {
        $db = $this->db();
        try {
            $db->transaction(static function (MiracleDB $tx): void {
                try {
                    $tx->copyFrom('items', ['id', 'v'], [[1, 'a'], ['id' => 2]]);
                } catch (\InvalidArgumentException) {
                    // Caught: the transaction must still not commit.
                }
            });
            self::fail('transaction committed after an abandoned COPY');
        } catch (QueryException $e) {
            self::assertSame('25P02', $e->sqlState);
        }
        self::assertSame(['BEGIN', 'ROLLBACK'], $this->sent);
    }

    #[Test]
    public function retryableRule(): void
    {
        foreach (['40001', '40P01', '55P03', '53300', '53400'] as $state) {
            self::assertTrue(QueryException::isRetryableSqlState($state), $state);
            self::assertTrue((new QueryException('x', sqlState: $state))->retryable, $state);
        }
        self::assertTrue(QueryException::isRetryableSqlState('57014', 'canceling statement due to statement timeout (limit: 5ms)'));
        self::assertFalse(QueryException::isRetryableSqlState('57014', 'canceling statement due to user request'));
        foreach (['23505', '22012', '42601', '0A000', '25P02', null] as $state) {
            self::assertFalse(QueryException::isRetryableSqlState($state), (string) $state);
        }
        // The server's own answer wins (native ERROR frame).
        self::assertFalse((new QueryException('x', sqlState: '40001', retryable: false))->retryable);
    }

    #[Test]
    public function libpqErrorTextIsSplitIntoFields(): void
    {
        $e = new PDOException('SQLSTATE[23505]: Unique violation: 7 ERROR:  duplicate key');
        $e->errorInfo = ['23505', 7, "ERROR:  duplicate key value\nDETAIL:  Key (id)=(1) already exists.\nHINT:  use another id\n  on two lines"];
        $q = QueryException::fromPdo($e, 'INSERT …');
        self::assertSame('23505', $q->sqlState);
        self::assertSame('ERROR', $q->severity);
        self::assertSame('duplicate key value', $q->serverMessage);
        self::assertSame('Key (id)=(1) already exists.', $q->detail);
        self::assertSame("use another id\n  on two lines", $q->hint);
        self::assertFalse($q->retryable);
        self::assertNull($q->constraint);
        self::assertNull($q->table);
        self::assertNull($q->column);
        self::assertSame('INSERT …', $q->sql);

        $fields = QueryException::parseLibpqMessage("FATAL:  too many connections\nLINE 1: SELECT\n       ^\nCONTEXT:  x");
        self::assertSame(['severity' => 'FATAL', 'message' => 'too many connections', 'detail' => null, 'hint' => null], $fields);

        $timeout = new PDOException('SQLSTATE[57014]');
        $timeout->errorInfo = ['57014', 7, 'ERROR:  canceling statement due to statement timeout (limit: 10ms)'];
        self::assertTrue(QueryException::fromPdo($timeout)->retryable);

        // A client-side PDO error has no server text.
        $client = new PDOException('SQLSTATE[HY093]: Invalid parameter number');
        $client->errorInfo = ['HY093', null, null];
        $q = QueryException::fromPdo($client);
        self::assertNull($q->serverMessage);
        self::assertNull($q->severity);
    }

    #[Test]
    public function nativeErrorFrameFieldsAreKept(): void
    {
        $connection = $this->fakeConnection();
        try {
            $connection->query('error-with-fields');
            self::fail('no error');
        } catch (QueryException $e) {
            self::assertSame('40001', $e->sqlState);
            self::assertSame('ERROR', $e->severity);
            self::assertSame('could not serialize access', $e->serverMessage);
            self::assertSame('a concurrent transaction updated the row', $e->detail);
            self::assertSame('retry the transaction', $e->hint);
            self::assertTrue($e->retryable);
            self::assertSame('items_pkey', $e->constraint);
            self::assertSame('items', $e->table);
            self::assertSame('id', $e->column);
            self::assertSame('public', $e->schema);
            self::assertSame('error-with-fields', $e->sql);
        }
        self::assertSame([['x' => 1]], $connection->query('SELECT 1'));
    }

    #[Test]
    public function nativeNotifyFramesReachTheCallback(): void
    {
        $db = new MiracleDB($this->fakeConnection());
        $got = [];
        $db->listen('jobs', static function ($n) use (&$got): void {
            $got[] = [$n->channel, $n->payload, $n->pid];
        });
        // Received with a statement's answer, delivered by waitForNotifications().
        self::assertSame([['x' => 1]], $db->connection->query('notify-then-row'));
        self::assertSame([], $got);
        self::assertSame(1, $db->waitForNotifications(0));
        self::assertSame([['jobs', 'p1', 42]], $got);
        self::assertSame(0, $db->waitForNotifications(0));
    }

    #[Test]
    public function nativeWaitReadsNotificationsPushedWhileIdle(): void
    {
        $db = new MiracleDB($this->fakeConnection());
        $got = [];
        $db->listen('jobs', static function ($n) use (&$got): void {
            $got[] = $n->payload;
        });
        $db->connection->query('notify-later');
        // Not arrived yet: 0 only looks.
        self::assertSame(0, $db->waitForNotifications(0));
        $started = microtime(true);
        self::assertSame(1, $db->waitForNotifications(5000));
        $elapsed = microtime(true) - $started;
        self::assertSame(['idle'], $got);
        self::assertGreaterThan(0.1, $elapsed);
        self::assertLessThan(3.0, $elapsed);
        // Nothing more: the wait ends at its timeout.
        $started = microtime(true);
        self::assertSame(0, $db->waitForNotifications(200));
        self::assertGreaterThanOrEqual(0.19, microtime(true) - $started);
        self::assertSame([['x' => 1]], $db->connection->query('SELECT 1'));
    }

    #[Test]
    public function callbackErrorKeepsTheRemainingNotifications(): void
    {
        $db = new MiracleDB($this->fakeConnection());
        $calls = 0;
        $db->listen('jobs', static function () use (&$calls): void {
            if (++$calls === 1) {
                throw new \DomainException('boom');
            }
        });
        $db->connection->query('notify-then-row');
        $db->connection->query('notify-then-row');
        try {
            $db->waitForNotifications(0);
            self::fail('callback error swallowed');
        } catch (\DomainException $e) {
            self::assertSame('boom', $e->getMessage());
        }
        self::assertSame(1, $db->waitForNotifications(0));
        self::assertSame(2, $calls);
    }

    #[Test]
    public function copyOverNativeIs0A000WithNothingSent(): void
    {
        $db = new MiracleDB($this->fakeConnection());
        $read = false;
        $rows = (static function () use (&$read) {
            $read = true;
            yield [1];
        })();
        foreach ([
            fn () => $db->copyFrom('items', ['id'], $rows),
            fn () => $db->copyTo('SELECT 1', static fn () => null),
            fn () => $db->copyTo('items', static fn () => null),
        ] as $call) {
            try {
                $call();
                self::fail('COPY over native accepted');
            } catch (QueryException $e) {
                self::assertSame('0A000', $e->sqlState);
                self::assertStringContainsString('COPY needs the PostgreSQL protocol', $e->getMessage());
            }
        }
        self::assertFalse($read);
        self::assertSame([['x' => 1]], $db->connection->query('SELECT 1'));
    }

    private function fakeConnection(): Connection
    {
        $this->fake = proc_open(
            [PHP_BINARY, __DIR__ . '/Fixtures/fake_native_server.php'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $this->fakePipes,
        );
        $line = fgets($this->fakePipes[1]);
        if ($line === false || !ctype_digit(trim($line))) {
            throw new \RuntimeException('fake native server did not start: ' . stream_get_contents($this->fakePipes[2]));
        }
        return new Connection(new ConnectionConfig(port: (int) trim($line), sslMode: 'disable', protocol: 'native'));
    }

    /** A MiracleDB over a PDO double recording every prepared statement. */
    private function db(): MiracleDB
    {
        $this->sent = [];
        $pdo = $this->createMock(PDO::class);
        $pdo->method('prepare')->willReturnCallback(function (string $sql): \PDOStatement {
            $this->sent[] = $sql;
            $stmt = $this->createMock(\PDOStatement::class);
            $stmt->method('execute')->willReturn(true);
            $stmt->method('rowCount')->willReturn(0);
            $stmt->method('fetchAll')->willReturn([]);
            return $stmt;
        });
        return new MiracleDB(new Connection(new ConnectionConfig(), $pdo));
    }
}
