<?php

declare(strict_types=1);

namespace MiracleDB\Tests;

use MiracleDB\SchemaCliRunner;
use MiracleDB\SchemaDdlPublisher;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class SchemaDdlPublisherTest extends TestCase
{
    #[Test]
    public function publishAppliesDdlStatementsToWorkFileThenPublishesSchema(): void
    {
        $dir = self::tempDir();
        $schema = $dir . '/schema.miracledb';
        $log = $dir . '/argv.jsonl';
        $counter = $dir . '/counter';
        file_put_contents($schema, "version: 1\nentities: {}\n");

        $publisher = new SchemaDdlPublisher(new SchemaCliRunner(
            binary: self::fakeApplyDdlBinary($dir),
            env: [
                'MIRACLEDB_FAKE_LOG' => $log,
                'MIRACLEDB_FAKE_COUNTER' => $counter,
            ],
        ));

        $result = $publisher->publish(
            schema: $schema,
            ddlStatements: [
                'CREATE TABLE customers (id TEXT PRIMARY KEY);',
                'ALTER TABLE customers ADD COLUMN email TEXT;',
            ],
            lock: $dir . '/schema.lock',
            allowBackfill: true,
            allowDestructive: true,
        );

        self::assertTrue($result->successful(), $result->stderr);
        self::assertStringContainsString('HYBRID applied 2 DDL statement(s)', $result->stdout);
        $published = (string) file_get_contents($schema);
        self::assertStringContainsString('# applied 1: CREATE TABLE customers', $published);
        self::assertStringContainsString('# applied 2: ALTER TABLE customers', $published);

        $argvs = self::readJsonLines($log);
        self::assertCount(2, $argvs);
        self::assertSame('apply-ddl', $argvs[0][2]);
        self::assertContains('--catalog', $argvs[0]);
        self::assertContains('--allow-backfill', $argvs[0]);
        self::assertContains('--confirm-destructive', $argvs[0]);
        self::assertNotContains($schema, $argvs[0], 'original schema path must not be mutated by apply-ddl');
    }

    #[Test]
    public function publishFailureLeavesOriginalSchemaUntouched(): void
    {
        $dir = self::tempDir();
        $schema = $dir . '/schema.miracledb';
        $log = $dir . '/argv.jsonl';
        $counter = $dir . '/counter';
        $original = "version: 1\nentities: {}\n";
        file_put_contents($schema, $original);

        $publisher = new SchemaDdlPublisher(new SchemaCliRunner(
            binary: self::fakeApplyDdlBinary($dir, failAt: 2),
            env: [
                'MIRACLEDB_FAKE_LOG' => $log,
                'MIRACLEDB_FAKE_COUNTER' => $counter,
            ],
        ));

        $result = $publisher->publish(
            schema: $schema,
            ddlStatements: [
                'CREATE TABLE customers (id TEXT PRIMARY KEY);',
                'ALTER TABLE customers ADD COLUMN email TEXT;',
            ],
        );

        self::assertFalse($result->successful());
        self::assertSame(44, $result->exitCode);
        self::assertStringContainsString('statement 2', $result->stderr);
        self::assertStringContainsString('boom 2', $result->stderr);
        self::assertSame($original, file_get_contents($schema));
        self::assertCount(2, self::readJsonLines($log));
    }

    #[Test]
    public function publishEmptyBatchDoesNotStartProcess(): void
    {
        $dir = self::tempDir();
        $schema = $dir . '/schema.miracledb';
        $log = $dir . '/argv.jsonl';
        file_put_contents($schema, "version: 1\nentities: {}\n");

        $publisher = new SchemaDdlPublisher(new SchemaCliRunner(
            binary: self::fakeApplyDdlBinary($dir),
            env: ['MIRACLEDB_FAKE_LOG' => $log],
        ));

        $result = $publisher->publish($schema, ["\n", '   ']);

        self::assertTrue($result->successful(), $result->stderr);
        self::assertStringContainsString('HYBRID 0 DDL statement(s)', $result->stdout);
        self::assertFileDoesNotExist($log);
    }

    private static function tempDir(): string
    {
        $dir = sys_get_temp_dir() . '/miracledb-php-test-' . bin2hex(random_bytes(8));
        if (!mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new \RuntimeException("failed to create temp dir `{$dir}`");
        }

        return realpath($dir) ?: $dir;
    }

    /**
     * @return list<list<string>>
     */
    private static function readJsonLines(string $path): array
    {
        $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        self::assertIsArray($lines);

        return array_map(
            static fn (string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR),
            $lines,
        );
    }

    private static function fakeApplyDdlBinary(string $dir, ?int $failAt = null): string
    {
        $path = $dir . '/miracledb-fake';
        $php = PHP_BINARY;
        $failAtLiteral = var_export($failAt, true);
        $script = <<<PHP
#!{$php}
<?php

\$log = getenv('MIRACLEDB_FAKE_LOG');
if (\$log !== false && \$log !== '') {
    file_put_contents(\$log, json_encode(\$argv, JSON_THROW_ON_ERROR) . "\\n", FILE_APPEND);
}

if (\$argc < 3 || \$argv[1] !== 'schema' || \$argv[2] !== 'apply-ddl') {
    fwrite(STDERR, 'unexpected command');
    exit(99);
}

\$counterPath = getenv('MIRACLEDB_FAKE_COUNTER') ?: sys_get_temp_dir() . '/miracledb-fake-counter';
\$count = is_file(\$counterPath) ? ((int) file_get_contents(\$counterPath)) + 1 : 1;
file_put_contents(\$counterPath, (string) \$count);

\$catalog = null;
\$sql = null;
for (\$i = 3; \$i < \$argc - 1; \$i++) {
    if (\$argv[\$i] === '--catalog') {
        \$catalog = \$argv[\$i + 1];
    }
    if (\$argv[\$i] === '--sql') {
        \$sql = \$argv[\$i + 1];
    }
}
if (!is_string(\$catalog) || !is_string(\$sql)) {
    fwrite(STDERR, 'missing catalog or sql');
    exit(98);
}

\$ddl = trim((string) file_get_contents(\$sql));
file_put_contents(\$catalog, (string) file_get_contents(\$catalog) . "# applied {\$count}: {\$ddl}\\n");

if ({$failAtLiteral} !== null && \$count === {$failAtLiteral}) {
    fwrite(STDERR, "boom {\$count}\\n");
    exit(44);
}

fwrite(STDOUT, "APPLIED 1 change(s)\\n");
exit(0);
PHP;
        file_put_contents($path, $script);
        chmod($path, 0700);

        return $path;
    }
}
