<?php

declare(strict_types=1);

namespace MiracleDB;

/**
 * Erreur levée quand une requête échoue côté serveur (SQL invalide, contrainte
 * violée, type incompatible, etc.). Conserve l'éventuel `SQLSTATE` PostgreSQL
 * pour permettre du branching côté caller.
 *
 * Champs d'une erreur serveur (docs/guide/sdk-errors-notify-copy.md) :
 * `$sqlState`, `$serverMessage` (message principal du serveur), `$detail`,
 * `$hint`, `$severity` (`ERROR`, `FATAL`…), `$retryable`, et `$constraint`,
 * `$table`, `$column`, `$schema` quand le serveur les envoie ; absent =
 * `null`.
 *
 * Sur le protocole natif ils viennent de la trame ERROR (`retryable`
 * compris). Sur PostgreSQL (PDO pgsql) ils sont lus dans le texte de
 * l'erreur libpq (`ERROR:  …`, `DETAIL:  …`, `HINT:  …`) et `$retryable`
 * est calculé depuis le SQLSTATE (`isRetryableSqlState()`). PDO n'expose pas
 * les champs `n` / `t` / `c` / `s` de l'ErrorResponse : `$constraint`,
 * `$table`, `$column` et `$schema` restent `null` sur ce protocole.
 */
class QueryException extends \RuntimeException
{
    /** The same statement may succeed if run again (see `isRetryableSqlState()`). */
    public readonly bool $retryable;

    public function __construct(
        string $message,
        public readonly ?string $sqlState = null,
        public readonly ?string $sql = null,
        ?\Throwable $previous = null,
        public readonly ?string $detail = null,
        public readonly ?string $hint = null,
        public readonly ?string $severity = null,
        ?bool $retryable = null,
        public readonly ?string $constraint = null,
        public readonly ?string $table = null,
        public readonly ?string $column = null,
        public readonly ?string $serverMessage = null,
        public readonly ?string $schema = null,
    ) {
        parent::__construct($message, 0, $previous);
        $this->retryable = $retryable
            ?? self::isRetryableSqlState($sqlState, $serverMessage ?? $message);
    }

    /**
     * Rule used when the server does not say (PostgreSQL protocol):
     * `40001` (serialization failure), `40P01` (deadlock), `55P03` (lock
     * not available), `53300` / `53400` (admission saturated), and `57014`
     * only when raised by a statement timeout (its message names it; a
     * cancellation asked by a client is not retryable).
     */
    public static function isRetryableSqlState(?string $sqlState, string $message = ''): bool
    {
        return match ($sqlState) {
            '40001', '40P01', '55P03', '53300', '53400' => true,
            '57014' => stripos($message, 'statement timeout') !== false,
            default => false,
        };
    }

    public static function fromPdo(\PDOException $e, ?string $sql = null): self
    {
        // PDOException::$errorInfo : [SQLSTATE, driver_code, message]
        $sqlState = null;
        if (is_array($e->errorInfo) && isset($e->errorInfo[0])) {
            $sqlState = (string) $e->errorInfo[0];
        }
        $fields = ['severity' => null, 'message' => null, 'detail' => null, 'hint' => null];
        if (is_array($e->errorInfo) && isset($e->errorInfo[2]) && is_string($e->errorInfo[2])) {
            $fields = self::parseLibpqMessage($e->errorInfo[2]);
        }
        return new self(
            $e->getMessage(),
            sqlState: $sqlState,
            sql: $sql,
            previous: $e,
            detail: $fields['detail'],
            hint: $fields['hint'],
            severity: $fields['severity'],
            serverMessage: $fields['message'],
        );
    }

    /**
     * Splits a libpq error text (`ERROR:  primary\nDETAIL:  …\nHINT:  …`)
     * into its fields. Lines of other kinds (`LINE n:` and its caret line,
     * `CONTEXT:`, `QUERY:`) are not kept; a line without a prefix continues
     * the field before it.
     *
     * @internal
     * @return array{severity: ?string, message: ?string, detail: ?string, hint: ?string}
     */
    public static function parseLibpqMessage(string $text): array
    {
        $fields = ['severity' => null, 'message' => null, 'detail' => null, 'hint' => null];
        $text = rtrim($text, "\r\n");
        if ($text === '') {
            return $fields;
        }
        $current = null;
        foreach (preg_split('/\r?\n/', $text) ?: [] as $index => $line) {
            if ($index === 0) {
                if (preg_match('/\A(ERROR|FATAL|PANIC|WARNING|NOTICE):\s+(.*)\z/s', $line, $m) === 1) {
                    $fields['severity'] = $m[1];
                    $fields['message'] = $m[2];
                } else {
                    $fields['message'] = $line;
                }
                $current = 'message';
                continue;
            }
            if (preg_match('/\A(DETAIL|HINT):\s+(.*)\z/s', $line, $m) === 1) {
                $current = strtolower($m[1]);
                $fields[$current] = $fields[$current] === null ? $m[2] : $fields[$current] . "\n" . $m[2];
                continue;
            }
            if (preg_match('/\A(LINE \d+|CONTEXT|QUERY|STATEMENT|LOCATION):/', $line) === 1) {
                $current = null;
                continue;
            }
            if ($current !== null) {
                $fields[$current] .= "\n" . $line;
            }
        }
        return $fields;
    }

    /**
     * The same error with the statement text attached: the server fields
     * are kept, this exception becomes the previous one.
     *
     * @internal
     */
    public function withSql(string $sql): self
    {
        return new self(
            $this->getMessage(),
            sqlState: $this->sqlState,
            sql: $sql,
            previous: $this,
            detail: $this->detail,
            hint: $this->hint,
            severity: $this->severity,
            retryable: $this->retryable,
            constraint: $this->constraint,
            table: $this->table,
            column: $this->column,
            serverMessage: $this->serverMessage,
            schema: $this->schema,
        );
    }
}
