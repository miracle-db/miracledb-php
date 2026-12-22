<?php

declare(strict_types=1);

namespace MiracleDB;

/**
 * Point d'entrée principal du SDK MiracleDB.
 *
 * Usage :
 *
 *   $db = new MiracleDB(new ConnectionConfig(host: '127.0.0.1', port: 5432));
 *   $db = new MiracleDB('miracledb://miracle:secret@127.0.0.1:5432/miracledb');
 *   $row = $db->entity('customers')->find('c-001');
 *   $rows = $db->entity('customers')->where('country', 'FR')->get();
 *   $db->entity('payments')->insert(['id' => 'p-1', 'amount' => 50000]);
 */
class MiracleDB
{
    public readonly Connection $connection;

    /** Savepoints taken in the current transaction attempt; null outside `transaction()`. */
    private ?int $savepointCounter = null;

    /** A `ROLLBACK TO SAVEPOINT` failed: the transaction can only end in ROLLBACK. */
    private bool $transactionBroken = false;

    /** The last attempt could not be rolled back: never retry on this connection. */
    private bool $rollbackFailed = false;

    /**
     * @param ConnectionConfig|Connection|string $connection configuration,
     *     open connection, or connection URL (`ConnectionConfig::fromUrl()`)
     */
    /**
     * @param array{on_query?: ?callable} $options `on_query`: query observer
     *     (`setQueryObserver()`); any other key is refused. With an open
     *     `Connection`, it replaces that connection's observer when given.
     */
    public function __construct(
        #[\SensitiveParameter] ConnectionConfig|Connection|string $connection,
        array $options = [],
    ) {
        if ($connection instanceof Connection) {
            $observer = Connection::observerOption($options);
            $this->connection = $connection;
            if (array_key_exists('on_query', $options)) {
                $connection->setQueryObserver($observer);
            }
        } else {
            $this->connection = new Connection($connection, null, $options);
        }
    }

    /**
     * Registers the query observer of this connection, or removes it with
     * null: one event per statement, see `Connection::setQueryObserver()`.
     *
     * @param (callable(array{sql: string, param_count: int, duration_ms: float, row_count: ?int, error: ?\Throwable, kind: string, in_transaction: bool, start_time: float}): mixed)|null $observer
     */
    public function setQueryObserver(?callable $observer): self
    {
        $this->connection->setQueryObserver($observer);
        return $this;
    }

    /**
     * Prepares a statement once, to run many times with bound parameters:
     * see `PreparedStatement` and `Connection::prepare()`.
     */
    public function prepare(string $sql): PreparedStatement
    {
        return $this->connection->prepare($sql);
    }

    /**
     * Lit le résultat d'une requête ligne par ligne, sans le garder en
     * mémoire : `$visit` reçoit chaque ligne (`array<string, mixed>`, comme
     * `query()`), puis l'appel renvoie colonnes et nombre de lignes.
     * Utilisable aussi sur le `$tx` de `transaction()`, qui voit alors les
     * écritures non validées de la transaction. Contrat complet :
     * `Connection::queryEach()`.
     *
     * Pendant la callback la connexion est occupée : ne pas lancer d'autre
     * requête sur ce `$db` (refusé par une `LogicException`).
     *
     * @param array<int|string, mixed> $params
     * @param callable(array<string, mixed>): mixed $visit
     */
    public function queryEach(string $sql, array $params, callable $visit): QueryEachResult
    {
        return $this->connection->queryEach($sql, $params, $visit);
    }

    /**
     * Abonne `$callback` à un canal (`LISTEN`) ; renvoie la `Subscription`
     * dont `unsubscribe()` se désabonne (`UNLISTEN`). Les notifications sont
     * remises aux callbacks par `waitForNotifications()`. Contrat complet :
     * `Connection::listen()`.
     *
     * @param callable(Notification): mixed $callback
     */
    public function listen(string $channel, callable $callback): Subscription
    {
        return $this->connection->listen($channel, $callback);
    }

    /** `SELECT pg_notify($1, $2)`, valeurs liées : `Connection::notify()`. */
    public function notify(string $channel, string $payload = ''): void
    {
        $this->connection->notify($channel, $payload);
    }

    /**
     * Remet aux callbacks de `listen()` les notifications reçues, en
     * attendant au plus `$timeoutMillis` qu'il en arrive une ; renvoie le
     * nombre remis. Contrat complet : `Connection::waitForNotifications()`.
     */
    public function waitForNotifications(int $timeoutMillis = 0): int
    {
        return $this->connection->waitForNotifications($timeoutMillis);
    }

    /**
     * `COPY table (columns) FROM STDIN` : renvoie le nombre de lignes
     * copiées. Protocole PostgreSQL seulement. Contrat complet :
     * `Connection::copyFrom()`.
     *
     * @param list<string> $columns
     * @param iterable<array<int|string, mixed>> $rows
     */
    public function copyFrom(string $table, array $columns, iterable $rows): int
    {
        return $this->connection->copyFrom($table, $columns, $rows);
    }

    /**
     * `COPY (query) TO STDOUT` ligne par ligne : `$visit` reçoit une liste
     * de valeurs texte (`null` pour NULL). Protocole PostgreSQL seulement.
     * Contrat complet : `Connection::copyTo()`.
     *
     * @param callable(list<?string>): mixed $visit
     */
    public function copyTo(string $sqlOrTable, callable $visit): int
    {
        return $this->connection->copyTo($sqlOrTable, $visit);
    }

    /**
     * Démarre un `QueryBuilder` sur l'entité donnée.
     *
     * @param string $name      nom de l'entité telle que déclarée dans le schéma
     * @param string $primaryKey nom du champ primary key (défaut `id`) ; utilisé
     *                          par `find()` uniquement, pas par `where()`
     */
    public function entity(string $name, string $primaryKey = 'id'): QueryBuilder
    {
        return new QueryBuilder($this->connection, $name, $primaryKey);
    }

    /**
     * Démarre un builder typé pour `REVERT FROM <entity>`.
     *
     * Le chemin historique `$db->entity('x')->revert(...)` reste supporté.
     * Celui-ci retourne un `RevertResult` typé via `execute()`, et un
     * `RevertPreview` typé via `preview()` (`REVERT … PREVIEW`, lecture seule).
     */
    public function revert(string $entity): RevertBuilder
    {
        return new RevertBuilder($this->connection, $entity);
    }

    /**
     * Lookup global via l'index inversé serveur (`FIND VALUE ?`).
     *
     * @return list<FindOccurrence>
     */
    public function find(mixed $value): array
    {
        $needle = self::stringNeedle($value);
        $rows = $this->connection->query('FIND VALUE ?', [$needle]);
        $occurrences = [];
        foreach ($rows as $row) {
            foreach (['entity', 'field', 'primary_key'] as $column) {
                if (!array_key_exists($column, $row) || !is_string($row[$column])) {
                    throw new MalformedResponseException(
                        "FIND VALUE column `{$column}` is missing or not text"
                    );
                }
            }
            $occurrences[] = new FindOccurrence(
                entity: $row['entity'],
                field: $row['field'],
                primaryKey: $row['primary_key'],
            );
        }

        return $occurrences;
    }

    /**
     * Exécute une callback dans une transaction : `BEGIN` (écrit par le SDK
     * depuis `$options`), callback, `COMMIT`. Si la callback ou le commit
     * échoue : `ROLLBACK` puis l'erreur originale est relancée.
     *
     * Options (`TransactionOptions` ou tableau `isolation` / `readOnly` /
     * `retries`) :
     * - `isolation` : `read committed`, `repeatable read`, `serializable` ;
     * - `readOnly` : ajoute `READ ONLY` (écriture → `25006`) ;
     * - `retries` : tentatives supplémentaires quand la tentative échoue avec
     *   SQLSTATE `40001` / `40P01` (instruction ou `COMMIT`). Attente
     *   `min(200 ms, 10 ms × 2^tentative)` avec full jitter. Jamais rejouée :
     *   autre erreur, `COMMIT` dont l'issue est inconnue (connexion coupée),
     *   exception non base de données levée par la callback. La callback peut
     *   donc tourner plusieurs fois : elle ne doit avoir aucun effet de bord
     *   hors base.
     *
     * @template T
     * @param callable(self): T $callback
     * @param TransactionOptions|array{isolation?: ?string, readOnly?: bool, retries?: int}|null $options
     * @return T
     */
    public function transaction(callable $callback, TransactionOptions|array|null $options = null): mixed
    {
        $options = TransactionOptions::from($options);
        $this->connection->enterTransaction();
        $this->rollbackFailed = false;
        try {
            for ($attempt = 0; ; $attempt++) {
                try {
                    return $this->runTransaction($callback, $options);
                } catch (QueryException $e) {
                    if ($this->rollbackFailed || $attempt >= $options->retries || !self::isRetryable($e)) {
                        throw $e;
                    }
                }
                usleep(TransactionOptions::backoffMicros($attempt));
            }
        } finally {
            $this->savepointCounter = null;
            $this->connection->leaveTransaction();
        }
    }

    /**
     * Exécute une callback sous un savepoint de la transaction courante ;
     * utilisable seulement dans `transaction()`, imbricable.
     *
     * `SAVEPOINT sp_<n>`, callback, puis `RELEASE SAVEPOINT sp_<n>` et retour
     * de son résultat. Si la callback lève : `ROLLBACK TO SAVEPOINT sp_<n>`,
     * `RELEASE SAVEPOINT sp_<n>`, puis l'exception originale est relancée
     * telle quelle ; la transaction reste utilisable si l'appelant l'attrape,
     * et un statement échoué dans ce savepoint ne fait plus échouer le
     * `COMMIT`. Si ce rollback échoue lui-même, la transaction finit en
     * `ROLLBACK` (l'erreur originale reste celle relancée ici).
     *
     * @template T
     * @param callable(self): T $callback
     * @return T
     */
    public function savepoint(callable $callback): mixed
    {
        if ($this->savepointCounter === null) {
            throw new \LogicException('savepoint() can only be called inside transaction()');
        }
        $name = 'sp_' . (++$this->savepointCounter);
        $this->connection->executeTransactionControl("SAVEPOINT {$name}");
        $failuresBefore = $this->connection->failedStatementCount();
        try {
            $result = $callback($this);
        } catch (\Throwable $e) {
            $this->rollbackToSavepoint($name, $failuresBefore);
            throw $e;
        }
        // A statement failed and the callback caught it: the transaction
        // refuses everything until the rollback, so this is not a success.
        if ($this->connection->failedStatementCount() !== $failuresBefore) {
            $failure = $this->connection->lastFailure();
            $this->rollbackToSavepoint($name, $failuresBefore);
            throw $failure ?? new QueryException('a statement failed inside the savepoint', sqlState: '25P02');
        }
        $this->connection->executeTransactionControl("RELEASE SAVEPOINT {$name}");

        return $result;
    }

    private static function isRetryable(QueryException $e): bool
    {
        return $e->sqlState === '40001' || $e->sqlState === '40P01';
    }

    private function rollbackToSavepoint(string $name, int $failuresBefore): void
    {
        try {
            $this->connection->executeTransactionControl("ROLLBACK TO SAVEPOINT {$name}");
            $this->connection->executeTransactionControl("RELEASE SAVEPOINT {$name}");
        } catch (\Throwable) {
            // Keep the original error; the transaction must end in ROLLBACK.
            $this->transactionBroken = true;
            return;
        }
        $this->connection->restoreFailedStatementCount($failuresBefore);
    }

    /**
     * One attempt: BEGIN, callback, COMMIT; rolled back on any failure.
     *
     * @template T
     * @param callable(self): T $callback
     * @return T
     */
    private function runTransaction(callable $callback, TransactionOptions $options): mixed
    {
        $this->savepointCounter = 0;
        $this->transactionBroken = false;
        $this->connection->executeTransactionControl($options->beginSql());
        $failuresBefore = $this->connection->failedStatementCount();
        try {
            $result = $callback($this);
        } catch (\Throwable $e) {
            $this->rollbackQuietly();
            throw $e;
        }

        if ($this->transactionBroken) {
            $this->rollbackQuietly();
            throw new QueryException(
                'a savepoint could not be rolled back inside the transaction: it was rolled back, nothing was committed',
                sqlState: '25P02',
            );
        }

        // A statement failed inside the callback (even if it caught the
        // error) and no savepoint rolled it back: the server ends this
        // transaction with ROLLBACK, so reporting success would be wrong.
        if ($this->connection->failedStatementCount() !== $failuresBefore) {
            $this->rollbackQuietly();
            throw new QueryException(
                'a statement failed inside the transaction: it was rolled back, nothing was committed',
                sqlState: '25P02',
            );
        }

        try {
            $this->connection->executeTransactionControl('COMMIT');
        } catch (\Throwable $e) {
            $this->rollbackQuietly();
            throw $e;
        }

        return $result;
    }

    /** Découverte schéma (`SHOW ENTITIES` / `SHOW FIELDS`). */
    public function schema(): SchemaExplorer
    {
        return new SchemaExplorer($this->connection);
    }

    /**
     * Plafond du coût estimé (`EXPLAIN.duration_ms`), SQLSTATE `54000` au-delà.
     *
     * Exemples : `setMaxQueryCost(500)`, `setMaxQueryCost('500ms')`,
     * `setMaxQueryCost('2s')`. `null` envoie `RESET` (valeur serveur).
     *
     * Hors transaction : `SET` de session. Dans `transaction()` (sur le
     * `$tx` reçu par la callback) : `SET LOCAL`, la valeur finit avec la
     * transaction ; `null` y est refusé (`LogicException`, rien n'est envoyé) :
     * `RESET` survivrait au `COMMIT`. Refusé avant tout SQL : négatif, unité inconnue,
     * fraction, dépassement d'un entier signé 64 bits.
     */
    public function setMaxQueryCost(int|string|null $limit): self
    {
        return $this->applyLimit(
            'miracle.max_query_cost_ms',
            $limit === null ? null : self::parseDurationMs($limit, 'max query cost'),
        );
    }

    /**
     * Plafond d'octets lus (estimés puis réellement lus), `54000` au-delà.
     * Ne peut que baisser la limite serveur, jamais la relever. Les
     * écritures ne sont pas estimées.
     *
     * Exemples : `setMaxBytesRead(1048576)`, `setMaxBytesRead('10 MB')`,
     * `setMaxBytesRead('1GB')` (unités binaires : `KB` = 1024). `null`
     * envoie `RESET`. `SET LOCAL` dans `transaction()`, comme
     * `setMaxQueryCost()`.
     */
    public function setMaxBytesRead(int|string|null $limit): self
    {
        return $this->applyLimit(
            'miracle.max_bytes_read',
            $limit === null ? null : self::parseBytes($limit, 'max bytes read'),
        );
    }

    /**
     * Plafond de largeur d'une fenêtre `FOR SYSTEM_TIME BETWEEN`, `54000`
     * au-delà.
     *
     * Exemples : `setMaxTemporalWindow(60000)`, `setMaxTemporalWindow('1m')`,
     * `setMaxTemporalWindow('2s')`. `null` envoie `RESET`. `SET LOCAL` dans
     * `transaction()`, comme `setMaxQueryCost()`.
     */
    public function setMaxTemporalWindow(int|string|null $limit): self
    {
        return $this->applyLimit(
            'miracle.max_temporal_window_ms',
            $limit === null ? null : self::parseDurationMs($limit, 'max temporal window'),
        );
    }

    /**
     * Timeout d'exécution, style PostgreSQL `statement_timeout` (`57014`).
     *
     * Exemples : `setStatementTimeout(1000)`, `setStatementTimeout('1s')`.
     * `null` envoie `RESET` ; `0` désactive le timeout. `SET LOCAL` dans
     * `transaction()`, comme `setMaxQueryCost()`.
     */
    public function setStatementTimeout(int|string|null $limit): self
    {
        return $this->applyLimit(
            'statement_timeout',
            $limit === null ? null : self::parseDurationMs($limit, 'statement timeout'),
        );
    }

    /** `SET [LOCAL] <variable> = <int>` or `RESET <variable>`; the integer is the only interpolated part. */
    private function applyLimit(string $variable, ?int $value): self
    {
        if ($value === null) {
            if ($this->connection->isInTransaction()) {
                // RESET would be a session change surviving COMMIT, and the
                // server refuses `SET LOCAL ... TO DEFAULT`.
                throw new \LogicException(
                    "cannot clear {$variable} inside transaction(): a SET LOCAL value already ends with the transaction"
                );
            }
            $this->connection->execute("RESET {$variable}");
            return $this;
        }
        $scope = $this->connection->isInTransaction() ? 'SET LOCAL' : 'SET';
        $this->connection->execute("{$scope} {$variable} = {$value}");
        return $this;
    }

    private function rollbackQuietly(): void
    {
        try {
            $this->connection->executeTransactionControl('ROLLBACK');
        } catch (\Throwable) {
            // Preserve original callback/commit error. The session may still
            // be inside this transaction: no new attempt may run on it.
            $this->rollbackFailed = true;
        }
    }

    private static function stringNeedle(mixed $value): string
    {
        if (is_string($value) || is_int($value) || is_float($value) || is_bool($value)) {
            return (string) $value;
        }
        if ($value instanceof \Stringable) {
            return (string) $value;
        }

        throw new \InvalidArgumentException(
            '$db->find($value) expects string, int, float, bool, or Stringable value'
        );
    }

    private static function parseDurationMs(int|string $limit, string $label): int
    {
        if (is_int($limit)) {
            if ($limit < 0) {
                throw new \InvalidArgumentException("{$label} must be >= 0 ms, got {$limit}");
            }
            return $limit;
        }

        if (!preg_match('/\A\s*(\d+)\s*(ms|s|sec|secs|second|seconds|m|min|mins|minute|minutes|h|hr|hour|hours)?\s*\z/i', $limit, $m)) {
            throw new \InvalidArgumentException(
                "{$label} must be an integer millisecond value or duration like `500ms`/`2s`/`1m`"
            );
        }

        $value = self::parseDigits($m[1], $label);
        $unit = strtolower($m[2] ?? 'ms');
        $multiplier = match ($unit) {
            's', 'sec', 'secs', 'second', 'seconds' => 1000,
            'm', 'min', 'mins', 'minute', 'minutes' => 60_000,
            'h', 'hr', 'hour', 'hours' => 3_600_000,
            default => 1,
        };
        if ($value > intdiv(PHP_INT_MAX, $multiplier)) {
            throw new \InvalidArgumentException("{$label} is too large");
        }

        return $value * $multiplier;
    }

    private static function parseBytes(int|string $limit, string $label): int
    {
        if (is_int($limit)) {
            if ($limit < 0) {
                throw new \InvalidArgumentException("{$label} must be >= 0 bytes, got {$limit}");
            }
            return $limit;
        }

        if (!preg_match('/\A\s*(\d+)\s*(b|bytes?|kb|kib|mb|mib|gb|gib|tb|tib)?\s*\z/i', $limit, $m)) {
            throw new \InvalidArgumentException(
                "{$label} must be an integer byte value or size like `10MB`/`1GB`"
            );
        }

        $value = self::parseDigits($m[1], $label);
        $unit = strtolower($m[2] ?? 'b');
        $multiplier = match ($unit) {
            'kb', 'kib' => 1024,
            'mb', 'mib' => 1024 ** 2,
            'gb', 'gib' => 1024 ** 3,
            'tb', 'tib' => 1024 ** 4,
            default => 1,
        };
        if ($value > intdiv(PHP_INT_MAX, $multiplier)) {
            throw new \InvalidArgumentException("{$label} is too large");
        }

        return $value * $multiplier;
    }

    /** Decimal digits to int; `(int)` would saturate silently at PHP_INT_MAX. */
    private static function parseDigits(string $digits, string $label): int
    {
        $digits = ltrim($digits, '0');
        if ($digits === '') {
            return 0;
        }
        $max = (string) PHP_INT_MAX;
        if (strlen($digits) > strlen($max) || (strlen($digits) === strlen($max) && strcmp($digits, $max) > 0)) {
            throw new \InvalidArgumentException("{$label} is too large");
        }

        return (int) $digits;
    }
}
