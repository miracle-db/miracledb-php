<?php

declare(strict_types=1);

namespace MiracleDB\Tests;

use MiracleDB\ConnectionConfig;
use MiracleDB\MiracleDB;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/** E2E schema discovery (`SHOW ENTITIES` / `SHOW FIELDS`). */
final class SchemaDiscoveryE2ETest extends TestCase
{
    private static ?ServerHandle $server = null;
    private static ?string $tempDir = null;
    private static ?string $binaryPath = null;
    private MiracleDB $db;

    public static function setUpBeforeClass(): void
    {
        self::$binaryPath = ServerHandle::findBinary();
        if (self::$binaryPath === null) {
            return;
        }

        self::$tempDir = sys_get_temp_dir() . '/miracledb-schema-test-' . bin2hex(random_bytes(4));
        mkdir(self::$tempDir, 0o755, true);
        $wal = self::$tempDir . '/wal.log';
        $schema = self::$tempDir . '/schema.yaml';
        file_put_contents($schema, <<<'YAML'
version: 1
entities:
  customers:
    fields:
      id:
        type: string
        primary: true
        required: true
      country:
        type: iso_country_code
        required: true
YAML);

        $port = self::findFreePort();
        self::$server = new ServerHandle($port, $wal, $schema);
        self::$server->start(self::$binaryPath);
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$server !== null) {
            self::$server->stop();
            self::$server = null;
        }
        if (self::$tempDir !== null && is_dir(self::$tempDir)) {
            self::removeDir(self::$tempDir);
            self::$tempDir = null;
        }
    }

    private static function findFreePort(): int
    {
        $sock = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        if ($sock === false) {
            throw new \RuntimeException("failed to bind ephemeral port: {$errstr}");
        }
        $name = stream_socket_get_name($sock, false);
        fclose($sock);
        if ($name === false) {
            throw new \RuntimeException('failed to read ephemeral port name');
        }
        $parts = explode(':', $name);

        return (int) end($parts);
    }

    private static function removeDir(string $dir): void
    {
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($items as $item) {
            if ($item->isDir()) {
                rmdir($item->getPathname());
            } else {
                unlink($item->getPathname());
            }
        }
        rmdir($dir);
    }

    protected function setUp(): void
    {
        if (self::$server === null) {
            $this->markTestSkipped(
                'miracledb binary not found; run `cargo build --bin miracledb` to enable E2E tests',
            );
        }
        $this->db = new MiracleDB(new ConnectionConfig(
            host: self::$server->host,
            port: self::$server->port,
            database: 'miracledb',
        ));
    }

    #[Test]
    public function schemaEntitiesListsCustomers(): void
    {
        $entities = $this->db->schema()->entities();
        $customers = null;
        foreach ($entities as $e) {
            if ($e->entity === 'customers') {
                $customers = $e;
                break;
            }
        }
        self::assertNotNull($customers);
        self::assertSame(2, $customers->fields);
        self::assertSame('id', $customers->primaryKey);
        self::assertFalse($customers->tenantScoped);
    }

    #[Test]
    public function schemaFieldsAndFindField(): void
    {
        $fields = $this->db->schema()->fields('customers');
        self::assertCount(2, $fields);
        $id = $this->db->schema()->findField('customers', 'id');
        self::assertNotNull($id);
        self::assertSame('string', $id->type);
        self::assertTrue($id->primary);
        $country = $this->db->schema()->findField('customers', 'country');
        self::assertNotNull($country);
        self::assertSame('iso_country_code', $country->type);
        self::assertTrue($country->required);

        $countryMatches = $this->db->schema()->findField('country');
        self::assertIsArray($countryMatches);
        self::assertCount(1, $countryMatches);
        self::assertSame('customers', $countryMatches[0]->entity);
        self::assertSame([], $this->db->schema()->findField('missing_field'));
    }

    #[Test]
    public function schemaFieldsWithoutEntity(): void
    {
        $fields = $this->db->schema()->fields();
        self::assertGreaterThanOrEqual(2, count($fields));
    }

    #[Test]
    public function schemaDescribeAndRelationsOf(): void
    {
        $customers = $this->db->schema()->describe('customers');

        self::assertNotNull($customers);
        self::assertSame(2, $customers->fields);
        self::assertSame('id', $customers->primaryKey);
        self::assertSame([], $this->db->schema()->relationsOf('customers'));
        self::assertNull($this->db->schema()->describe('missing_entity'));
    }
}
