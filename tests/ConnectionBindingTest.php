<?php

declare(strict_types=1);

namespace MiracleDB\Tests;

use MiracleDB\Connection;
use MiracleDB\ConnectionConfig;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class ConnectionBindingTest extends TestCase
{
    #[Test]
    public function listAndOneBasedPositionalBindingsKeepTheirValues(): void
    {
        $bindings = [];
        $connection = $this->recordingConnection($bindings);

        $connection->query('SELECT ?, ?', ['first', 'second']);
        self::assertSame([[1, 'first', PDO::PARAM_STR], [2, 'second', PDO::PARAM_STR]], $bindings);

        $bindings = [];
        $connection->query('SELECT ?, ?', [2 => 'second', 1 => 'first']);
        self::assertSame([[2, 'second', PDO::PARAM_STR], [1, 'first', PDO::PARAM_STR]], $bindings);
    }

    #[Test]
    public function namedBindingsAcceptBareAndColonPrefixedKeys(): void
    {
        $bindings = [];
        $connection = $this->recordingConnection($bindings);

        $connection->query('SELECT :id', ['id' => 'first']);
        self::assertSame([[':id', 'first', PDO::PARAM_STR]], $bindings);

        $bindings = [];
        $connection->query('SELECT :id', [':id' => 'second']);
        self::assertSame([[':id', 'second', PDO::PARAM_STR]], $bindings);
    }

    #[Test]
    #[DataProvider('invalidBindings')]
    public function invalidBindingsFailBeforePdoPrepare(array $params): void
    {
        $pdo = $this->createMock(PDO::class);
        $pdo->expects(self::never())->method('prepare');
        $connection = new Connection(new ConnectionConfig(), $pdo);

        foreach (['query', 'execute'] as $method) {
            try {
                $connection->$method('SELECT ?', $params);
                self::fail("{$method} accepted invalid bindings");
            } catch (\InvalidArgumentException) {
                // Validation précède toute préparation et tout effet PDO.
            }
        }
    }

    public static function invalidBindings(): iterable
    {
        yield 'zero collides with one' => [[1 => 'first', 0 => 'second']];
        yield 'zero in sparse array' => [[0 => 'first', 2 => 'second']];
        yield 'negative position' => [[-1 => 'first']];
        yield 'duplicate named key' => [['id' => 'first', ':id' => 'second']];
        yield 'mixed binding styles' => [[1 => 'first', 'id' => 'second']];
        yield 'empty named key' => [['' => 'value']];
        yield 'colon only named key' => [[':' => 'value']];
        yield 'whitespace named key' => [['two words' => 'value']];
        yield 'nul named key' => [["id\0bad" => 'value']];
    }

    private function recordingConnection(array &$bindings): Connection
    {
        $statement = $this->createMock(\PDOStatement::class);
        $statement->method('bindValue')->willReturnCallback(
            static function (int|string $position, mixed $value, int $type) use (&$bindings): bool {
                $bindings[] = [$position, $value, $type];
                return true;
            },
        );
        $statement->method('execute')->willReturn(true);
        $statement->method('fetchAll')->willReturn([]);
        $pdo = $this->createMock(PDO::class);
        $pdo->method('prepare')->willReturn($statement);
        return new Connection(new ConnectionConfig(), $pdo);
    }
}
