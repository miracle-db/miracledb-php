<?php

declare(strict_types=1);

namespace MiracleDB\Laravel;

use Illuminate\Database\Events\MigrationsEnded;
use Illuminate\Database\Events\MigrationsStarted;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use MiracleDB\SchemaCliResult;
use MiracleDB\SchemaDdlPublisher;

final class SchemaHybridHook
{
    private bool $capturing = false;

    /** @var list<string> */
    private array $ddlStatements = [];

    public function __construct(private readonly SchemaDdlPublisher $publisher)
    {
    }

    public function register(): void
    {
        Event::listen(MigrationsStarted::class, [$this, 'handleMigrationsStarted']);
        Event::listen(MigrationsEnded::class, [$this, 'handleMigrationsEnded']);

        DB::listen(function (QueryExecuted $query): void {
            $this->captureQuery($query);
        });
    }

    public function handleMigrationsStarted(object $event): void
    {
        $this->capturing = false;
        $this->ddlStatements = [];

        if ($this->isPretend($event)) {
            return;
        }

        $this->capturing = true;
    }

    public function handleMigrationsEnded(object $event): void
    {
        if (!$this->capturing) {
            return;
        }

        $ddlStatements = $this->ddlStatements;
        $this->capturing = false;
        $this->ddlStatements = [];

        if ($ddlStatements === []) {
            return;
        }

        $schema = $this->schemaPath();
        $result = $this->publisher->publish(
            schema: $schema,
            ddlStatements: $ddlStatements,
            lock: $this->stringConfig('miracledb.schema.hybrid.lock', $schema . '.lock'),
            allowBackfill: $this->boolConfig('miracledb.schema.hybrid.allow_backfill'),
            allowDestructive: $this->boolConfig('miracledb.schema.hybrid.allow_destructive'),
            allowOffline: $this->boolConfig('miracledb.schema.hybrid.allow_offline'),
            data: $this->stringConfig('miracledb.schema.hybrid.data')
                ?? $this->stringConfig('miracledb.schema.data'),
            keyFile: $this->stringConfig('miracledb.schema.hybrid.key-file')
                ?? $this->stringConfig('miracledb.schema.key-file'),
            asUser: $this->stringConfig('miracledb.schema.hybrid.as-user'),
            auditFile: $this->stringConfig('miracledb.schema.hybrid.audit-file')
                ?? $this->stringConfig('miracledb.schema.audit-file'),
        );

        if (!$result->successful()) {
            $this->handleFailure($result);
        }
    }

    public function captureQuery(QueryExecuted $query): void
    {
        if (!$this->capturing) {
            return;
        }

        $configuredConnection = $this->stringConfig('miracledb.schema.hybrid.connection');
        if ($configuredConnection !== null && $query->connectionName !== $configuredConnection) {
            return;
        }

        $sql = method_exists($query, 'toRawSql') ? $query->toRawSql() : $query->sql;
        if (self::isSupportedDdl($sql)) {
            $this->ddlStatements[] = $sql;
        }
    }

    public static function isSupportedDdl(string $sql): bool
    {
        $sql = ltrim($sql);

        return preg_match(
            '/^(CREATE\s+(?:UNIQUE\s+)?INDEX|CREATE\s+(?:TABLE|EXTENSION|SEQUENCE)|ALTER\s+TABLE|DROP\s+(?:TABLE|INDEX|SCHEMA|VIEW|MATERIALIZED\s+VIEW|SEQUENCE|TYPE|DOMAIN|COLLATION|EXTENSION|FUNCTION|PROCEDURE|TRIGGER|POLICY|RULE)|COMMENT\s+ON)\b/i',
            $sql,
        ) === 1;
    }

    private function schemaPath(): string
    {
        $schema = $this->stringConfig('miracledb.schema.hybrid.schema')
            ?? $this->stringConfig('miracledb.schema.desired');
        if ($schema === null) {
            throw new \RuntimeException('miracledb schema hybrid requires miracledb.schema.hybrid.schema');
        }

        return $schema;
    }

    private function isPretend(object $event): bool
    {
        $options = [];
        if (property_exists($event, 'options') && is_array($event->options)) {
            $options = $event->options;
        }

        return filter_var($options['pretend'] ?? false, FILTER_VALIDATE_BOOL);
    }

    private function handleFailure(SchemaCliResult $result): void
    {
        $message = trim($result->stderr !== '' ? $result->stderr : $result->stdout);
        if ($message === '') {
            $message = 'schema hybrid hook failed';
        }

        if ($this->stringConfig('miracledb.schema.hybrid.on_error', 'fail') === 'warn') {
            error_log($message);

            return;
        }

        throw new \RuntimeException($message);
    }

    private function boolConfig(string $key): bool
    {
        return filter_var(config($key, false), FILTER_VALIDATE_BOOL);
    }

    private function stringConfig(string $key, ?string $default = null): ?string
    {
        $value = config($key, $default);
        if (!is_string($value)) {
            return null;
        }

        $value = trim($value);

        return $value === '' ? null : $value;
    }
}
