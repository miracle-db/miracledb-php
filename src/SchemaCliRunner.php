<?php

declare(strict_types=1);

namespace MiracleDB;

final class SchemaCliRunner
{
    private const MAX_SCHEMA_BYTES = 10 * 1024 * 1024;

    /**
     * @param array<string, string>|null $env
     */
    public function __construct(
        private readonly string $binary = 'miracledb',
        private readonly ?string $cwd = null,
        private readonly ?array $env = null,
    ) {
        if (trim($this->binary) === '') {
            throw new \InvalidArgumentException('miracledb binary path must not be empty');
        }
    }

    public function plan(
        string $desired,
        ?string $current = null,
        ?string $catalog = null,
    ): SchemaCliResult {
        return $this->runCommand($this->planCommand($desired, $current, $catalog));
    }

    /**
     * @return list<string>
     */
    public function planCommand(
        string $desired,
        ?string $current = null,
        ?string $catalog = null,
    ): array {
        $desired = self::requiredPath($desired, 'desired schema');

        $command = [$this->binary, 'schema', 'plan'];
        self::appendCurrentSource($command, $current, $catalog);
        $command[] = '--desired';
        $command[] = $desired;

        return $command;
    }

    public function apply(
        string $desired,
        ?string $current = null,
        ?string $catalog = null,
        ?string $output = null,
        bool $allowBackfill = false,
        bool $allowDestructive = false,
        bool $allowOffline = false,
        bool $dryRun = false,
        ?string $data = null,
        ?string $keyFile = null,
        ?string $asUser = null,
        ?string $auditFile = null,
    ): SchemaCliResult {
        return $this->runCommand($this->applyCommand(
            desired: $desired,
            current: $current,
            catalog: $catalog,
            output: $output,
            allowBackfill: $allowBackfill,
            allowDestructive: $allowDestructive,
            allowOffline: $allowOffline,
            dryRun: $dryRun,
            data: $data,
            keyFile: $keyFile,
            asUser: $asUser,
            auditFile: $auditFile,
        ));
    }

    public function applyDdl(
        string $sql,
        ?string $current = null,
        ?string $catalog = null,
        ?string $output = null,
        bool $allowBackfill = false,
        bool $allowDestructive = false,
        bool $allowOffline = false,
        bool $dryRun = false,
        ?string $data = null,
        ?string $keyFile = null,
        ?string $asUser = null,
        ?string $auditFile = null,
    ): SchemaCliResult {
        return $this->runCommand($this->applyDdlCommand(
            sql: $sql,
            current: $current,
            catalog: $catalog,
            output: $output,
            allowBackfill: $allowBackfill,
            allowDestructive: $allowDestructive,
            allowOffline: $allowOffline,
            dryRun: $dryRun,
            data: $data,
            keyFile: $keyFile,
            asUser: $asUser,
            auditFile: $auditFile,
        ));
    }

    /**
     * @return list<string>
     */
    public function applyDdlCommand(
        string $sql,
        ?string $current = null,
        ?string $catalog = null,
        ?string $output = null,
        bool $allowBackfill = false,
        bool $allowDestructive = false,
        bool $allowOffline = false,
        bool $dryRun = false,
        ?string $data = null,
        ?string $keyFile = null,
        ?string $asUser = null,
        ?string $auditFile = null,
    ): array {
        $sql = self::requiredPath($sql, 'SQL DDL');
        $output = self::optionalPath($output);
        $catalog = self::optionalPath($catalog);

        if ($catalog !== null && $output !== null) {
            throw new \InvalidArgumentException('schema apply-ddl cannot combine catalog and output');
        }
        if (!$dryRun && $catalog === null && $output === null) {
            throw new \InvalidArgumentException('schema apply-ddl requires output when catalog is not used');
        }

        $command = [$this->binary, 'schema', 'apply-ddl'];
        self::appendCurrentSource($command, $current, $catalog);
        $command[] = '--sql';
        $command[] = $sql;
        self::appendOptional($command, '--output', $output);

        if ($allowBackfill) {
            $command[] = '--allow-backfill';
        }
        if ($allowDestructive) {
            $command[] = '--confirm-destructive';
        }
        if ($allowOffline) {
            $command[] = '--allow-offline';
        }
        if ($dryRun) {
            $command[] = '--dry-run';
        }

        self::appendOptional($command, '--data', $data);
        self::appendOptional($command, '--key-file', $keyFile);
        self::appendOptional($command, '--as-user', $asUser);
        self::appendOptional($command, '--audit-file', $auditFile);

        return $command;
    }

    /**
     * @return list<string>
     */
    public function applyCommand(
        string $desired,
        ?string $current = null,
        ?string $catalog = null,
        ?string $output = null,
        bool $allowBackfill = false,
        bool $allowDestructive = false,
        bool $allowOffline = false,
        bool $dryRun = false,
        ?string $data = null,
        ?string $keyFile = null,
        ?string $asUser = null,
        ?string $auditFile = null,
    ): array {
        $desired = self::requiredPath($desired, 'desired schema');
        $output = self::optionalPath($output);
        $catalog = self::optionalPath($catalog);

        if ($catalog !== null && $output !== null) {
            throw new \InvalidArgumentException('schema apply cannot combine catalog and output');
        }
        if (!$dryRun && $catalog === null && $output === null) {
            throw new \InvalidArgumentException('schema apply requires output when catalog is not used');
        }

        $command = [$this->binary, 'schema', 'apply'];
        self::appendCurrentSource($command, $current, $catalog);
        $command[] = '--desired';
        $command[] = $desired;
        self::appendOptional($command, '--output', $output);

        if ($allowBackfill) {
            $command[] = '--allow-backfill';
        }
        if ($allowDestructive) {
            $command[] = '--confirm-destructive';
        }
        if ($allowOffline) {
            $command[] = '--allow-offline';
        }
        if ($dryRun) {
            $command[] = '--dry-run';
        }

        self::appendOptional($command, '--data', $data);
        self::appendOptional($command, '--key-file', $keyFile);
        self::appendOptional($command, '--as-user', $asUser);
        self::appendOptional($command, '--audit-file', $auditFile);

        return $command;
    }

    public function adopt(string $desired, string $catalog, bool $force = false): SchemaCliResult
    {
        $desired = self::requiredPath($desired, 'desired schema');
        $catalog = self::requiredPath($catalog, 'catalog schema');

        if (is_file($catalog) && !$force) {
            return self::catalogExistsResult($catalog);
        }

        $snapshot = self::readFile($desired);
        $validationPath = self::snapshotSchemaFile($catalog, $snapshot);
        try {
            $validation = $this->plan(desired: $validationPath, current: $validationPath);
        } finally {
            @unlink($validationPath);
        }
        if (!$validation->successful()) {
            return $validation;
        }

        $published = self::writeFileAtomic($catalog, $snapshot, $force);
        if (!$published) {
            return self::catalogExistsResult($catalog);
        }

        return new SchemaCliResult(
            exitCode: 0,
            stdout: "ADOPTED local schema baseline `{$catalog}` from `{$desired}`; no database/runtime mutation\n",
            stderr: '',
        );
    }

    /**
     * @param list<string> $command
     */
    public function runCommand(array $command): SchemaCliResult
    {
        if ($command === []) {
            throw new \InvalidArgumentException('command must not be empty');
        }

        $stdoutPath = self::tempPath('miracledb-schema-stdout-');
        $stderrPath = self::tempPath('miracledb-schema-stderr-');
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['file', $stdoutPath, 'w'],
            2 => ['file', $stderrPath, 'w'],
        ];

        try {
            error_clear_last();
            $process = @proc_open($command, $descriptors, $pipes, $this->cwd, $this->env);
            if (!is_resource($process)) {
                $reason = error_get_last()['message'] ?? 'unknown error';
                throw new \RuntimeException("failed to start miracledb schema command `{$command[0]}`: {$reason}");
            }

            fclose($pipes[0]);
            $exitCode = proc_close($process);

            return new SchemaCliResult(
                exitCode: $exitCode,
                stdout: (string) file_get_contents($stdoutPath),
                stderr: (string) file_get_contents($stderrPath),
            );
        } finally {
            @unlink($stdoutPath);
            @unlink($stderrPath);
        }
    }

    /**
     * @param list<string> $command
     */
    private static function appendCurrentSource(array &$command, ?string $current, ?string $catalog): void
    {
        $current = self::optionalPath($current);
        $catalog = self::optionalPath($catalog);

        if ($current !== null && $catalog !== null) {
            throw new \InvalidArgumentException('schema command cannot combine current and catalog');
        }
        if ($current === null && $catalog === null) {
            throw new \InvalidArgumentException('schema command requires current or catalog');
        }

        if ($catalog !== null) {
            $command[] = '--catalog';
            $command[] = $catalog;
            return;
        }

        $command[] = '--current';
        $command[] = $current;
    }

    /**
     * @param list<string> $command
     */
    private static function appendOptional(array &$command, string $flag, ?string $value): void
    {
        $value = self::optionalPath($value);
        if ($value === null) {
            return;
        }

        $command[] = $flag;
        $command[] = $value;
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

    private static function tempPath(string $prefix): string
    {
        $path = tempnam(sys_get_temp_dir(), $prefix);
        if ($path === false) {
            throw new \RuntimeException('failed to create temp file for miracledb schema command');
        }

        return $path;
    }

    private static function readFile(string $path): string
    {
        $size = @filesize($path);
        if ($size === false) {
            throw new \RuntimeException("failed to stat schema file `{$path}`");
        }
        if ($size > self::MAX_SCHEMA_BYTES) {
            throw new \RuntimeException(
                "schema file `{$path}` too large: {$size} bytes (max " . self::MAX_SCHEMA_BYTES . ')'
            );
        }

        $content = @file_get_contents($path);
        if ($content === false) {
            throw new \RuntimeException("failed to read schema file `{$path}`");
        }

        return $content;
    }

    private static function catalogExistsResult(string $catalog): SchemaCliResult
    {
        return new SchemaCliResult(
            exitCode: 1,
            stdout: '',
            stderr: "schema adopt refused: catalog already exists at `{$catalog}`; re-run with --force to overwrite\n",
        );
    }

    private static function snapshotSchemaFile(string $catalogPath, string $content): string
    {
        $dir = dirname($catalogPath);
        if (!is_dir($dir)) {
            throw new \RuntimeException("catalog directory does not exist: `{$dir}`");
        }

        $tmp = tempnam($dir, '.miracledb-schema-validate-');
        if ($tmp === false) {
            throw new \RuntimeException("failed to create temporary schema snapshot beside `{$catalogPath}`");
        }
        if (@file_put_contents($tmp, $content) === false) {
            @unlink($tmp);
            throw new \RuntimeException("failed to write temporary schema snapshot `{$tmp}`");
        }

        return $tmp;
    }

    /**
     * Gives a temporary file the permissions of the file it is about to
     * replace, or 0644 for a new file: temporary files are private to their
     * owner, and the server may run as another user.
     *
     * @internal
     */
    public static function keepMode(string $temporary, string $target): void
    {
        $mode = @fileperms($target);
        if (!@chmod($temporary, $mode === false ? 0644 : $mode & 0777)) {
            throw new \RuntimeException("failed to set the permissions of `{$temporary}`");
        }
    }

    private static function writeFileAtomic(string $path, string $content, bool $force): bool
    {
        $dir = dirname($path);
        if (!is_dir($dir)) {
            throw new \RuntimeException("catalog directory does not exist: `{$dir}`");
        }

        $tmp = tempnam($dir, '.miracledb-schema-adopt-');
        if ($tmp === false) {
            throw new \RuntimeException("failed to create temporary catalog beside `{$path}`");
        }

        try {
            if (@file_put_contents($tmp, $content) === false) {
                throw new \RuntimeException("failed to write temporary catalog `{$tmp}`");
            }
            self::keepMode($tmp, $path);
            if (!$force) {
                if (@link($tmp, $path)) {
                    @unlink($tmp);
                    $tmp = '';

                    return true;
                }
                if (is_file($path)) {
                    return false;
                }

                throw new \RuntimeException("failed to publish catalog `{$path}`");
            }
            if (!@rename($tmp, $path)) {
                throw new \RuntimeException("failed to replace catalog `{$path}`");
            }
            $tmp = '';

            return true;
        } finally {
            if ($tmp !== '') {
                @unlink($tmp);
            }
        }
    }
}
