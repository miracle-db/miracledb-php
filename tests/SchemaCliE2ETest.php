<?php

declare(strict_types=1);

namespace MiracleDB\Tests;

use MiracleDB\SchemaCliRunner;
use MiracleDB\SchemaDdlPublisher;
use PHPUnit\Framework\TestCase;

/**
 * docs/guide/sdk-builder-schema-parity.md section 8 against the real
 * `miracledb` binary (MDB_SERVER_BIN; skipped without it, failed with
 * MDB_REQUIRE_E2E=1). No server and no database: local schema files only.
 */
final class SchemaCliE2ETest extends TestCase
{
    private const CURRENT = <<<'YAML'
version: 1
entities:
  accounts:
    fields:
      id: { type: string, primary: true, required: true }

YAML;

    private const DESIRED = <<<'YAML'
version: 1
entities:
  accounts:
    fields:
      id: { type: string, primary: true, required: true }
      note: { type: string }

YAML;

    private string $dir = '';
    private ?SchemaCliRunner $runner = null;

    protected function setUp(): void
    {
        $bin = getenv('MDB_SERVER_BIN');
        if ($bin === false || $bin === '') {
            if (getenv('MDB_REQUIRE_E2E') === '1') {
                self::fail('MDB_SERVER_BIN is required (MDB_REQUIRE_E2E=1)');
            }
            self::markTestSkipped('MDB_SERVER_BIN not set');
        }
        $this->dir = sys_get_temp_dir() . '/mdb-php-schema-cli-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
        file_put_contents($this->dir . '/current.yaml', self::CURRENT);
        file_put_contents($this->dir . '/desired.yaml', self::DESIRED);
        $this->runner = new SchemaCliRunner($bin, $this->dir);
    }

    protected function tearDown(): void
    {
        if ($this->dir !== '' && is_dir($this->dir)) {
            foreach (scandir($this->dir) ?: [] as $file) {
                if ($file !== '.' && $file !== '..') {
                    @unlink($this->dir . '/' . $file);
                }
            }
            @rmdir($this->dir);
        }
    }

    private function runner(): SchemaCliRunner
    {
        return $this->runner ?? throw new \LogicException('setUp did not run');
    }

    public function testPlanPrintsTheDiffAndExitsZero(): void
    {
        $result = $this->runner()->plan($this->dir . '/desired.yaml', current: $this->dir . '/current.yaml');

        self::assertTrue($result->successful(), $result->stderr);
        self::assertSame(0, $result->exitCode);
        self::assertStringContainsString('accounts.note', $result->stdout);
    }

    public function testApplyDdlDryRunLeavesTheCatalogUnchanged(): void
    {
        $catalog = $this->dir . '/current.yaml';
        file_put_contents($this->dir . '/add.sql', "ALTER TABLE accounts ADD COLUMN note TEXT\n");
        $before = (string) file_get_contents($catalog);

        $result = $this->runner()->applyDdl($this->dir . '/add.sql', catalog: $catalog, dryRun: true);

        self::assertTrue($result->successful(), $result->stderr);
        self::assertStringContainsString('accounts.note', $result->stdout);
        self::assertSame($before, file_get_contents($catalog));
    }

    public function testPublishAppliesEveryStatementOrLeavesTheSchemaUnchanged(): void
    {
        $schema = $this->dir . '/current.yaml';
        $publisher = new SchemaDdlPublisher($this->runner());

        $ok = $publisher->publish($schema, [
            'ALTER TABLE accounts ADD COLUMN note TEXT',
            'CREATE TABLE ledgers (id TEXT PRIMARY KEY)',
        ], lock: $this->dir . '/schema.lock');

        self::assertTrue($ok->successful(), $ok->stderr);
        $published = (string) file_get_contents($schema);
        self::assertStringContainsString('note:', $published);
        self::assertStringContainsString('ledgers:', $published);

        // flock-based lock: the lock file is never deleted.
        self::assertFileExists($this->dir . '/schema.lock');

        $failed = $publisher->publish($schema, [
            'CREATE TABLE audits (id TEXT PRIMARY KEY)',
            'ALTER TABLE no_such_entity ADD COLUMN x TEXT',
        ], lock: $this->dir . '/schema.lock');

        self::assertFalse($failed->successful());
        self::assertStringContainsString('statement 2', $failed->stderr);
        self::assertSame($published, file_get_contents($schema));
        self::assertFileExists($this->dir . '/schema.lock');
    }

    public function testAdoptRefusesAnExistingCatalogUnlessForced(): void
    {
        $catalog = $this->dir . '/catalog.yaml';
        file_put_contents($catalog, self::CURRENT);

        $refused = $this->runner()->adopt($this->dir . '/desired.yaml', $catalog);
        self::assertFalse($refused->successful());
        self::assertSame(self::CURRENT, file_get_contents($catalog));

        $forced = $this->runner()->adopt($this->dir . '/desired.yaml', $catalog, force: true);
        self::assertTrue($forced->successful(), $forced->stderr);
        self::assertSame(self::DESIRED, file_get_contents($catalog));
    }

    public function testReplacedFilesKeepTheirPermissions(): void
    {
        $schema = $this->dir . '/mode.yaml';
        file_put_contents($schema, self::CURRENT);
        chmod($schema, 0640);
        $publisher = new SchemaDdlPublisher($this->runner());
        $published = $publisher->publish($schema, ['CREATE TABLE added (id TEXT PRIMARY KEY)']);
        self::assertTrue($published->successful(), $published->stderr);

        $adopted = $this->dir . '/adopted.yaml';
        self::assertTrue($this->runner()->adopt($schema, $adopted)->successful());
        clearstatcache();
        self::assertSame(0640, fileperms($schema) & 0777);
        self::assertSame(0644, fileperms($adopted) & 0777, 'readable by the user of the server');
    }
}
