<?php

declare(strict_types=1);

namespace MiracleDB;

use PDO;
use PDOException;

/**
 * Connexion bas-niveau à MiracleDB via PDO PostgreSQL.
 *
 * Le SDK ne ré-implémente pas le wire protocol — il s'appuie sur le
 * driver PDO `pgsql` standard, qui parle wire PostgreSQL avec MiracleDB
 * comme avec n'importe quel serveur PG.
 */
class Connection
{
    private readonly ?PDO $pdo;
    /** Native protocol session (`protocol: 'native'`), instead of PDO. */
    private readonly ?Native\Session $native;

    private int $failedStatements = 0;

    /** Last statement error, raised again by a savepoint whose callback swallowed it. */
    private ?QueryException $lastFailure = null;

    private bool $inTransaction = false;

    /** A `queryEach()` callback is running: the connection is busy. */
    private bool $visiting = false;

    /** Rows per `FETCH` of `queryEach()` over PDO: at most this many are held. */
    public const EACH_BATCH_ROWS = 500;

    /** @var array<string, array<int, array{0: Subscription, 1: callable(Notification): mixed}>> */
    private array $listeners = [];

    /** @var list<Notification> received, not yet handed to the callbacks */
    private array $pendingNotifications = [];

    /**
     * Receives one event per statement (`setQueryObserver()`); null: nothing
     * is timed or built.
     *
     * @var (\Closure(array<string, mixed>): mixed)|null
     */
    private ?\Closure $queryObserver = null;

    /**
     * @param ConnectionConfig|string $config configuration or connection URL
     *     (`ConnectionConfig::fromUrl()`)
     * @param array{on_query?: ?callable} $options `on_query`: query observer,
     *     see `setQueryObserver()`; any other key is refused
     */
    public function __construct(
        #[\SensitiveParameter] ConnectionConfig|string $config,
        ?PDO $pdo = null,
        array $options = [],
    ) {
        $observer = self::observerOption($options);
        if (is_string($config)) {
            $config = ConnectionConfig::fromUrl($config);
        }
        if ($pdo !== null) {
            $this->pdo = $pdo;
            $this->native = null;
            $this->setQueryObserver($observer);
            return;
        }
        if ($config->protocol === 'native') {
            $this->pdo = null;
            $this->native = Native\Session::connect($config);
        } else {
            $this->native = null;
            $this->pdo = self::connectPdo($config);
        }
        if ($config->serverStatementTimeoutMillis > 0) {
            try {
                $this->executeUnguarded("SET statement_timeout = {$config->serverStatementTimeoutMillis}", []);
            } catch (QueryException | ConnectionException $e) {
                $this->native?->close();
                throw new ConnectionException(
                    "failed to set statement_timeout on MiracleDB at {$config->host}:{$config->port}: "
                    . $e->getMessage(),
                    previous: $e,
                );
            }
        }
        // Set after the connection setup, which is not reported.
        $this->setQueryObserver($observer);
    }

    /**
     * The `on_query` entry of a constructor's `$options`.
     *
     * @internal
     * @param array<mixed> $options
     */
    public static function observerOption(array $options): ?callable
    {
        foreach (array_keys($options) as $key) {
            if ($key !== 'on_query') {
                throw new \InvalidArgumentException(sprintf(
                    'unknown connection option `%s` (expected on_query)',
                    mb_strcut((string) $key, 0, 64),
                ));
            }
        }
        $observer = $options['on_query'] ?? null;
        if ($observer !== null && !is_callable($observer)) {
            throw new \InvalidArgumentException('on_query must be a callable or null');
        }
        return $observer;
    }

    /**
     * Registers the query observer, or removes it with null. It receives
     * one array per statement sent on this connection, after the statement
     * completed or failed:
     *
     * - `sql` (string): the statement as sent, with its placeholders; bound
     *   values never appear in the event;
     * - `param_count` (int): number of bound parameters;
     * - `duration_ms` (float): from sending to the whole result; for
     *   `queryEach()` and `copyTo()` it includes the callback's time, for
     *   `copyFrom()` the spooling of the rows;
     * - `row_count` (?int): rows returned or affected (PDO's count, 0 for a
     *   command without one), null on failure and for transaction control;
     * - `error` (?\Throwable): null on success, else the exception the call
     *   throws (a `QueryException` with its `sqlState` for database errors);
     * - `kind` (string): `query` for every plain call (`query()`,
     *   `execute()`, discovery, `notify()`, session limits, the `LISTEN` /
     *   `UNLISTEN` of `listen()` and `Subscription::unsubscribe()`, whose
     *   `row_count` is null), `execute` for a `PreparedStatement` run only
     *   (its `query()` or `execute()`), `stream` (`queryEach()`), `copy`
     *   (`copyFrom()`, `copyTo()`),
     *   `transaction` (BEGIN, COMMIT, ROLLBACK and SAVEPOINT statements of
     *   `MiracleDB::transaction()` and `savepoint()`);
     * - `in_transaction` (bool): inside `MiracleDB::transaction()`;
     * - `start_time` (float): Unix time in seconds when it was sent.
     *
     * The observer runs synchronously before the call returns: a slow
     * observer slows every query. Anything it throws is caught and
     * discarded; the query result and the connection are not affected.
     * Not reported: the connection setup (`SET statement_timeout`) and
     * `prepare()`. A retried transaction reports every attempt.
     *
     * @param (callable(array{sql: string, param_count: int, duration_ms: float, row_count: ?int, error: ?\Throwable, kind: string, in_transaction: bool, start_time: float}): mixed)|null $observer
     */
    public function setQueryObserver(?callable $observer): void
    {
        $this->queryObserver = $observer === null ? null : \Closure::fromCallable($observer);
    }

    /** Sends the event of one statement to the observer, which must not break the call. */
    private function observe(
        string $kind,
        string $sql,
        int $paramCount,
        int $startedNanos,
        float $startTime,
        ?int $rowCount,
        ?\Throwable $error,
    ): void {
        $observer = $this->queryObserver;
        if ($observer === null) {
            return;
        }
        $event = [
            'sql' => $sql,
            'param_count' => $paramCount,
            'duration_ms' => (hrtime(true) - $startedNanos) / 1e6,
            'row_count' => $rowCount,
            'error' => $error,
            'kind' => $kind,
            'in_transaction' => $kind === 'transaction' || $this->inTransaction,
            'start_time' => $startTime,
        ];
        try {
            $observer($event);
        } catch (\Throwable) {
            // The observer must never break the query or the connection.
        }
    }

    private static function connectPdo(ConnectionConfig $config): PDO
    {
        if (!extension_loaded('pdo_pgsql')) {
            throw new ConnectionException(
                "The PHP extension pdo_pgsql is not loaded; it is required for the PostgreSQL protocol. "
                . "Install it, or connect to the server's native port with protocol: 'native'.",
            );
        }
        $options = ConnectionConfig::defaultPdoOptions();
        // libpq's connect_timeout: whole seconds (it waits at least 2 s), 0 = none.
        $options[PDO::ATTR_TIMEOUT] = intdiv($config->connectionTimeoutMillis + 999, 1000);
        try {
            // PHP 8.4+: the pgsql subclass, whose COPY and notification
            // methods replace PDO's deprecated pgsql* ones.
            $class = class_exists('Pdo\\Pgsql', false) ? 'Pdo\\Pgsql' : PDO::class;
            return new $class(
                $config->toDsn(),
                $config->user,
                $config->password,
                $options,
            );
        } catch (PDOException $e) {
            $reason = $e->getMessage();
            if ($config->connectionTimeoutMillis > 0 && str_contains($reason, 'timeout expired')) {
                $reason = "connection timeout after {$config->connectionTimeoutMillis} ms";
            }
            throw new ConnectionException(
                "failed to connect to MiracleDB at {$config->host}:{$config->port}: {$reason}",
                previous: $e,
            );
        }
    }

    /**
     * Accès au PDO sous-jacent. Utile pour les cas non couverts par le
     * Query Builder. À éviter quand possible : passer par `MiracleDB->entity()`
     * conserve la portabilité si on change de couche transport plus tard.
     */
    public function pdo(): PDO
    {
        if ($this->pdo === null) {
            throw new \LogicException('pdo() is not available over the MiracleDB native protocol');
        }
        return $this->pdo;
    }

    /**
     * Exécute une requête paramétrée et renvoie un tableau de lignes
     * (`array<string, mixed>` chacune).
     *
     * @param array<int|string, mixed> $params
     * @return array<int, array<string, mixed>>
     */
    public function query(string $sql, array $params = []): array
    {
        $this->refuseWhileVisiting();
        $this->refuseTransactionControl($sql);
        $observing = $this->queryObserver !== null;
        [$started, $startTime] = $observing ? [hrtime(true), microtime(true)] : [0, 0.0];
        try {
            $rows = $this->runQuery($sql, $params);
        } catch (\Throwable $e) {
            if ($e instanceof QueryException) {
                $this->failedStatements++;
                $this->lastFailure = $e;
            }
            if ($observing) {
                $this->observe('query', $sql, count($params), $started, $startTime, null, $e);
            }
            throw $e;
        }
        if ($observing) {
            $this->observe('query', $sql, count($params), $started, $startTime, count($rows), null);
        }
        return $rows;
    }

    /**
     * Runs a query and hands its rows to `$visit` one at a time, without
     * holding the whole result: each row is an `array<string, mixed>`
     * decoded as by `query()`. Returns the result's columns and row count,
     * without the rows.
     *
     * Over `postgres` the rows are read through a server cursor
     * (`DECLARE … CURSOR`, prepared server-side with the parameters bound as
     * by `query()`, then `FETCH 500` and `CLOSE`): at most 500 rows are held
     * at a time, and the statement must be a read (`SELECT`, `VALUES`,
     * `WITH … SELECT`). Over the native protocol rows are decoded one `ROWS`
     * frame at a time.
     *
     * If `$visit` throws, iteration stops, the cursor is closed (or the rest
     * of the native answer is read and discarded) and the exception reaches
     * the caller unchanged; the connection stays usable. Rows already
     * visited are not undone and nothing is rolled back. A database error
     * in the middle of the result is a `QueryException` with its SQLSTATE.
     *
     * While `$visit` runs, the connection is busy: a query, statement or
     * transaction started from the callback on the same connection is
     * refused with a `LogicException`.
     *
     * @param array<int|string, mixed> $params
     * @param callable(array<string, mixed>): mixed $visit
     */
    public function queryEach(string $sql, array $params, callable $visit): QueryEachResult
    {
        $this->refuseWhileVisiting();
        $this->refuseTransactionControl($sql);
        $bindings = self::validatedBindings($params);
        $visitError = null;
        $guarded = function (array $row) use ($visit, &$visitError): void {
            $this->visiting = true;
            try {
                $visit($row);
            } catch (\Throwable $e) {
                $visitError = $e;
                throw $e;
            } finally {
                $this->visiting = false;
            }
        };
        $observing = $this->queryObserver !== null;
        [$started, $startTime] = $observing ? [hrtime(true), microtime(true)] : [0, 0.0];
        try {
            $result = $this->native !== null
                ? $this->nativeEach($sql, $bindings, $guarded)
                : $this->pdoEach($sql, $bindings, $guarded);
        } catch (\Throwable $e) {
            // The callback's own exception is not a failed statement.
            if ($e instanceof QueryException && $e !== $visitError) {
                $this->failedStatements++;
                $this->lastFailure = $e;
            }
            if ($observing) {
                $this->observe('stream', $sql, count($params), $started, $startTime, null, $e);
            }
            throw $e;
        }
        if ($observing) {
            $this->observe('stream', $sql, count($params), $started, $startTime, $result->rowCount, null);
        }
        return $result;
    }

    private function refuseWhileVisiting(): void
    {
        if ($this->visiting) {
            throw new \LogicException(
                'the connection is busy reading a queryEach() result: '
                . 'do not query the same connection from its callback',
            );
        }
    }

    /**
     * @param list<array{int|string, mixed}> $bindings
     * @param callable(array<string, mixed>): mixed $visit
     */
    private function pdoEach(string $sql, array $bindings, callable $visit): QueryEachResult
    {
        $body = rtrim($sql, " \t\r\n;");
        // Random: a WITH HOLD cursor left open on a persistent connection
        // cannot collide with this one.
        $cursor = 'mdb_each_' . bin2hex(random_bytes(8));
        // Inside a transaction the cursor ends with it; outside, WITH HOLD
        // lets it outlive the statement's implicit transaction.
        $inTransaction = $this->pdo->inTransaction();
        $declare = "DECLARE {$cursor} NO SCROLL CURSOR" . ($inTransaction ? '' : ' WITH HOLD') . " FOR {$body}";
        // A server-side prepare, whatever the PDO's own emulation setting:
        // parameters are bound exactly as by query(), and a text holding
        // several statements is refused instead of run.
        try {
            $declared = $this->pdo->prepare($declare, [PDO::ATTR_EMULATE_PREPARES => false]);
            if ($declared === false) {
                throw new QueryException("PDO prepare() returned false for: {$sql}", sql: $sql);
            }
            $this->bind($declared, $bindings);
            $declared->execute();
            $declared->closeCursor();
            $declared = null;
        } catch (PDOException $e) {
            throw QueryException::fromPdo($e, $sql);
        }
        $columns = null;
        $count = 0;
        $failed = false;
        $done = false;
        try {
            do {
                try {
                    $stmt = $this->pdo->query('FETCH ' . self::EACH_BATCH_ROWS . " FROM {$cursor}");
                    if ($columns === null) {
                        $columns = [];
                        for ($i = 0; $i < $stmt->columnCount(); $i++) {
                            $columns[] = (string) ($stmt->getColumnMeta($i)['name'] ?? '');
                        }
                    }
                } catch (PDOException $e) {
                    $failed = true;
                    throw QueryException::fromPdo($e, $sql);
                }
                $batch = 0;
                while (($row = $stmt->fetch()) !== false) {
                    $batch++;
                    $count++;
                    $visit($row);
                }
                $stmt->closeCursor();
                $stmt = null;
            } while ($batch === self::EACH_BATCH_ROWS);
            $done = true;
        } finally {
            $stmt = null;
            // After a failed FETCH inside a transaction, the transaction is
            // aborted: the cursor goes with its rollback.
            if (!($failed && $inTransaction)) {
                try {
                    $this->pdo->exec("CLOSE {$cursor}");
                } catch (PDOException $e) {
                    if ($done) {
                        throw QueryException::fromPdo($e, "CLOSE {$cursor}");
                    }
                    // Keep the error that stopped iteration.
                }
            }
        }
        return new QueryEachResult($columns ?? [], $count);
    }

    /**
     * @param list<array{int|string, mixed}> $bindings
     * @param callable(array<string, mixed>): mixed $visit
     */
    private function nativeEach(string $sql, array $bindings, callable $visit): QueryEachResult
    {
        [$rewritten, $params] = $this->nativeParams($sql, $bindings);
        $count = 0;
        $stop = null;
        $onRow = function (array $raw, array $columns) use ($visit, &$count, &$stop): bool {
            try {
                $row = [];
                foreach ($columns as $index => $column) {
                    $row[$column['name']] = Native\Values::decode($column['type'], $raw[$index] ?? null);
                }
            } catch (\UnexpectedValueException | \TypeError | \ValueError $e) {
                $stop = new ConnectionException('native protocol: malformed value: ' . $e->getMessage(), previous: $e);
                return false;
            }
            $count++;
            try {
                $visit($row);
            } catch (\Throwable $e) {
                $stop = $e;
                return false;
            }
            return true;
        };
        try {
            $result = $this->native->stream($rewritten, $params, $onRow);
        } catch (\Throwable $e) {
            // Reading the rest of a stopped answer failed: the connection
            // is closed, the callback's error is still the one reported.
            if ($stop !== null) {
                throw $stop;
            }
            throw match (true) {
                $e instanceof QueryTimeoutException => new QueryTimeoutException(
                    $e->getMessage(),
                    sqlState: $e->sqlState,
                    sql: $sql,
                    connectionClosed: $e->connectionClosed,
                    previous: $e,
                ),
                $e instanceof QueryException => $e->withSql($sql),
                $e instanceof Native\CborException => new ConnectionException($e->getMessage(), previous: $e),
                default => $e,
            };
        }
        if ($stop !== null) {
            throw $stop;
        }
        return new QueryEachResult(array_column($result['columns'], 'name'), $count);
    }

    /**
     * Subscribes `$callback` to a channel: `LISTEN channel` on the first
     * subscription of that channel, then each notification received on it
     * is handed to the callback as a `Notification` (`channel`, `payload`,
     * `pid`) by `waitForNotifications()`. Returns the handle whose
     * `unsubscribe()` removes the callback (`UNLISTEN channel` once no
     * callback is left on it).
     *
     * The channel name must match `[A-Za-z_][A-Za-z0-9_]*`, at most 63
     * bytes: anything else is refused (`InvalidArgumentException`) before
     * any SQL is sent. It is sent quoted (`LISTEN "Jobs"`), so its case is
     * kept and matches `notify('Jobs')`.
     *
     * PHP runs one thing at a time: the server pushes notifications to the
     * connection, but they reach the callbacks only inside
     * `waitForNotifications()`; meanwhile they wait in the connection.
     *
     * @param callable(Notification): mixed $callback
     */
    public function listen(string $channel, callable $callback): Subscription
    {
        $this->refuseWhileVisiting();
        self::validateChannel($channel);
        if (!isset($this->listeners[$channel])) {
            $this->executeObserved('query', "LISTEN \"{$channel}\"", [], false);
            $this->listeners[$channel] = [];
        }
        // A weak reference: a subscription kept by the application does not
        // keep the connection open.
        $connection = \WeakReference::create($this);
        $subscription = new Subscription(
            $channel,
            static function (Subscription $subscription) use ($connection): void {
                $connection->get()?->unsubscribe($subscription);
            },
        );
        $this->listeners[$channel][spl_object_id($subscription)] = [$subscription, $callback];
        return $subscription;
    }

    private function unsubscribe(Subscription $subscription): void
    {
        $this->refuseWhileVisiting();
        $channel = $subscription->channel;
        unset($this->listeners[$channel][spl_object_id($subscription)]);
        if (isset($this->listeners[$channel]) && $this->listeners[$channel] === []) {
            unset($this->listeners[$channel]);
            $this->executeObserved('query', "UNLISTEN \"{$channel}\"", [], false);
        }
    }

    /**
     * Sends a notification: `SELECT pg_notify($1, $2)` with the channel and
     * the payload bound, never interpolated. Inside a transaction it is
     * delivered after COMMIT, never after a ROLLBACK (server behaviour).
     */
    public function notify(string $channel, string $payload = ''): void
    {
        self::validateChannel($channel);
        $this->query('SELECT pg_notify(?, ?)', [$channel, $payload]);
    }

    /**
     * Hands the notifications received on this connection to the callbacks
     * of `listen()`, in arrival order, and returns how many were delivered.
     *
     * If none is waiting, it waits on the connection's socket (nothing is
     * sent) until the server pushes one or `$timeoutMillis` has passed;
     * `0` only takes what has already arrived. Inside a transaction block
     * the server holds notifications until the block ends. Notifications
     * on a channel without a callback any more are dropped.
     *
     * If a callback throws, the exception reaches the caller unchanged;
     * notifications not yet delivered stay for the next call. Refused while
     * a `queryEach()` / `copyTo()` callback runs on this connection.
     */
    public function waitForNotifications(int $timeoutMillis = 0): int
    {
        $this->refuseWhileVisiting();
        if ($timeoutMillis < 0) {
            throw new \InvalidArgumentException('waitForNotifications() timeout must be >= 0 ms');
        }
        $deadline = microtime(true) + $timeoutMillis / 1000;
        $this->collectNotifications(0.0);
        while (!$this->hasDeliverableNotification()) {
            $left = $deadline - microtime(true);
            if ($left <= 0) {
                break;
            }
            $this->collectNotifications($left);
        }
        $delivered = 0;
        while ($this->pendingNotifications !== []) {
            $notification = array_shift($this->pendingNotifications);
            $subscribers = $this->listeners[$notification->channel] ?? [];
            if ($subscribers === []) {
                continue;
            }
            $delivered++;
            foreach ($subscribers as [, $callback]) {
                $callback($notification);
            }
        }
        return $delivered;
    }

    private function hasDeliverableNotification(): bool
    {
        foreach ($this->pendingNotifications as $notification) {
            if (isset($this->listeners[$notification->channel])) {
                return true;
            }
        }
        return false;
    }

    /**
     * Moves the notifications the driver received into the pending list,
     * waiting up to `$waitSeconds` on the socket for the first one.
     */
    private function collectNotifications(float $waitSeconds): void
    {
        if ($this->native !== null) {
            foreach ($this->native->waitNotifications(microtime(true) + $waitSeconds) as $n) {
                $this->pendingNotifications[] = new Notification($n['channel'], $n['payload'], $n['pid']);
            }
            return;
        }
        // libpq waits on the socket for the first one, then drains.
        $waitMillis = (int) ceil($waitSeconds * 1000);
        while (true) {
            $n = $this->pdo instanceof \Pdo\Pgsql
                ? $this->pdo->getNotify(PDO::FETCH_ASSOC, $waitMillis)
                : $this->pdo->pgsqlGetNotify(PDO::FETCH_ASSOC, $waitMillis);
            $waitMillis = 0;
            if (!is_array($n)) {
                return;
            }
            $this->pendingNotifications[] = new Notification(
                (string) ($n['message'] ?? ''),
                (string) ($n['payload'] ?? ''),
                (int) ($n['pid'] ?? 0),
            );
        }
    }

    /**
     * @internal Channel grammar of LISTEN / NOTIFY.
     */
    public static function validateChannel(string $channel): void
    {
        if (strlen($channel) > 63 || preg_match('/\A[A-Za-z_][A-Za-z0-9_]*\z/', $channel) !== 1) {
            throw new \InvalidArgumentException(sprintf(
                'invalid channel name `%s`: expected [A-Za-z_][A-Za-z0-9_]*, at most 63 bytes',
                mb_strcut($channel, 0, 64),
            ));
        }
    }

    /**
     * Copies rows into a table with `COPY table (columns) FROM STDIN` (text
     * format, values escaped by the SDK: NULL, tabs, newlines, backslashes)
     * and returns the number of rows copied.
     *
     * `$rows` is any iterable (array, generator…), read once, lazily; each
     * row is a list of values in `$columns` order, or a map keyed by those
     * column names (a missing or an extra key is refused). Values: string,
     * int, float, bool, null, DateTimeInterface (written with its UTC
     * offset) or Stringable.
     *
     * PDO pgsql sends COPY data only from a whole array or a file, so the
     * rows are first written, lazily, to a spool file (0600, in a private
     * 0700 directory under `sys_get_temp_dir()`), then sent in one COPY.
     * PHP memory does not grow with the row count; the data sits on local
     * disk until the call ends. The file is removed when the call ends, on
     * any exception and at shutdown; a killed process leaves it behind.
     * A malformed row or an exception from `$rows` is raised with nothing
     * sent; inside `transaction()` the transaction is then marked failed,
     * so its COMMIT is refused (`25P02`).
     *
     * The COPY is one statement: a bad value or a constraint violation
     * aborts it whole (no row written), as a `QueryException` with its
     * SQLSTATE. Table and column names follow the query builder's rule
     * (`[a-z_][a-z0-9_]*`) and are quoted.
     *
     * PostgreSQL protocol only: over the native protocol this raises a
     * `QueryException` with SQLSTATE `0A000` and nothing is sent (the rows
     * are not read).
     *
     * @param list<string> $columns
     * @param iterable<array<int|string, mixed>> $rows
     */
    public function copyFrom(string $table, array $columns, iterable $rows): int
    {
        $this->refuseWhileVisiting();
        self::validateCopyIdentifier($table, 'table');
        if ($columns === [] || !array_is_list($columns)) {
            throw new \InvalidArgumentException('copyFrom() needs a non-empty list of columns');
        }
        foreach ($columns as $column) {
            if (!is_string($column)) {
                throw new \InvalidArgumentException('copyFrom() column names must be strings');
            }
            self::validateCopyIdentifier($column, 'column');
        }
        if (count(array_unique($columns)) !== count($columns)) {
            throw new \InvalidArgumentException('copyFrom() columns must be distinct');
        }
        $quotedColumns = implode(', ', array_map(static fn (string $c): string => '"' . $c . '"', $columns));
        $sql = "COPY \"{$table}\" ({$quotedColumns}) FROM STDIN";
        self::refuseCopyOverNative($this->native !== null, $sql);
        $this->refuseTransactionControl($sql);

        if ($this->queryObserver === null) {
            return $this->runCopyFrom($sql, $table, $columns, $quotedColumns, $rows);
        }
        [$started, $startTime] = [hrtime(true), microtime(true)];
        try {
            $count = $this->runCopyFrom($sql, $table, $columns, $quotedColumns, $rows);
        } catch (\Throwable $e) {
            $this->observe('copy', $sql, 0, $started, $startTime, null, $e);
            throw $e;
        }
        $this->observe('copy', $sql, 0, $started, $startTime, $count, null);
        return $count;
    }

    /**
     * @param list<string> $columns
     * @param iterable<array<int|string, mixed>> $rows
     */
    private function runCopyFrom(string $sql, string $table, array $columns, string $quotedColumns, iterable $rows): int
    {
        $file = self::spoolFile();
        try {
            $handle = fopen($file, 'wb');
            if ($handle === false) {
                throw new \RuntimeException('copyFrom(): cannot write its temporary file');
            }
            $count = 0;
            try {
                try {
                    foreach ($rows as $row) {
                        $count++;
                        if (!is_array($row)) {
                            throw new \InvalidArgumentException(sprintf(
                                'copyFrom() row %d is %s, expected an array',
                                $count,
                                get_debug_type($row),
                            ));
                        }
                        if (!array_is_list($row)) {
                            $ordered = [];
                            foreach ($columns as $column) {
                                if (!array_key_exists($column, $row)) {
                                    throw new \InvalidArgumentException("copyFrom() row {$count} has no value for column `{$column}`");
                                }
                                $ordered[] = $row[$column];
                            }
                            foreach (array_keys($row) as $key) {
                                if (!in_array($key, $columns, true)) {
                                    throw new \InvalidArgumentException(sprintf(
                                        'copyFrom() row %d has key `%s`, which is not a copied column',
                                        $count,
                                        mb_strcut((string) $key, 0, 64),
                                    ));
                                }
                            }
                            $row = $ordered;
                        }
                        if (fwrite($handle, CopyText::encodeRow($row, count($columns), $count)) === false) {
                            throw new \RuntimeException('copyFrom(): cannot write its temporary file');
                        }
                    }
                } catch (\Throwable $e) {
                    // The COPY is abandoned before anything was sent; inside
                    // transaction() the transaction is marked failed, so its
                    // COMMIT is refused (25P02) instead of committing the
                    // rest without these rows.
                    if ($this->inTransaction) {
                        $this->failedStatements++;
                        $this->lastFailure = new QueryException(
                            'copyFrom() was abandoned before sending its rows: ' . $e->getMessage(),
                            sqlState: '25P02',
                            sql: $sql,
                            previous: $e,
                        );
                    }
                    throw $e;
                }
            } finally {
                fclose($handle);
            }
            try {
                $this->pdo instanceof \Pdo\Pgsql
                    ? $this->pdo->copyFromFile("\"{$table}\"", $file, "\t", '\\\\N', $quotedColumns)
                    : $this->pdo->pgsqlCopyFromFile("\"{$table}\"", $file, "\t", '\\\\N', $quotedColumns);
            } catch (PDOException $e) {
                $error = QueryException::fromPdo($e, $sql);
                $this->failedStatements++;
                $this->lastFailure = $error;
                throw $error;
            }
            return $count;
        } finally {
            self::removeSpoolFile($file);
        }
    }

    /**
     * Reads `COPY (query) TO STDOUT` (or `COPY table TO STDOUT` when
     * `$sqlOrTable` is a bare table name) and hands each row to `$visit`,
     * one at a time, as a list of text values (`null` for NULL). Returns
     * the number of rows visited.
     *
     * PDO pgsql receives COPY data only into a whole array or a file, so
     * the server's answer is written to a spool file (as `copyFrom()`:
     * 0600, private 0700 directory, removed at the end, on exception and at
     * shutdown), then read back one line at a time: PHP memory holds one
     * row, whatever the result size.
     * Callback rules as `queryEach()`: if `$visit` throws, reading stops and
     * the exception reaches the caller unchanged, the connection stays
     * usable; while `$visit` runs, a query on this connection is refused
     * (`LogicException`). A database error is a `QueryException` with its
     * SQLSTATE, raised before any row is visited.
     *
     * A query is one statement, without `;`. PostgreSQL protocol only:
     * over the native protocol this raises a `QueryException` with SQLSTATE
     * `0A000` and nothing is sent.
     *
     * @param callable(list<?string>): mixed $visit
     */
    public function copyTo(string $sqlOrTable, callable $visit): int
    {
        $this->refuseWhileVisiting();
        $source = trim($sqlOrTable);
        if (preg_match('/\A[a-z_][a-z0-9_]*\z/', $source) === 1) {
            $target = "\"{$source}\"";
        } else {
            $source = rtrim($source, " \t\r\n;");
            if ($source === '') {
                throw new \InvalidArgumentException('copyTo() needs a query or a table name');
            }
            if (str_contains($source, ';')) {
                throw new \InvalidArgumentException('copyTo() takes one query, without `;`');
            }
            // Newlines: a trailing `--` comment in the query cannot hide
            // the closing parenthesis.
            $target = "(\n{$source}\n)";
        }
        $sql = "COPY {$target} TO STDOUT";
        self::refuseCopyOverNative($this->native !== null, $sql);
        $this->refuseTransactionControl($source);

        if ($this->queryObserver === null) {
            return $this->runCopyTo($sql, $target, $visit);
        }
        [$started, $startTime] = [hrtime(true), microtime(true)];
        try {
            $count = $this->runCopyTo($sql, $target, $visit);
        } catch (\Throwable $e) {
            $this->observe('copy', $sql, 0, $started, $startTime, null, $e);
            throw $e;
        }
        $this->observe('copy', $sql, 0, $started, $startTime, $count, null);
        return $count;
    }

    /** @param callable(list<?string>): mixed $visit */
    private function runCopyTo(string $sql, string $target, callable $visit): int
    {
        $file = self::spoolFile();
        try {
            // pdo_pgsql appends `DELIMITER … NULL AS …` after the name it is
            // given; the server reads those legacy options only for COPY
            // FROM. The text format defaults are the same (tab, `\N`), so
            // the comment line drops that suffix.
            $argument = "{$target} TO STDOUT\n--";
            try {
                $this->pdo instanceof \Pdo\Pgsql
                    ? $this->pdo->copyToFile($argument, $file)
                    : $this->pdo->pgsqlCopyToFile($argument, $file);
            } catch (PDOException $e) {
                $error = QueryException::fromPdo($e, $sql);
                $this->failedStatements++;
                $this->lastFailure = $error;
                throw $error;
            }
            $handle = fopen($file, 'rb');
            if ($handle === false) {
                throw new \RuntimeException('copyTo(): cannot read its temporary file');
            }
            $count = 0;
            try {
                while (($line = fgets($handle)) !== false) {
                    if (str_ends_with($line, "\n")) {
                        $line = substr($line, 0, -1);
                    }
                    $row = CopyText::decodeLine($line);
                    $count++;
                    $this->visiting = true;
                    try {
                        $visit($row);
                    } finally {
                        $this->visiting = false;
                    }
                }
            } finally {
                fclose($handle);
            }
            return $count;
        } finally {
            self::removeSpoolFile($file);
        }
    }

    private static function validateCopyIdentifier(string $name, string $what): void
    {
        if (preg_match('/\A[a-z_][a-z0-9_]*\z/', $name) !== 1) {
            throw new \InvalidArgumentException(sprintf(
                'invalid %s name `%s`: expected [a-z_][a-z0-9_]*',
                $what,
                mb_strcut($name, 0, 64),
            ));
        }
    }

    private static function refuseCopyOverNative(bool $native, string $sql): void
    {
        if ($native) {
            throw new QueryException(
                'SQLSTATE[0A000]: COPY needs the PostgreSQL protocol (protocol: postgres); the native protocol has no COPY',
                sqlState: '0A000',
                sql: $sql,
            );
        }
    }

    /** Private directory (0700) of this process's COPY spool files. */
    private static ?string $spoolDirectory = null;

    /** @var array<string, true> spool files not removed yet */
    private static array $spoolFiles = [];

    /**
     * A new, empty spool file (0600) in a private directory (0700, random
     * name) under `sys_get_temp_dir()`. PDO pgsql copies only from and to
     * a whole array or a file: the rows have to sit somewhere, and a file
     * keeps PHP memory flat. The file is removed when the call ends, on
     * any exception, and at shutdown (with its directory) for a process
     * that exits during a COPY; a killed process cannot remove it.
     */
    private static function spoolFile(): string
    {
        if (self::$spoolDirectory === null || !is_dir(self::$spoolDirectory)) {
            $directory = rtrim(sys_get_temp_dir(), '/') . '/miracledb-copy-' . bin2hex(random_bytes(12));
            $mask = umask(0077);
            try {
                if (!@mkdir($directory, 0700)) {
                    throw new \RuntimeException('COPY: cannot create its private temporary directory');
                }
            } finally {
                umask($mask);
            }
            chmod($directory, 0700);
            if (self::$spoolDirectory === null) {
                register_shutdown_function([self::class, 'removeSpool']);
            }
            self::$spoolDirectory = $directory;
        }
        $file = self::$spoolDirectory . '/' . bin2hex(random_bytes(12)) . '.copy';
        $mask = umask(0077);
        try {
            $handle = @fopen($file, 'x');
        } finally {
            umask($mask);
        }
        if ($handle === false) {
            throw new \RuntimeException('COPY: cannot create its temporary file');
        }
        fclose($handle);
        chmod($file, 0600);
        self::$spoolFiles[$file] = true;
        return $file;
    }

    private static function removeSpoolFile(string $file): void
    {
        @unlink($file);
        unset(self::$spoolFiles[$file]);
    }

    /**
     * Shutdown: removes the spool files left by a COPY that did not end,
     * then the private directory.
     *
     * @internal
     */
    public static function removeSpool(): void
    {
        foreach (array_keys(self::$spoolFiles) as $file) {
            self::removeSpoolFile($file);
        }
        if (self::$spoolDirectory !== null) {
            @rmdir(self::$spoolDirectory);
            self::$spoolDirectory = null;
        }
    }

    /**
     * @internal For tests: the private spool directory, null before the
     * first COPY.
     */
    public static function spoolDirectory(): ?string
    {
        return self::$spoolDirectory;
    }

    /**
     * Prepares a statement once, to run many times with different bound
     * parameters (`?` or `:name` placeholders, as `query()`).
     *
     * Over `postgres` it is a server-side prepared statement (PDO pgsql,
     * prepared on the first run, its plan reused); `close()` deallocates
     * it. The native protocol has no prepare message: placeholders are
     * checked once here and each run sends the statement text again.
     */
    public function prepare(string $sql): PreparedStatement
    {
        $this->refuseWhileVisiting();
        $this->refuseTransactionControl($sql);
        if ($this->native !== null) {
            return new PreparedStatement($this, $sql, null, $this->nativeRewrite($sql));
        }
        return new PreparedStatement($this, $sql, $this->pdoPrepare($sql), null);
    }

    /**
     * Runs a statement of `prepare()`.
     *
     * PDO keeps a statement's bound values from one run to the next and
     * has no way to unbind them: a run binding other positions than the
     * previous one gets a freshly prepared statement, so a missing
     * parameter is refused by the server (as with `query()`) instead of
     * silently reusing the previous run's value.
     *
     * @internal Called by `PreparedStatement`.
     * @param array<int|string, mixed> $params
     * @param array{0: string, 1: list<string>, 2: int}|null $rewrite
     * @param list<int|string>|null $boundPositions positions bound by the previous run
     * @return array{rows: array<int, array<string, mixed>>, count: int}
     */
    public function runPrepared(
        string $sql,
        ?\PDOStatement &$stmt,
        ?array &$boundPositions,
        ?array $rewrite,
        array $params,
    ): array {
        $this->refuseWhileVisiting();
        $this->refuseTransactionControl($sql);
        if ($this->queryObserver === null) {
            return $this->runPreparedStatement($sql, $stmt, $boundPositions, $rewrite, $params);
        }
        [$started, $startTime] = [hrtime(true), microtime(true)];
        try {
            $result = $this->runPreparedStatement($sql, $stmt, $boundPositions, $rewrite, $params);
        } catch (\Throwable $e) {
            $this->observe('execute', $sql, count($params), $started, $startTime, null, $e);
            throw $e;
        }
        $this->observe('execute', $sql, count($params), $started, $startTime, $result['count'], null);
        return $result;
    }

    /**
     * @param array<int|string, mixed> $params
     * @param array{0: string, 1: list<string>, 2: int}|null $rewrite
     * @param list<int|string>|null $boundPositions
     * @return array{rows: array<int, array<string, mixed>>, count: int}
     */
    private function runPreparedStatement(
        string $sql,
        ?\PDOStatement &$stmt,
        ?array &$boundPositions,
        ?array $rewrite,
        array $params,
    ): array {
        try {
            $bindings = self::validatedBindings($params);
            if ($rewrite !== null) {
                return $this->nativeRun($sql, $bindings, $rewrite);
            }
            $positions = array_map(static fn (array $binding): int|string => $binding[0], $bindings);
            if ($stmt === null || ($boundPositions !== null && $positions !== $boundPositions)) {
                $stmt = null;
                $stmt = $this->pdoPrepare($sql);
            }
            $boundPositions = $positions;
            return $this->pdoRun($stmt, $sql, $bindings, true);
        } catch (QueryException $e) {
            $this->failedStatements++;
            $this->lastFailure = $e;
            throw $e;
        }
    }

    /**
     * Statements that failed on this connection so far. `transaction()`
     * compares it before COMMIT: after a failed statement the server ends
     * the transaction with ROLLBACK, even when the callback caught the error.
     *
     * @internal
     */
    /** @internal */
    public function lastFailure(): ?QueryException
    {
        return $this->lastFailure;
    }

    public function failedStatementCount(): int
    {
        return $this->failedStatements;
    }

    /**
     * Puts the failed-statement count back to its value when a savepoint was
     * taken: after `ROLLBACK TO SAVEPOINT`, failures inside it no longer make
     * the transaction fail at commit.
     *
     * @internal
     */
    public function restoreFailedStatementCount(int $count): void
    {
        $this->failedStatements = $count;
    }

    /**
     * Marks the start of `MiracleDB::transaction()`; refuses nesting (an
     * inner BEGIN/COMMIT would commit the outer transaction early).
     *
     * @internal
     */
    public function enterTransaction(): void
    {
        if ($this->inTransaction) {
            throw new \LogicException('transaction() cannot be nested on the same connection');
        }
        $this->inTransaction = true;
    }

    /** @internal */
    public function leaveTransaction(): void
    {
        $this->inTransaction = false;
    }

    /**
     * Whether `execute()` returns the row count of a `REVERT`. The server
     * answers `REVERT <n>`; the native protocol reads `<n>`, but libpq (PDO
     * pgsql) only counts the tags it knows (INSERT, UPDATE, DELETE, …) and
     * reports 0 for this one.
     *
     * @internal
     */
    public function reportsRevertRowCount(): bool
    {
        return isset($this->native);
    }

    /**
     * True inside `MiracleDB::transaction()` on this connection.
     *
     * @internal
     */
    public function isInTransaction(): bool
    {
        return $this->inTransaction;
    }

    /**
     * @param array<int|string, mixed> $params
     * @return array<int, array<string, mixed>>
     */
    private function runQuery(string $sql, array $params): array
    {
        $bindings = self::validatedBindings($params);
        if ($this->native !== null) {
            return $this->nativeRun($sql, $bindings)['rows'];
        }
        return $this->pdoRun($this->pdoPrepare($sql), $sql, $bindings, true)['rows'];
    }

    /**
     * @param list<array{int|string, mixed}> $bindings
     * @return array{rows: array<int, array<string, mixed>>, count: int}
     */
    private function pdoRun(\PDOStatement $stmt, string $sql, array $bindings, bool $fetch): array
    {
        try {
            $this->bind($stmt, $bindings);
            $stmt->execute();
            $count = $stmt->rowCount();
            /** @var array<int, array<string, mixed>> $rows */
            $rows = $fetch && $stmt->columnCount() > 0 ? $stmt->fetchAll() : [];
            $stmt->closeCursor();
            return ['rows' => $rows, 'count' => $count];
        } catch (PDOException $e) {
            throw QueryException::fromPdo($e, $sql);
        }
    }

    /**
     * Exécute une requête sans résultat lignes (INSERT/UPDATE/DELETE) et
     * renvoie le nombre de lignes affectées.
     *
     * @param array<int|string, mixed> $params
     */
    public function execute(string $sql, array $params = []): int
    {
        $this->refuseWhileVisiting();
        $this->refuseTransactionControl($sql);
        return $this->executeObserved('query', $sql, $params);
    }

    /**
     * BEGIN / COMMIT / ROLLBACK of `MiracleDB::transaction()` and the
     * SAVEPOINT / ROLLBACK TO SAVEPOINT / RELEASE SAVEPOINT of
     * `MiracleDB::savepoint()`: SQL written by the SDK, never user text.
     *
     * @internal
     */
    public function executeTransactionControl(string $sql): int
    {
        $this->refuseWhileVisiting();
        return $this->executeObserved('transaction', $sql, []);
    }

    /**
     * @param array<int|string, mixed> $params
     * @param bool|null $counted whether the count is reported as `row_count`
     *     (default: not for transaction control)
     */
    private function executeObserved(string $kind, string $sql, array $params, ?bool $counted = null): int
    {
        if ($this->queryObserver === null) {
            return $this->executeUnguarded($sql, $params);
        }
        [$started, $startTime] = [hrtime(true), microtime(true)];
        try {
            $count = $this->executeUnguarded($sql, $params);
        } catch (\Throwable $e) {
            $this->observe($kind, $sql, count($params), $started, $startTime, null, $e);
            throw $e;
        }
        $counted ??= $kind !== 'transaction';
        $this->observe($kind, $sql, count($params), $started, $startTime, $counted ? $count : null, null);
        return $count;
    }

    /**
     * Inside `transaction()`, the SDK owns the transaction: a callback's own
     * COMMIT would make its next writes autocommit. Nothing is sent to the
     * server, so the transaction stays usable if the callback catches this.
     */
    private function refuseTransactionControl(string $sql): void
    {
        if (!$this->inTransaction) {
            return;
        }
        $refusal = TransactionSqlPolicy::refusal($sql);
        if ($refusal !== null) {
            throw new QueryException($refusal, sql: $sql);
        }
    }

    /** @param array<int|string, mixed> $params */
    private function executeUnguarded(string $sql, array $params): int
    {
        try {
            return $this->runExecute($sql, $params);
        } catch (QueryException $e) {
            $this->failedStatements++;
            $this->lastFailure = $e;
            throw $e;
        }
    }

    /** @param array<int|string, mixed> $params */
    private function runExecute(string $sql, array $params): int
    {
        $bindings = self::validatedBindings($params);
        if ($this->native !== null) {
            return $this->nativeRun($sql, $bindings)['count'];
        }
        return $this->pdoRun($this->pdoPrepare($sql), $sql, $bindings, false)['count'];
    }

    /**
     * Runs a statement natively: PDO placeholders become `$N`, values come
     * back in PDO's forms.
     *
     * @param list<array{int|string, mixed}> $bindings
     * @param array{0: string, 1: list<string>, 2: int}|null $rewrite
     * @return array{rows: array<int, array<string, mixed>>, count: int}
     */
    private function nativeRun(string $sql, array $bindings, ?array $rewrite = null): array
    {
        [$rewritten, $params] = $this->nativeParams($sql, $bindings, $rewrite);
        try {
            $result = $this->native->execute($rewritten, $params);
        } catch (QueryTimeoutException $e) {
            throw new QueryTimeoutException(
                $e->getMessage(),
                sqlState: $e->sqlState,
                sql: $sql,
                connectionClosed: $e->connectionClosed,
                previous: $e,
            );
        } catch (QueryException $e) {
            throw $e->withSql($sql);
        } catch (Native\CborException $e) {
            throw new ConnectionException($e->getMessage(), previous: $e);
        }
        $rows = [];
        try {
            foreach ($result['rows'] as $raw) {
                $row = [];
                foreach ($result['columns'] as $index => $column) {
                    $row[$column['name']] = Native\Values::decode($column['type'], $raw[$index] ?? null);
                }
                $rows[] = $row;
            }
        } catch (\UnexpectedValueException | \TypeError | \ValueError $e) {
            throw new ConnectionException('native protocol: malformed value: ' . $e->getMessage(), previous: $e);
        }
        // PDO: rowCount() is the affected/returned count, 0 without one.
        return ['rows' => $rows, 'count' => $result['affected'] ?? 0];
    }

    /**
     * The statement in `$N` form and its encoded parameters, in `$N` order.
     *
     * @param list<array{int|string, mixed}> $bindings
     * @param array{0: string, 1: list<string>, 2: int}|null $rewrite
     * @return array{0: string, 1: list<mixed>}
     */
    private function nativeParams(string $sql, array $bindings, ?array $rewrite = null): array
    {
        [$rewritten, $names, $positional] = $rewrite ?? $this->nativeRewrite($sql);
        $byPosition = [];
        foreach ($bindings as [$position, $value]) {
            $byPosition[is_int($position) ? $position : ltrim($position, ':')] = $value;
        }
        $params = [];
        if ($names !== []) {
            if (count($byPosition) !== count($names)) {
                throw new QueryException('SQLSTATE[HY093]: Invalid parameter number: number of bound variables does not match number of tokens', sqlState: 'HY093', sql: $sql);
            }
            foreach ($names as $name) {
                if (!array_key_exists($name, $byPosition)) {
                    throw new QueryException("SQLSTATE[HY093]: Invalid parameter number: :{$name}", sqlState: 'HY093', sql: $sql);
                }
                $params[] = Native\Values::encodeParam($byPosition[$name]);
            }
        } else {
            if (count($byPosition) !== $positional) {
                throw new QueryException('SQLSTATE[HY093]: Invalid parameter number', sqlState: 'HY093', sql: $sql);
            }
            for ($i = 1; $i <= $positional; $i++) {
                if (!array_key_exists($i, $byPosition)) {
                    throw new QueryException('SQLSTATE[HY093]: Invalid parameter number', sqlState: 'HY093', sql: $sql);
                }
                $params[] = Native\Values::encodeParam($byPosition[$i]);
            }
        }
        return [$rewritten, $params];
    }

    /**
     * PDO placeholders to `$N`, done once per statement text.
     *
     * @return array{0: string, 1: list<string>, 2: int}
     */
    private function nativeRewrite(string $sql): array
    {
        try {
            return Native\Sql::rewrite($sql);
        } catch (\InvalidArgumentException $e) {
            throw new QueryException($e->getMessage(), sqlState: 'HY093', sql: $sql, previous: $e);
        }
    }

    private function pdoPrepare(string $sql): \PDOStatement
    {
        try {
            $stmt = $this->pdo->prepare($sql);
            if ($stmt === false) {
                throw new QueryException("PDO prepare() returned false for: {$sql}");
            }
            return $stmt;
        } catch (PDOException $e) {
            throw QueryException::fromPdo($e, $sql);
        }
    }

    /**
     * @param list<array{int|string, mixed}> $bindings
     */
    private function bind(\PDOStatement $stmt, array $bindings): void
    {
        foreach ($bindings as [$position, $value]) {
            $stmt->bindValue($position, $value, self::pdoType($value));
        }
    }

    /**
     * @param array<int|string, mixed> $params
     * @return list<array{int|string, mixed}>
     */
    private static function validatedBindings(array $params): array
    {
        $list = array_is_list($params);
        $bindings = [];
        $seen = [];
        $style = null;
        foreach ($params as $key => $value) {
            if (is_int($key)) {
                if (!$list && $key <= 0) {
                    throw new \InvalidArgumentException('Non-list positional parameters must be 1-based');
                }
                $position = $list ? $key + 1 : $key;
                $currentStyle = 'positional';
            } else {
                if ($key === '' || $key === ':' || preg_match('/[\s\x00]/', $key) === 1) {
                    throw new \InvalidArgumentException('Invalid named parameter');
                }
                $position = str_starts_with($key, ':') ? $key : ':' . $key;
                $currentStyle = 'named';
            }
            if ($style !== null && $style !== $currentStyle) {
                throw new \InvalidArgumentException('Cannot mix positional and named parameters');
            }
            if (isset($seen[$position])) {
                throw new \InvalidArgumentException('Duplicate parameter binding');
            }
            $style = $currentStyle;
            $seen[$position] = true;
            $bindings[] = [$position, $value];
        }
        return $bindings;
    }

    private static function pdoType(mixed $value): int
    {
        return match (true) {
            $value === null => PDO::PARAM_NULL,
            is_bool($value) => PDO::PARAM_BOOL,
            is_int($value) => PDO::PARAM_INT,
            default => PDO::PARAM_STR,
        };
    }
}
