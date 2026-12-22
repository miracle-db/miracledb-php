<?php

declare(strict_types=1);

namespace MiracleDB\Tests;

use MiracleDB\Connection;
use MiracleDB\ConnectionConfig;
use MiracleDB\MiracleDB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Connection URLs and the timeout options of `ConnectionConfig`, no server.
 */
final class ConnectionUrlTest extends TestCase
{
    #[Test]
    public function parsesEveryPartAndPercentDecodes(): void
    {
        $config = ConnectionConfig::fromUrl(
            'miracledb://al%40ice:p%40ss%3Aw%2Fo%23rd@db.example.test:7000/my%20app'
            . '?sslmode=verify-full&sslrootcert=%2Fetc%2Fca.pem&channel_binding=require'
            . '&require_auth=scram-sha-256&protocol=native&connectionTimeoutMillis=2500'
            . '&statementTimeoutMillis=1500&serverStatementTimeoutMillis=30000',
        );

        self::assertSame('al@ice', $config->user);
        self::assertSame('p@ss:w/o#rd', $config->password);
        self::assertSame('db.example.test', $config->host);
        self::assertSame(7000, $config->port);
        self::assertSame('my app', $config->database);
        self::assertSame('verify-full', $config->sslMode);
        self::assertSame('/etc/ca.pem', $config->sslRootCert);
        self::assertSame('require', $config->channelBinding);
        self::assertSame('scram-sha-256', $config->requireAuth);
        self::assertSame('native', $config->protocol);
        self::assertSame(2500, $config->connectionTimeoutMillis);
        self::assertSame(1500, $config->statementTimeoutMillis);
        self::assertSame(30000, $config->serverStatementTimeoutMillis);
    }

    #[Test]
    public function acceptsTheNodeSchemesAndKeepsConstructorDefaults(): void
    {
        foreach (['miracledb', 'postgres', 'postgresql', 'PostgreSQL'] as $scheme) {
            $config = ConnectionConfig::fromUrl("{$scheme}://");
            $defaults = new ConnectionConfig();
            self::assertSame($defaults->host, $config->host, $scheme);
            self::assertSame(5432, $config->port, $scheme);
            self::assertSame($defaults->database, $config->database, $scheme);
            self::assertSame($defaults->user, $config->user, $scheme);
            self::assertNull($config->password, $scheme);
            self::assertSame('postgres', $config->protocol, $scheme);
            self::assertSame(ConnectionConfig::DEFAULT_CONNECTION_TIMEOUT_MILLIS, $config->connectionTimeoutMillis);
        }
        // The scheme never picks the protocol; the native default port follows `protocol`.
        self::assertSame(7777, ConnectionConfig::fromUrl('miracledb://h?protocol=native')->port);
        self::assertSame(5432, ConnectionConfig::fromUrl('miracledb://h')->port);
    }

    #[Test]
    public function readsIpv6HostsUserWithoutPasswordAndEmptyPassword(): void
    {
        $v6 = ConnectionConfig::fromUrl('postgres://bob@[::1]:5433/app');
        self::assertSame('::1', $v6->host);
        self::assertSame(5433, $v6->port);
        self::assertSame('bob', $v6->user);
        self::assertNull($v6->password);
        self::assertSame('::1', ConnectionConfig::fromUrl('postgres://[::1]/app')->host);
        self::assertSame('', ConnectionConfig::fromUrl('postgres://bob:@h/app')->password);
        // The last @ ends the user information.
        self::assertSame('a@b', ConnectionConfig::fromUrl('postgres://u:a@b@h/app')->password);
        // `+` stays literal outside the query, is a space inside it (as URLSearchParams).
        self::assertSame('a+b', ConnectionConfig::fromUrl('postgres://u:a+b@h/app')->password);
        self::assertSame('a b', ConnectionConfig::fromUrl('postgres://h/app?password=a+b')->password);
    }

    #[Test]
    public function queryOptionsOverrideTheUrlParts(): void
    {
        $config = ConnectionConfig::fromUrl(
            'postgres://u:p@h:1/d?user=v&password=q%26r&host=other&port=2&database=e',
        );
        self::assertSame(['v', 'q&r', 'other', 2, 'e'],
            [$config->user, $config->password, $config->host, $config->port, $config->database]);
    }

    /** @return iterable<string, array{string, string}> */
    public static function invalidUrls(): iterable
    {
        yield 'no scheme' => ['secret@db/app', 'must start with'];
        yield 'other scheme' => ['mysql://u:secret@db/app', 'unsupported connection URL scheme'];
        yield 'fragment' => ['postgres://u:sec#ret@db/app', 'fragment'];
        yield 'space' => ['postgres://u:sec ret@db/app', 'spaces'];
        yield 'bad percent' => ['postgres://u:secret%zz@db/app', 'password has an invalid percent-encoding'];
        yield 'bad port' => ['postgres://u:secret@db:port/app', 'port must be'];
        yield 'port range' => ['postgres://u:secret@db:70000/app', 'port must be an integer between 1 and 65535'];
        yield 'nested path' => ['postgres://u:secret@db/app/x', 'single database name'];
        yield 'unknown option' => ['postgres://u:secret@db/app?sslcert=x', 'unknown connection URL option `sslcert`'];
        yield 'repeated option' => ['postgres://u:secret@db/app?sslmode=require&sslmode=disable', 'given twice'];
        yield 'option without value' => ['postgres://u:secret@db/app?sslmode', 'without a value'];
        yield 'bad integer' => ['postgres://u:secret@db/app?connectionTimeoutMillis=-1', 'non-negative integer'];
        yield 'too large' => ['postgres://u:secret@db/app?statementTimeoutMillis=2147483648', 'non-negative integer'];
        yield 'bad protocol' => ['postgres://u:secret@db/app?protocol=http', 'protocol must be'];
        yield 'local timeout over pgwire' => ['postgres://u:secret@db/app?statementTimeoutMillis=5', 'needs protocol native'];
        yield 'unterminated ipv6' => ['postgres://u:secret@[::1/app', 'unterminated'];
        yield 'invalid ipv6' => ['postgres://u:secret@[nothex]/app', 'invalid [IPv6] host'];
    }

    #[Test]
    #[DataProvider('invalidUrls')]
    public function refusesInvalidUrlsWithoutShowingTheirValues(string $url, string $expected): void
    {
        try {
            ConnectionConfig::fromUrl($url);
            self::fail('accepted an invalid URL');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString($expected, $e->getMessage());
            self::assertStringNotContainsString('secret', $e->getMessage());
            self::assertStringNotContainsString('sec ret', $e->getMessage());
            self::assertStringNotContainsString('sec#ret', $e->getMessage());
        }
    }

    #[Test]
    public function connectionAndMiracleDbAcceptAUrlAndFailWithoutLeakingThePassword(): void
    {
        // Nothing listens on port 1: the connection fails fast, by URL.
        foreach ([
            static fn () => new Connection('postgres://miracle:hunter2-secret@127.0.0.1:1/app?sslmode=disable'),
            static fn () => new MiracleDB('miracledb://miracle:hunter2-secret@127.0.0.1:1/app?protocol=native&sslmode=disable'),
        ] as $connect) {
            try {
                $connect();
                self::fail('connected to a closed port');
            } catch (\MiracleDB\ConnectionException $e) {
                self::assertStringContainsString('127.0.0.1:1', $e->getMessage());
                self::assertStringNotContainsString('hunter2', $e->getMessage());
                self::assertStringNotContainsString('hunter2', (string) $e);
            }
        }
    }

    #[Test]
    public function timeoutOptionsAreValidatedLikeNode(): void
    {
        self::assertSame(10_000, (new ConnectionConfig())->connectionTimeoutMillis);
        self::assertSame(0, (new ConnectionConfig())->statementTimeoutMillis);
        self::assertSame(0, (new ConnectionConfig())->serverStatementTimeoutMillis);
        self::assertSame(0, (new ConnectionConfig(connectionTimeoutMillis: 0))->connectionTimeoutMillis);
        self::assertSame(
            ConnectionConfig::MAX_MILLIS,
            (new ConnectionConfig(protocol: 'native', statementTimeoutMillis: ConnectionConfig::MAX_MILLIS))
                ->statementTimeoutMillis,
        );
        foreach ([
            ['connectionTimeoutMillis' => -1],
            ['connectionTimeoutMillis' => ConnectionConfig::MAX_MILLIS + 1],
            ['serverStatementTimeoutMillis' => -1],
            ['protocol' => 'native', 'statementTimeoutMillis' => -5],
            ['port' => 0],
        ] as $settings) {
            try {
                new ConnectionConfig(...$settings);
                self::fail('accepted ' . json_encode($settings));
            } catch (\InvalidArgumentException $e) {
                self::assertMatchesRegularExpression('/must be an integer between/', $e->getMessage());
            }
        }
        $this->expectExceptionMessage('statementTimeoutMillis needs protocol native');
        new ConnectionConfig(statementTimeoutMillis: 1000);
    }

    #[Test]
    public function aMalformedPasswordNeverReachesTheStackTrace(): void
    {
        // Traces keep arguments unless this is on (php.ini-production).
        $previous = ini_set('zend.exception_ignore_args', '0');
        try {
            ConnectionConfig::fromUrl('miracledb://u:S3cretPw%zz@h/db');
            self::fail('a bad percent-encoding must be refused');
        } catch (\InvalidArgumentException $error) {
            self::assertStringNotContainsString('S3cretPw', $error->getMessage());
            self::assertStringNotContainsString('S3cretPw', $error->getTraceAsString());
        } finally {
            if ($previous !== false) {
                ini_set('zend.exception_ignore_args', $previous);
            }
        }
    }
}
