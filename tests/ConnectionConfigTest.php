<?php

declare(strict_types=1);

namespace MiracleDB\Tests;

use MiracleDB\ConnectionConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class ConnectionConfigTest extends TestCase
{
    #[Test]
    public function validSettingsKeepTlsModeAndSeparateCredentials(): void
    {
        $config = new ConnectionConfig(
            host: 'db.example.test',
            port: 5433,
            database: 'app',
            user: 'alice',
            password: 'secret;with spaces',
            sslMode: 'verify-full',
            sslRootCert: '/etc/ssl/root.pem',
        );

        self::assertSame(
            'pgsql:host=db.example.test;port=5433;dbname=app;sslmode=verify-full;sslrootcert=/etc/ssl/root.pem',
            $config->toDsn(),
        );
    }

    #[Test]
    #[DataProvider('unsafeDsnSettings')]
    public function rejectsDsnAttributeInjectionBeforeConnection(array $settings): void
    {
        $this->expectException(\InvalidArgumentException::class);

        (new ConnectionConfig(...$settings))->toDsn();
    }

    public static function unsafeDsnSettings(): iterable
    {
        yield 'host override' => [['host' => 'db.example.test;sslmode=disable']];
        yield 'database override' => [['database' => 'app;sslmode=disable']];
        yield 'tls root override' => [[
            'sslMode' => 'verify-full',
            'sslRootCert' => '/etc/ssl/root.pem;sslmode=disable',
        ]];
        yield 'space delimiter' => [['host' => 'db.example.test sslmode=disable']];
        yield 'escaped delimiter' => [['database' => 'app\\']];
        yield 'PDO username detection' => [['database' => 'app_user=guest']];
        yield 'PDO password detection' => [['host' => 'password=guest']];
        yield 'nul delimiter' => [['database' => "app\0sslmode=disable"]];
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function channel_binding_and_require_auth_reach_dsn(): void
    {
        $dsn = (new ConnectionConfig(channelBinding: 'require', requireAuth: 'scram-sha-256'))->toDsn();
        self::assertStringContainsString('channel_binding=require', $dsn);
        self::assertStringContainsString('require_auth=scram-sha-256', $dsn);
        self::assertStringNotContainsString('channel_binding', (new ConnectionConfig())->toDsn());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function channel_binding_and_require_auth_are_validated(): void
    {
        foreach ([['channelBinding' => 'maybe'], ['requireAuth' => 'scram sha']] as $settings) {
            try {
                new ConnectionConfig(...$settings);
                self::fail('invalid value accepted: ' . json_encode($settings));
            } catch (\InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function dumpsNeverShowThePassword(): void
    {
        $config = new ConnectionConfig(password: 's3cret-pw');
        ob_start();
        var_dump($config);
        $dump = (string) ob_get_clean();
        self::assertStringNotContainsString('s3cret-pw', $dump);
        self::assertStringNotContainsString('s3cret-pw', print_r($config, true));
        self::assertStringContainsString('[redacted]', $dump);
    }
}
