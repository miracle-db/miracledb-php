<?php

declare(strict_types=1);

namespace MiracleDB;

/**
 * Statement prepared once by `MiracleDB::prepare()` / `Connection::prepare()`,
 * run many times with different bound parameters.
 *
 *   $insert = $db->prepare('INSERT INTO customers (id, country, age) VALUES (?, ?, ?)');
 *   foreach ($customers as $c) {
 *       $insert->execute([$c['id'], $c['country'], $c['age']]);
 *   }
 *   $insert->close();
 *
 * Parameters follow `Connection::query()`: a list for `?`, or names for
 * `:name`. Each run goes through the same transaction rules and failure
 * accounting as `query()` / `execute()`. After `close()` every run throws
 * `LogicException`; `close()` itself is idempotent.
 */
final class PreparedStatement
{
    private bool $closed = false;
    /** @var list<int|string>|null positions the previous PDO run bound */
    private ?array $boundPositions = null;

    /**
     * @internal Created by `Connection::prepare()`.
     * @param array{0: string, 1: list<string>, 2: int}|null $rewrite native placeholders
     */
    public function __construct(
        private readonly Connection $connection,
        public readonly string $sql,
        private ?\PDOStatement $statement,
        private readonly ?array $rewrite,
    ) {
    }

    /**
     * Runs the statement and returns its rows.
     *
     * @param array<int|string, mixed> $params
     * @return array<int, array<string, mixed>>
     */
    public function query(array $params = []): array
    {
        return $this->run($params)['rows'];
    }

    /**
     * Runs the statement and returns the number of affected rows
     * (INSERT / UPDATE / DELETE), as `Connection::execute()`.
     *
     * @param array<int|string, mixed> $params
     */
    public function execute(array $params = []): int
    {
        return $this->run($params)['count'];
    }

    /**
     * Deallocates the statement on the server (`postgres`); natively there
     * is nothing on the server to release.
     */
    public function close(): void
    {
        if ($this->closed) {
            return;
        }
        $this->closed = true;
        // PDO pgsql deallocates its server-side statement when the
        // PDOStatement is destroyed; this is its last reference.
        $this->statement = null;
    }

    public function isClosed(): bool
    {
        return $this->closed;
    }

    /**
     * @param array<int|string, mixed> $params
     * @return array{rows: array<int, array<string, mixed>>, count: int}
     */
    private function run(array $params): array
    {
        if ($this->closed) {
            throw new \LogicException('prepared statement is closed');
        }
        return $this->connection->runPrepared(
            $this->sql,
            $this->statement,
            $this->boundPositions,
            $this->rewrite,
            $params,
        );
    }
}
