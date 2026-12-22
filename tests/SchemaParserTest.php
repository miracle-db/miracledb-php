<?php

declare(strict_types=1);

namespace MiracleDB\Tests;

use MiracleDB\SchemaParser;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class SchemaParserTest extends TestCase
{
    #[Test]
    public function parseEntitiesMapsRows(): void
    {
        $got = SchemaParser::parseEntities([
            [
                'entity' => 'customers',
                'fields' => 3,
                'primary_key' => 'id',
                'tenant_scoped' => false,
            ],
            [
                'entity' => 'orders',
                'fields' => 2,
                'primary_key' => 'oid',
                'tenant_scoped' => true,
            ],
        ]);

        self::assertCount(2, $got);
        self::assertSame('customers', $got[0]->entity);
        self::assertSame(3, $got[0]->fields);
        self::assertSame('id', $got[0]->primaryKey);
        self::assertFalse($got[0]->tenantScoped);
        self::assertTrue($got[1]->tenantScoped);
    }

    #[Test]
    public function parseEntitiesAcceptsStringIntegers(): void
    {
        $got = SchemaParser::parseEntities([
            [
                'entity' => 'x',
                'fields' => '7',
                'primary_key' => 'id',
                'tenant_scoped' => 't',
            ],
        ]);

        self::assertSame(7, $got[0]->fields);
        self::assertTrue($got[0]->tenantScoped);
    }

    #[Test]
    public function parseFieldsMapsRows(): void
    {
        $got = SchemaParser::parseFields([
            [
                'entity' => 'customers',
                'field' => 'id',
                'type' => 'string',
                'required' => true,
                'primary' => true,
                'unique' => false,
            ],
            [
                'entity' => 'customers',
                'field' => 'email',
                'type' => 'email_address',
                'required' => 't',
                'primary' => 'f',
                'unique' => true,
            ],
        ]);

        self::assertSame('email_address', $got[1]->type);
        self::assertTrue($got[0]->primary);
        self::assertTrue($got[1]->unique);
        self::assertTrue($got[1]->required);
    }

    #[Test]
    public function parseEntitiesToleratesMissingKeys(): void
    {
        $got = SchemaParser::parseEntities([['entity' => 'x']]);
        self::assertSame('x', $got[0]->entity);
        self::assertSame(0, $got[0]->fields);
        self::assertSame('', $got[0]->primaryKey);
        self::assertFalse($got[0]->tenantScoped);
    }

    #[Test]
    public function validateEntityNameRejectsInvalid(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        SchemaParser::validateEntityName('bad-name');
    }
}
