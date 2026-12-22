<?php

declare(strict_types=1);

namespace MiracleDB\Tests;

use MiracleDB\Connection;
use MiracleDB\SchemaExplorer;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class SchemaExplorerTest extends TestCase
{
    #[Test]
    public function findFieldKeepsEntityScopedLookup(): void
    {
        $connection = new FakeSchemaConnection([
            'SHOW FIELDS FROM customers' => [
                [
                    'entity' => 'customers',
                    'field' => 'country',
                    'type' => 'iso_country_code',
                    'required' => true,
                    'primary' => false,
                    'unique' => false,
                ],
            ],
        ]);

        $field = (new SchemaExplorer($connection))->findField('customers', 'country');

        self::assertNotNull($field);
        self::assertSame('customers', $field->entity);
        self::assertSame('iso_country_code', $field->type);
        self::assertSame(['SHOW FIELDS FROM customers'], $connection->queries);
    }

    #[Test]
    public function findFieldWithOneArgumentReturnsGlobalMatches(): void
    {
        $connection = new FakeSchemaConnection([
            'SHOW FIELDS' => [
                [
                    'entity' => 'sessions',
                    'field' => 'token',
                    'type' => 'string',
                    'required' => true,
                    'primary' => false,
                    'unique' => true,
                ],
                [
                    'entity' => 'api_keys',
                    'field' => 'token',
                    'type' => 'string',
                    'required' => true,
                    'primary' => false,
                    'unique' => true,
                ],
                [
                    'entity' => 'customers',
                    'field' => 'country',
                    'type' => 'iso_country_code',
                    'required' => true,
                    'primary' => false,
                    'unique' => false,
                ],
            ],
        ]);

        $matches = (new SchemaExplorer($connection))->findField('token');

        self::assertIsArray($matches);
        self::assertCount(2, $matches);
        self::assertSame('sessions', $matches[0]->entity);
        self::assertSame('api_keys', $matches[1]->entity);
        self::assertSame(['SHOW FIELDS'], $connection->queries);
    }

    #[Test]
    public function findFieldsReturnsEmptyListWhenNoFieldMatches(): void
    {
        $connection = new FakeSchemaConnection([
            'SHOW FIELDS' => [
                [
                    'entity' => 'customers',
                    'field' => 'country',
                    'type' => 'iso_country_code',
                    'required' => true,
                    'primary' => false,
                    'unique' => false,
                ],
            ],
        ]);

        $matches = (new SchemaExplorer($connection))->findFields('token');

        self::assertSame([], $matches);
    }

    #[Test]
    public function describeReturnsEntityOrNull(): void
    {
        $connection = new FakeSchemaConnection([
            'SHOW ENTITIES' => [
                [
                    'entity' => 'customers',
                    'fields' => 2,
                    'primary_key' => 'id',
                    'tenant_scoped' => false,
                ],
            ],
        ]);
        $explorer = new SchemaExplorer($connection);

        $customers = $explorer->describe('customers');
        $missing = $explorer->describe('missing');

        self::assertNotNull($customers);
        self::assertSame('id', $customers->primaryKey);
        self::assertNull($missing);
        self::assertSame(['SHOW ENTITIES', 'SHOW ENTITIES'], $connection->queries);
    }

    #[Test]
    public function describeRejectsInvalidEntityNameBeforeQuery(): void
    {
        $connection = new FakeSchemaConnection([]);
        $explorer = new SchemaExplorer($connection);

        $this->expectException(\InvalidArgumentException::class);

        try {
            $explorer->describe('bad-name');
        } finally {
            self::assertSame([], $connection->queries);
        }
    }

    #[Test]
    public function relationsOfValidatesKnownEntityAndReturnsEmptyListUntilRelationsExist(): void
    {
        $connection = new FakeSchemaConnection([
            'SHOW ENTITIES' => [
                [
                    'entity' => 'customers',
                    'fields' => 2,
                    'primary_key' => 'id',
                    'tenant_scoped' => false,
                ],
            ],
        ]);

        $relations = (new SchemaExplorer($connection))->relationsOf('customers');

        self::assertSame([], $relations);
        self::assertSame(['SHOW ENTITIES'], $connection->queries);
    }

    #[Test]
    public function relationsOfRejectsUnknownEntity(): void
    {
        $connection = new FakeSchemaConnection(['SHOW ENTITIES' => []]);
        $explorer = new SchemaExplorer($connection);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('unknown entity missing');

        $explorer->relationsOf('missing');
    }
}

final class FakeSchemaConnection extends Connection
{
    /** @var list<string> */
    public array $queries = [];

    /**
     * @param array<string, array<int, array<string, mixed>>> $rowsBySql
     */
    public function __construct(private readonly array $rowsBySql)
    {
    }

    /**
     * @param array<int|string, mixed> $params
     * @return array<int, array<string, mixed>>
     */
    public function query(string $sql, array $params = []): array
    {
        $this->queries[] = $sql;

        return $this->rowsBySql[$sql] ?? [];
    }
}
