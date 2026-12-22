<?php

declare(strict_types=1);

namespace MiracleDB;

/**
 * `statementTimeoutMillis` expired (native protocol). The SDK sent CANCEL
 * for the statement and waited for its answer:
 *
 * - `$sqlState === '57014'`: the server reports the statement cancelled;
 * - another SQLSTATE: the statement failed meanwhile for another reason;
 * - `$sqlState === null`: the statement completed anyway (a write
 *   included), or its answer never came and the connection was closed
 *   (`$connectionClosed`).
 *
 * Without `57014` nothing proves a rollback: do not replay a write blindly.
 */
final class QueryTimeoutException extends QueryException
{
    public function __construct(
        string $message,
        ?string $sqlState = null,
        ?string $sql = null,
        public readonly bool $connectionClosed = false,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, sqlState: $sqlState, sql: $sql, previous: $previous);
    }
}
