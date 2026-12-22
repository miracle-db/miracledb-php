<?php

declare(strict_types=1);

namespace MiracleDB\Tests;

use MiracleDB\SchemaCliRunner;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class SchemaCliRunnerTest extends TestCase
{
    #[Test]
    public function emptyBinaryIsRefused(): void
    {
        foreach (['', '   '] as $binary) {
            try {
                new SchemaCliRunner($binary);
                self::fail('empty binary accepted');
            } catch (\InvalidArgumentException) {
            }
        }
        self::assertSame('miracledb', (new SchemaCliRunner())->planCommand('d.yaml', 'c.yaml')[0]);
    }

    #[Test]
    public function binaryThatCannotStartIsAnExceptionNotAResult(): void
    {
        $runner = new SchemaCliRunner('/nonexistent/miracledb-' . bin2hex(random_bytes(4)));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('failed to start miracledb schema command');

        $runner->plan('d.yaml', 'c.yaml');
    }

    #[Test]
    public function planCommandWithCatalogUsesCatalogFlag(): void
    {
        self::assertSame(
            ['mdb', 'schema', 'plan', '--catalog', 'cat.yaml', '--desired', 'd.yaml'],
            (new SchemaCliRunner('mdb'))->planCommand('d.yaml', catalog: 'cat.yaml'),
        );
    }

    #[Test]
    public function planCommandBuildsArgvWithoutShellEscaping(): void
    {
        $runner = new SchemaCliRunner('/opt/miracledb');

        $command = $runner->planCommand(
            desired: '/tmp/desired schema.yaml',
            current: '/tmp/current; rm -rf nope.yaml',
        );

        self::assertSame([
            '/opt/miracledb',
            'schema',
            'plan',
            '--current',
            '/tmp/current; rm -rf nope.yaml',
            '--desired',
            '/tmp/desired schema.yaml',
        ], $command);
    }

    #[Test]
    public function planCommandRequiresExactlyOneCurrentSource(): void
    {
        $runner = new SchemaCliRunner();

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('current or catalog');

        $runner->planCommand(desired: 'desired.yaml');
    }

    #[Test]
    public function applyCommandRejectsOutputWithCatalogBeforeProcess(): void
    {
        $runner = new SchemaCliRunner();

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('catalog and output');

        $runner->applyCommand(
            desired: 'desired.yaml',
            catalog: 'catalog.yaml',
            output: 'out.yaml',
        );
    }

    #[Test]
    public function applyCommandRequiresOutputForNonDryRunFileApplyBeforeProcess(): void
    {
        $runner = new SchemaCliRunner();

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('requires output');

        $runner->applyCommand(
            desired: 'desired.yaml',
            current: 'current.yaml',
        );
    }

    #[Test]
    public function applyDryRunDoesNotRequireOutputAndIncludesRiskFlags(): void
    {
        $runner = new SchemaCliRunner('miracledb');

        $command = $runner->applyCommand(
            desired: 'desired.yaml',
            current: 'current.yaml',
            allowBackfill: true,
            allowDestructive: true,
            allowOffline: true,
            dryRun: true,
            data: 'data/wal.log',
            asUser: 'schema-ops',
            auditFile: 'schema-audit.log',
        );

        self::assertSame([
            'miracledb',
            'schema',
            'apply',
            '--current',
            'current.yaml',
            '--desired',
            'desired.yaml',
            '--allow-backfill',
            '--confirm-destructive',
            '--allow-offline',
            '--dry-run',
            '--data',
            'data/wal.log',
            '--as-user',
            'schema-ops',
            '--audit-file',
            'schema-audit.log',
        ], $command);
    }

    #[Test]
    public function applyDdlCommandBuildsArgvWithoutShellEscaping(): void
    {
        $runner = new SchemaCliRunner('/opt/miracledb');

        $command = $runner->applyDdlCommand(
            sql: '/tmp/2026_07_05_create; rm -rf nope.sql',
            current: '/tmp/current schema.yaml',
            output: '/tmp/schema next.yaml',
            allowBackfill: true,
            allowDestructive: true,
            allowOffline: true,
            data: 'data/wal.log',
            keyFile: 'keys/prod.key',
            asUser: 'schema-ops',
            auditFile: 'schema-audit.log',
        );

        self::assertSame([
            '/opt/miracledb',
            'schema',
            'apply-ddl',
            '--current',
            '/tmp/current schema.yaml',
            '--sql',
            '/tmp/2026_07_05_create; rm -rf nope.sql',
            '--output',
            '/tmp/schema next.yaml',
            '--allow-backfill',
            '--confirm-destructive',
            '--allow-offline',
            '--data',
            'data/wal.log',
            '--key-file',
            'keys/prod.key',
            '--as-user',
            'schema-ops',
            '--audit-file',
            'schema-audit.log',
        ], $command);
    }

    #[Test]
    public function applyDdlCommandRequiresOutputForNonDryRunFileApplyBeforeProcess(): void
    {
        $runner = new SchemaCliRunner();

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('requires output');

        $runner->applyDdlCommand(
            sql: 'migration.sql',
            current: 'current.yaml',
        );
    }

    #[Test]
    public function runCommandCapturesExitCodeStdoutAndStderr(): void
    {
        $runner = new SchemaCliRunner(PHP_BINARY);

        $result = $runner->runCommand([
            PHP_BINARY,
            '-r',
            'fwrite(STDOUT, "ok\n"); fwrite(STDERR, "warn\n"); exit(7);',
        ]);

        self::assertSame(7, $result->exitCode);
        self::assertSame("ok\n", $result->stdout);
        self::assertSame("warn\n", $result->stderr);
        self::assertFalse($result->successful());
    }

    #[Test]
    public function adoptCreatesCatalogAfterValidationWithoutDatabaseMutation(): void
    {
        $dir = self::tempDir();
        $desired = $dir . '/desired; rm -rf nope.yaml';
        $catalog = $dir . '/catalog.yaml';
        $log = $dir . '/argv.log';
        file_put_contents($desired, "version: 1\nentities: {}\n");

        $runner = new SchemaCliRunner(self::fakeMiracledbBinary($dir, 0), env: [
            'MIRACLEDB_FAKE_LOG' => $log,
        ]);

        $result = $runner->adopt($desired, $catalog);

        self::assertTrue($result->successful(), $result->stderr);
        self::assertSame(file_get_contents($desired), file_get_contents($catalog));
        self::assertStringContainsString('ADOPTED local schema baseline', $result->stdout);
        self::assertStringContainsString('no database/runtime mutation', $result->stdout);
        $argv = json_decode((string) file_get_contents($log), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame([self::fakeArgvPrefix($dir), 'schema', 'plan', '--current'], array_slice($argv, 0, 4));
        self::assertSame('--desired', $argv[5]);
        self::assertSame($argv[4], $argv[6]);
        self::assertStringStartsWith($dir . '/.miracledb-schema-validate-', $argv[4]);
    }

    #[Test]
    public function adoptRefusesExistingCatalogWithoutForceBeforeValidation(): void
    {
        $dir = self::tempDir();
        $desired = $dir . '/desired.yaml';
        $catalog = $dir . '/catalog.yaml';
        $log = $dir . '/argv.log';
        file_put_contents($desired, "version: 1\nentities: {}\n");
        file_put_contents($catalog, "old\n");

        $runner = new SchemaCliRunner(self::fakeMiracledbBinary($dir, 0), env: [
            'MIRACLEDB_FAKE_LOG' => $log,
        ]);

        $result = $runner->adopt($desired, $catalog);

        self::assertFalse($result->successful());
        self::assertStringContainsString('catalog already exists', $result->stderr);
        self::assertSame("old\n", file_get_contents($catalog));
        self::assertFileDoesNotExist($log);
    }

    #[Test]
    public function adoptValidationFailureDoesNotWriteCatalog(): void
    {
        $dir = self::tempDir();
        $desired = $dir . '/desired.yaml';
        $catalog = $dir . '/catalog.yaml';
        file_put_contents($desired, "not: valid: yaml\n");

        $runner = new SchemaCliRunner(self::fakeMiracledbBinary($dir, 42, 'bad schema'), env: [
            'MIRACLEDB_FAKE_LOG' => $dir . '/argv.log',
        ]);

        $result = $runner->adopt($desired, $catalog);

        self::assertSame(42, $result->exitCode);
        self::assertStringContainsString('bad schema', $result->stderr);
        self::assertFileDoesNotExist($catalog);
    }

    #[Test]
    public function adoptRejectsOversizedDesiredBeforeStartingValidator(): void
    {
        $dir = self::tempDir();
        $desired = $dir . '/desired.yaml';
        $catalog = $dir . '/catalog.yaml';
        $log = $dir . '/argv.log';
        file_put_contents($desired, str_repeat('x', 10 * 1024 * 1024 + 1));

        $runner = new SchemaCliRunner(self::fakeMiracledbBinary($dir, 0), env: [
            'MIRACLEDB_FAKE_LOG' => $log,
        ]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('too large');

        try {
            $runner->adopt($desired, $catalog);
        } finally {
            self::assertFileDoesNotExist($catalog);
            self::assertFileDoesNotExist($log);
        }
    }

    #[Test]
    public function adoptForceOverwritesCatalogAtomicallyAfterValidation(): void
    {
        $dir = self::tempDir();
        $desired = $dir . '/desired.yaml';
        $catalog = $dir . '/catalog.yaml';
        file_put_contents($desired, "version: 2\nentities: {}\n");
        file_put_contents($catalog, "version: 1\nentities: {}\n");

        $runner = new SchemaCliRunner(self::fakeMiracledbBinary($dir, 0), env: [
            'MIRACLEDB_FAKE_LOG' => $dir . '/argv.log',
        ]);

        $result = $runner->adopt($desired, $catalog, force: true);

        self::assertTrue($result->successful(), $result->stderr);
        self::assertSame(file_get_contents($desired), file_get_contents($catalog));
    }

    #[Test]
    public function adoptCopiesValidatedSnapshotEvenIfDesiredChangesDuringValidation(): void
    {
        $dir = self::tempDir();
        $desired = $dir . '/desired.yaml';
        $catalog = $dir . '/catalog.yaml';
        file_put_contents($desired, "version: 1\nentities: {}\n");

        $runner = new SchemaCliRunner(self::fakeMiracledbBinary(
            $dir,
            0,
            '',
            mutateDesiredPath: $desired,
            mutateDesiredContent: "corrupted: [\n",
        ), env: [
            'MIRACLEDB_FAKE_LOG' => $dir . '/argv.log',
        ]);

        $result = $runner->adopt($desired, $catalog);

        self::assertTrue($result->successful(), $result->stderr);
        self::assertSame("version: 1\nentities: {}\n", file_get_contents($catalog));
        self::assertSame("corrupted: [\n", file_get_contents($desired));
    }

    #[Test]
    public function adoptWithoutForceDoesNotOverwriteCatalogCreatedDuringValidation(): void
    {
        $dir = self::tempDir();
        $desired = $dir . '/desired.yaml';
        $catalog = $dir . '/catalog.yaml';
        file_put_contents($desired, "version: 1\nentities: {}\n");

        $runner = new SchemaCliRunner(self::fakeMiracledbBinary(
            $dir,
            0,
            '',
            createCatalogPath: $catalog,
            createCatalogContent: "racing writer\n",
        ), env: [
            'MIRACLEDB_FAKE_LOG' => $dir . '/argv.log',
        ]);

        $result = $runner->adopt($desired, $catalog);

        self::assertFalse($result->successful());
        self::assertStringContainsString('catalog already exists', $result->stderr);
        self::assertSame("racing writer\n", file_get_contents($catalog));
    }

    private static function tempDir(): string
    {
        $dir = sys_get_temp_dir() . '/miracledb-php-test-' . bin2hex(random_bytes(8));
        if (!mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new \RuntimeException("failed to create temp dir `{$dir}`");
        }

        return realpath($dir) ?: $dir;
    }

    private static function fakeArgvPrefix(string $dir): string
    {
        return $dir . '/miracledb-fake';
    }

    private static function fakeMiracledbBinary(
        string $dir,
        int $exitCode,
        string $stderr = '',
        ?string $mutateDesiredPath = null,
        ?string $mutateDesiredContent = null,
        ?string $createCatalogPath = null,
        ?string $createCatalogContent = null,
    ): string {
        $path = self::fakeArgvPrefix($dir);
        $php = PHP_BINARY;
        $stderrLiteral = var_export($stderr, true);
        $mutateDesiredPathLiteral = var_export($mutateDesiredPath, true);
        $mutateDesiredContentLiteral = var_export($mutateDesiredContent, true);
        $createCatalogPathLiteral = var_export($createCatalogPath, true);
        $createCatalogContentLiteral = var_export($createCatalogContent, true);
        $script = <<<PHP
#!{$php}
<?php

\$log = getenv('MIRACLEDB_FAKE_LOG');
if (\$log !== false && \$log !== '') {
    file_put_contents(\$log, json_encode(\$argv, JSON_THROW_ON_ERROR));
}
if (\$argc >= 3 && \$argv[1] === 'schema' && \$argv[2] === 'plan') {
    if ({$mutateDesiredPathLiteral} !== null) {
        file_put_contents({$mutateDesiredPathLiteral}, {$mutateDesiredContentLiteral});
    }
    if ({$createCatalogPathLiteral} !== null) {
        file_put_contents({$createCatalogPathLiteral}, {$createCatalogContentLiteral});
    }
    fwrite(STDOUT, "PLAN 0 change(s)\n");
    fwrite(STDERR, {$stderrLiteral});
    exit({$exitCode});
}
fwrite(STDERR, 'unexpected command');
exit(99);
PHP;
        file_put_contents($path, $script);
        chmod($path, 0700);

        return $path;
    }
}
