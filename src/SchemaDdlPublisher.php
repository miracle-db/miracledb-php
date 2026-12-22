<?php

declare(strict_types=1);

namespace MiracleDB;

final class SchemaDdlPublisher
{
    private const MAX_DDL_BYTES = 10 * 1024 * 1024;

    public function __construct(private readonly SchemaCliRunner $runner)
    {
    }

    /**
     * @param list<string> $ddlStatements
     */
    public function publish(
        string $schema,
        array $ddlStatements,
        ?string $lock = null,
        bool $allowBackfill = false,
        bool $allowDestructive = false,
        bool $allowOffline = false,
        ?string $data = null,
        ?string $keyFile = null,
        ?string $asUser = null,
        ?string $auditFile = null,
    ): SchemaCliResult {
        $schema = self::requiredPath($schema, 'schema');
        $ddlStatements = self::nonEmptyStatements($ddlStatements);
        if ($ddlStatements === []) {
            return new SchemaCliResult(
                exitCode: 0,
                stdout: "HYBRID 0 DDL statement(s); no schema changes\n",
                stderr: '',
            );
        }

        return $this->withLock($lock, fn (): SchemaCliResult => $this->publishUnlocked(
            schema: $schema,
            ddlStatements: $ddlStatements,
            allowBackfill: $allowBackfill,
            allowDestructive: $allowDestructive,
            allowOffline: $allowOffline,
            data: $data,
            keyFile: $keyFile,
            asUser: $asUser,
            auditFile: $auditFile,
        ));
    }

    /**
     * @param list<string> $ddlStatements
     */
    private function publishUnlocked(
        string $schema,
        array $ddlStatements,
        bool $allowBackfill,
        bool $allowDestructive,
        bool $allowOffline,
        ?string $data,
        ?string $keyFile,
        ?string $asUser,
        ?string $auditFile,
    ): SchemaCliResult {
        $snapshot = self::readSchema($schema);
        $work = self::tempSibling($schema, '.miracledb-schema-hybrid-');
        $stdout = '';
        $stderr = '';

        try {
            self::writeFile($work, $snapshot, 'temporary schema');

            foreach ($ddlStatements as $index => $ddl) {
                $sqlPath = self::tempSibling($schema, '.miracledb-ddl-');
                try {
                    self::writeFile($sqlPath, $ddl . "\n", 'temporary SQL DDL');
                    $result = $this->runner->applyDdl(
                        sql: $sqlPath,
                        catalog: $work,
                        allowBackfill: $allowBackfill,
                        allowDestructive: $allowDestructive,
                        allowOffline: $allowOffline,
                        data: $data,
                        keyFile: $keyFile,
                        asUser: $asUser,
                        auditFile: $auditFile,
                    );
                } finally {
                    @unlink($sqlPath);
                }

                $stdout .= $result->stdout;
                $stderr .= $result->stderr;
                if (!$result->successful()) {
                    $number = $index + 1;

                    return new SchemaCliResult(
                        exitCode: $result->exitCode,
                        stdout: $stdout,
                        stderr: "schema hybrid apply-ddl failed at statement {$number}\n" . $stderr,
                    );
                }
            }

            SchemaCliRunner::keepMode($work, $schema);
            if (!@rename($work, $schema)) {
                throw new \RuntimeException("failed to publish schema `{$schema}`");
            }
            $work = '';

            return new SchemaCliResult(
                exitCode: 0,
                stdout: $stdout . 'HYBRID applied ' . count($ddlStatements) . " DDL statement(s) to `{$schema}`\n",
                stderr: $stderr,
            );
        } finally {
            if ($work !== '') {
                @unlink($work);
            }
        }
    }

    /**
     * @param callable(): SchemaCliResult $callback
     */
    private function withLock(?string $lock, callable $callback): SchemaCliResult
    {
        $lock = self::optionalPath($lock);
        if ($lock === null) {
            return $callback();
        }

        $dir = dirname($lock);
        if (!is_dir($dir)) {
            throw new \RuntimeException("lock directory does not exist: `{$dir}`");
        }

        $handle = @fopen($lock, 'c');
        if ($handle === false) {
            throw new \RuntimeException("failed to open schema hybrid lock `{$lock}`");
        }

        try {
            if (!flock($handle, LOCK_EX)) {
                throw new \RuntimeException("failed to acquire schema hybrid lock `{$lock}`");
            }

            return $callback();
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /**
     * @param list<string> $statements
     * @return list<string>
     */
    private static function nonEmptyStatements(array $statements): array
    {
        $out = [];
        foreach ($statements as $statement) {
            $statement = trim($statement);
            if ($statement === '') {
                continue;
            }
            if (strlen($statement) > self::MAX_DDL_BYTES) {
                throw new \RuntimeException('SQL DDL statement too large: ' . strlen($statement) . ' bytes');
            }
            $out[] = $statement;
        }

        return $out;
    }

    private static function readSchema(string $path): string
    {
        $size = @filesize($path);
        if ($size === false) {
            throw new \RuntimeException("failed to stat schema file `{$path}`");
        }
        if ($size > self::MAX_DDL_BYTES) {
            throw new \RuntimeException("schema file `{$path}` too large: {$size} bytes");
        }

        $content = @file_get_contents($path);
        if ($content === false) {
            throw new \RuntimeException("failed to read schema file `{$path}`");
        }

        return $content;
    }

    private static function tempSibling(string $path, string $prefix): string
    {
        $dir = dirname($path);
        if (!is_dir($dir)) {
            throw new \RuntimeException("schema directory does not exist: `{$dir}`");
        }

        $tmp = tempnam($dir, $prefix);
        if ($tmp === false) {
            throw new \RuntimeException("failed to create temporary file beside `{$path}`");
        }

        return $tmp;
    }

    private static function writeFile(string $path, string $content, string $label): void
    {
        if (@file_put_contents($path, $content) === false) {
            throw new \RuntimeException("failed to write {$label} `{$path}`");
        }
    }

    private static function requiredPath(string $value, string $label): string
    {
        $value = trim($value);
        if ($value === '') {
            throw new \InvalidArgumentException("{$label} path must not be empty");
        }

        return $value;
    }

    private static function optionalPath(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $value = trim($value);

        return $value === '' ? null : $value;
    }
}
