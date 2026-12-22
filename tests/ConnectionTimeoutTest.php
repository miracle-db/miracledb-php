<?php

declare(strict_types=1);

namespace MiracleDB\Tests;

use MiracleDB\Connection;
use MiracleDB\ConnectionConfig;
use MiracleDB\ConnectionException;
use MiracleDB\QueryTimeoutException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * `connectionTimeoutMillis` against a listener that never answers, and
 * `statementTimeoutMillis` cancellation against a scripted native server
 * (`Fixtures/fake_native_server.php`): the answers a real server cannot be
 * made to give on demand (completion after CANCEL, no answer at all).
 */
final class ConnectionTimeoutTest extends TestCase
{
    /** @var resource|null */
    private $fake = null;
    /** @var array<int, resource> */
    private array $fakePipes = [];
    /** @var resource|null */
    private $silent = null;

    protected function tearDown(): void
    {
        if ($this->fake !== null) {
            foreach ($this->fakePipes as $pipe) {
                if (is_resource($pipe)) {
                    fclose($pipe);
                }
            }
            proc_terminate($this->fake, 9);
            proc_close($this->fake);
            $this->fake = null;
        }
        if (is_resource($this->silent)) {
            fclose($this->silent);
        }
    }

    /** A port whose listener accepts TCP (kernel backlog) but never answers. */
    private function silentPort(): int
    {
        $this->silent = stream_socket_server('tcp://127.0.0.1:0');
        return (int) substr((string) strrchr(stream_socket_get_name($this->silent, false), ':'), 1);
    }

    private function fakePort(): int
    {
        $this->fake = proc_open(
            [PHP_BINARY, __DIR__ . '/Fixtures/fake_native_server.php'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $this->fakePipes,
        );
        $line = fgets($this->fakePipes[1]);
        if ($line === false || !ctype_digit(trim($line))) {
            throw new \RuntimeException('fake native server did not start: ' . stream_get_contents($this->fakePipes[2]));
        }
        return (int) trim($line);
    }

    private function fakeConnection(int $statementTimeoutMillis = 200): Connection
    {
        return new Connection(new ConnectionConfig(
            port: $this->fakePort(),
            sslMode: 'disable',
            protocol: 'native',
            statementTimeoutMillis: $statementTimeoutMillis,
        ));
    }

    #[Test]
    public function nativeConnectTimeoutCoversTheWholeHandshake(): void
    {
        $port = $this->silentPort();
        // `prefer` tries TLS then clear text: both share the one deadline.
        foreach (['disable', 'prefer'] as $sslMode) {
            $started = microtime(true);
            try {
                new Connection(new ConnectionConfig(
                    port: $port,
                    password: 'pw-never-shown',
                    sslMode: $sslMode,
                    protocol: 'native',
                    connectionTimeoutMillis: 300,
                ));
                self::fail('connected to a silent server');
            } catch (ConnectionException $e) {
                $elapsed = microtime(true) - $started;
                self::assertSame(
                    "failed to connect to MiracleDB at 127.0.0.1:{$port}: connection timeout after 300 ms",
                    $e->getMessage(),
                    $sslMode,
                );
                self::assertStringNotContainsString('pw-never-shown', (string) $e);
                self::assertGreaterThanOrEqual(0.28, $elapsed, $sslMode);
                self::assertLessThan(1.5, $elapsed, $sslMode);
            }
        }
    }

    #[Test]
    public function postgresConnectTimeoutUsesLibpqSeconds(): void
    {
        $port = $this->silentPort();
        $started = microtime(true);
        try {
            new Connection(new ConnectionConfig(
                port: $port,
                password: 'pw-never-shown',
                sslMode: 'disable',
                connectionTimeoutMillis: 1000,
            ));
            self::fail('connected to a silent server');
        } catch (ConnectionException $e) {
            $elapsed = microtime(true) - $started;
            self::assertSame(
                "failed to connect to MiracleDB at 127.0.0.1:{$port}: connection timeout after 1000 ms",
                $e->getMessage(),
            );
            self::assertStringNotContainsString('pw-never-shown', (string) $e);
            // libpq rounds up to 2 s but counts whole clock seconds: the wait is
            // 1 to 2 s, less the few milliseconds its coarse clock lags behind.
            self::assertGreaterThanOrEqual(0.95, $elapsed);
            self::assertLessThan(5.0, $elapsed);
        }
    }

    #[Test]
    public function timeoutReportsTheServersCancellation(): void
    {
        $connection = $this->fakeConnection();
        $started = microtime(true);
        try {
            $connection->query('stall-then-cancelled');
            self::fail('no timeout');
        } catch (QueryTimeoutException $e) {
            self::assertSame('57014', $e->sqlState);
            self::assertFalse($e->connectionClosed);
            self::assertSame('stall-then-cancelled', $e->sql);
            self::assertStringContainsString('statement timeout after 200 ms; cancelled on the server', $e->getMessage());
            self::assertLessThan(2.0, microtime(true) - $started);
        }
        // The answer was drained: the connection serves the next statement.
        self::assertSame([['x' => 1]], $connection->query('SELECT 1'));
    }

    #[Test]
    public function timeoutWithoutCancellationHasNoSqlstate(): void
    {
        $connection = $this->fakeConnection();
        try {
            $connection->execute('stall-then-complete');
            self::fail('no timeout');
        } catch (QueryTimeoutException $e) {
            // Completed meanwhile: no 57014, nothing says it was rolled back.
            self::assertNull($e->sqlState);
            self::assertFalse($e->connectionClosed);
            self::assertStringContainsString('completed on the server meanwhile', $e->getMessage());
        }
        self::assertSame([['x' => 1]], $connection->query('SELECT 1'));
    }

    #[Test]
    public function timeoutClosesTheConnectionWhenTheServerHangsUp(): void
    {
        $connection = $this->fakeConnection();
        try {
            $connection->query('stall-then-close');
            self::fail('no timeout');
        } catch (QueryTimeoutException $e) {
            self::assertNull($e->sqlState);
            self::assertTrue($e->connectionClosed);
        }
        $this->expectException(ConnectionException::class);
        $connection->query('SELECT 1');
    }

    #[Test]
    public function timeoutClosesTheConnectionWhenTheCancelledStatementNeverEnds(): void
    {
        $connection = $this->fakeConnection();
        $started = microtime(true);
        try {
            $connection->query('stall-forever');
            self::fail('no timeout');
        } catch (QueryTimeoutException $e) {
            self::assertNull($e->sqlState);
            self::assertTrue($e->connectionClosed);
            self::assertStringContainsString('did not finish, the connection is closed', $e->getMessage());
            // 200 ms, then up to 10 s for the cancelled statement's answer.
            self::assertGreaterThanOrEqual(10.0, microtime(true) - $started);
        }
        $this->expectException(ConnectionException::class);
        $connection->query('SELECT 1');
    }

    #[Test]
    public function fastStatementsAreUnaffectedByTheTimeout(): void
    {
        $connection = $this->fakeConnection(5_000);
        for ($i = 0; $i < 3; $i++) {
            self::assertSame([['x' => 1]], $connection->query('SELECT 1'));
        }
    }
}
