<?php

declare(strict_types=1);

namespace MiracleDB\Tests;

use MiracleDB\Connection;
use MiracleDB\ConnectionConfig;
use PHPUnit\Framework\TestCase;

/**
 * `queryEach()` over PDO without a server: a PDO stand-in answers the
 * cursor statements from SQLite, so the batches read can be observed.
 */
final class QueryEachTest extends TestCase
{
    public function testReaderHoldsAtMostOneBatch(): void
    {
        $pdo = new CursorPdo(1234);
        $connection = new Connection(new ConnectionConfig(), $pdo);
        $visited = 0;
        $result = $connection->queryEach('SELECT n FROM t', [], static function (array $row) use (&$visited, $pdo): void {
            $visited++;
            self::assertSame($visited, $row['n']);
            // Rows fetched from the server but not visited yet: one batch at most.
            self::assertLessThanOrEqual(Connection::EACH_BATCH_ROWS, $pdo->fetched - $visited);
        });
        self::assertSame(1234, $visited);
        self::assertSame(1234, $result->rowCount);
        self::assertSame(['n'], $result->columns);
        $cursor = $pdo->cursor;
        self::assertMatchesRegularExpression('/^mdb_each_[0-9a-f]{16}$/', $cursor);
        self::assertSame([
            "DECLARE {$cursor} NO SCROLL CURSOR WITH HOLD FOR SELECT n FROM t",
            "FETCH 500 FROM {$cursor}",
            "FETCH 500 FROM {$cursor}",
            "FETCH 500 FROM {$cursor}",
            "CLOSE {$cursor}",
        ], $pdo->log);
    }

    public function testCallbackErrorClosesCursorAndIsRaisedUnchanged(): void
    {
        $pdo = new CursorPdo(1234);
        $connection = new Connection(new ConnectionConfig(), $pdo);
        $thrown = new \RuntimeException('stop');
        try {
            $connection->queryEach('SELECT n FROM t;', [], static function (array $row) use ($thrown): void {
                if ($row['n'] === 100) {
                    throw $thrown;
                }
            });
            self::fail('callback error not raised');
        } catch (\RuntimeException $e) {
            self::assertSame($thrown, $e);
        }
        self::assertSame(500, $pdo->fetched);
        self::assertSame("CLOSE {$pdo->cursor}", end($pdo->log));
        self::assertCount(3, $pdo->log);
        self::assertSame(0, $connection->failedStatementCount());
    }

    public function testParametersAreBoundOnAServerSidePrepare(): void
    {
        $pdo = new CursorPdo(0);
        $connection = new Connection(new ConnectionConfig(), $pdo);
        $connection->queryEach('SELECT n FROM t WHERE a = ? AND b = ? AND c IS ? AND d = ?', ["it's", 42, null, true], static fn () => null);
        self::assertSame("DECLARE {$pdo->cursor} NO SCROLL CURSOR WITH HOLD FOR SELECT n FROM t WHERE a = ? AND b = ? AND c IS ? AND d = ?", $pdo->log[0]);
        // Never emulated (that would splice values into the text).
        self::assertSame([\PDO::ATTR_EMULATE_PREPARES => false], $pdo->prepareOptions);
        // The same PDO types as query().
        self::assertSame([
            [1, "it's", \PDO::PARAM_STR],
            [2, 42, \PDO::PARAM_INT],
            [3, null, \PDO::PARAM_NULL],
            [4, true, \PDO::PARAM_BOOL],
        ], RecordingStatement::$bound);

        $connection->queryEach('SELECT n FROM t WHERE a = :a OR c = :c', ['a' => 'x', ':c' => 3], static fn () => null);
        self::assertSame([[':a', 'x', \PDO::PARAM_STR], [':c', 3, \PDO::PARAM_INT]], RecordingStatement::$bound);
    }

    public function testCursorNamesAreRandom(): void
    {
        $pdo = new CursorPdo(0);
        $connection = new Connection(new ConnectionConfig(), $pdo);
        $connection->queryEach('SELECT n FROM t', [], static fn () => null);
        $first = $pdo->cursor;
        $connection->queryEach('SELECT n FROM t', [], static fn () => null);
        self::assertNotSame($first, $pdo->cursor);
        $other = new CursorPdo(0);
        (new Connection(new ConnectionConfig(), $other))->queryEach('SELECT n FROM t', [], static fn () => null);
        self::assertNotSame($first, $other->cursor);
    }

    public function testInvalidParameterListsAreRefusedBeforeSql(): void
    {
        $pdo = new CursorPdo(0);
        $connection = new Connection(new ConnectionConfig(), $pdo);
        foreach ([[1, 'a' => 2], [0 => 1, 5 => 2]] as $params) {
            try {
                $connection->queryEach('SELECT ?', $params, static fn () => null);
                self::fail('accepted: ' . json_encode($params));
            } catch (\InvalidArgumentException) {
            }
        }
        self::assertSame([], $pdo->log);
    }

    public function testNestedQueryFromCallbackIsRefused(): void
    {
        $pdo = new CursorPdo(3);
        $connection = new Connection(new ConnectionConfig(), $pdo);
        try {
            $connection->queryEach('SELECT n FROM t', [], static fn () => $connection->execute('DELETE FROM t'));
            self::fail('nested statement accepted');
        } catch (\LogicException $e) {
            self::assertStringContainsString('busy', $e->getMessage());
        }
        self::assertSame("CLOSE {$pdo->cursor}", end($pdo->log));
        self::assertNotContains('DELETE FROM t', $pdo->log);
    }
}

/**
 * Answers `DECLARE` (prepared) / `FETCH n` / `CLOSE` for a cursor over 1..$total.
 */
final class CursorPdo extends \PDO
{
    /** @var list<string> */
    public array $log = [];
    public int $fetched = 0;
    public string $cursor = '';
    /** @var array<int, mixed> */
    public array $prepareOptions = [];

    public function __construct(private readonly int $total)
    {
        parent::__construct('sqlite::memory:', null, null, [
            \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
            \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
        ]);
    }

    public function inTransaction(): bool
    {
        return false;
    }

    public function prepare(string $query, array $options = []): \PDOStatement|false
    {
        if (preg_match('/^DECLARE (\S+) /', $query, $m) !== 1) {
            throw new \LogicException("unexpected prepare {$query}");
        }
        $this->log[] = $query;
        $this->cursor = $m[1];
        $this->prepareOptions = $options;
        $this->fetched = 0;
        RecordingStatement::$bound = [];
        $this->setAttribute(\PDO::ATTR_STATEMENT_CLASS, [RecordingStatement::class]);
        try {
            return parent::prepare('SELECT 1');
        } finally {
            $this->setAttribute(\PDO::ATTR_STATEMENT_CLASS, [\PDOStatement::class]);
        }
    }

    public function exec(string $statement): int|false
    {
        $this->log[] = $statement;
        return 0;
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): \PDOStatement|false
    {
        $this->log[] = $query;
        if (preg_match('/^FETCH (\d+) FROM /', $query, $m) !== 1) {
            throw new \LogicException("unexpected query {$query}");
        }
        $from = $this->fetched + 1;
        $to = min($this->total, $this->fetched + (int) $m[1]);
        $this->fetched = max($this->fetched, $to);
        $sql = $from > $to
            ? 'SELECT 1 AS n WHERE 0'
            : "WITH RECURSIVE s(n) AS (SELECT {$from} UNION ALL SELECT n + 1 FROM s WHERE n < {$to}) SELECT n FROM s";
        return parent::query($sql);
    }
}

/** The prepared DECLARE: records its bindings. */
class RecordingStatement extends \PDOStatement
{
    /** @var list<array{int|string, mixed, int}> */
    public static array $bound = [];

    protected function __construct()
    {
    }

    public function bindValue(int|string $param, mixed $value, int $type = \PDO::PARAM_STR): bool
    {
        self::$bound[] = [$param, $value, $type];
        return true;
    }
}
