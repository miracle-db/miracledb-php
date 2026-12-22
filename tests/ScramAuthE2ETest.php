<?php

declare(strict_types=1);

namespace MiracleDB\Tests;

use MiracleDB\ConnectionConfig;
use MiracleDB\MiracleDB;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * ADR-0003 PR 9 : serveur dont l'AuthStore est `scram_finalized`, piloté par
 * scripts/smoke-sdks.sh (MDB_SCRAM_TEST_*). PDO pgsql = libpq.
 */
final class ScramAuthE2ETest extends TestCase
{
    /** @return array{host: string, port: int, user: string, password: string, database: string, cert: string} */
    private static function env(string $prefix): array
    {
        $values = [];
        foreach (['HOST', 'PORT', 'USER', 'PASSWORD', 'DB', 'CERT'] as $key) {
            $value = getenv($prefix . $key);
            if ($value === false || $value === '') {
                self::markTestSkipped($prefix . '* not set');
            }
            $values[$key] = $value;
        }
        return [
            'host' => $values['HOST'],
            'port' => (int) $values['PORT'],
            'user' => $values['USER'],
            'password' => $values['PASSWORD'],
            'database' => $values['DB'],
            'cert' => $values['CERT'],
        ];
    }

    private static function config(array $env, string $password, ?string $channelBinding): ConnectionConfig
    {
        return new ConnectionConfig(
            host: $env['host'],
            port: $env['port'],
            database: $env['database'],
            user: $env['user'],
            password: $password,
            sslMode: 'verify-full',
            sslRootCert: $env['cert'],
            channelBinding: $channelBinding,
            requireAuth: 'scram-sha-256',
        );
    }

    #[Test]
    public function scram_plus_with_required_channel_binding_and_auth_method(): void
    {
        $env = self::env('MDB_SCRAM_TEST_');
        $db = new MiracleDB(self::config($env, $env['password'], 'require'));
        self::assertSame('1', (string) $db->connection->pdo()->query('SELECT 1')->fetchColumn());
    }

    #[Test]
    public function scram_wrong_password_is_28p01(): void
    {
        $env = self::env('MDB_SCRAM_TEST_');
        try {
            (new MiracleDB(self::config($env, 'definitely-wrong', 'require')))->connection->pdo()->query('SELECT 1');
            self::fail('wrong password must fail');
        } catch (\MiracleDB\ConnectionException $error) {
            self::assertStringContainsString('password authentication failed', $error->getMessage());
            self::assertStringNotContainsString('definitely-wrong', $error->getMessage());
        }
    }

    /** Modèle de menaces T5 : un client qui exige SCRAM refuse un serveur legacy. */
    #[Test]
    public function require_auth_scram_refuses_legacy_cleartext_server(): void
    {
        $env = self::env('MDB_TLS_TEST_');
        try {
            (new MiracleDB(self::config($env, $env['password'], null)))->connection->pdo()->query('SELECT 1');
            self::fail('client pinning SCRAM must refuse a cleartext password request');
        } catch (\MiracleDB\ConnectionException $error) {
            self::assertStringContainsString('password', strtolower($error->getMessage()));
        }
    }
}
