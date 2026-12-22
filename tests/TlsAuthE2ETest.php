<?php

declare(strict_types=1);

namespace MiracleDB\Tests;

use MiracleDB\ConnectionConfig;
use MiracleDB\MiracleDB;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class TlsAuthE2ETest extends TestCase
{
    #[Test]
    public function connects_and_queries_with_tls_plus_password_auth(): void
    {
        $host = getenv('MDB_TLS_TEST_HOST') ?: null;
        $port = getenv('MDB_TLS_TEST_PORT') ?: null;
        $user = getenv('MDB_TLS_TEST_USER') ?: null;
        $password = getenv('MDB_TLS_TEST_PASSWORD') ?: null;
        $database = getenv('MDB_TLS_TEST_DB') ?: null;
        if ($host === null || $port === null || $user === null || $password === null || $database === null) {
            self::markTestSkipped('MDB_TLS_TEST_* not set');
        }

        $db = new MiracleDB(new ConnectionConfig(
            host: $host,
            port: (int) $port,
            database: $database,
            user: $user,
            password: $password,
            sslMode: 'require',
        ));
        $id = 'mdb-php-tls-' . getmypid();

        try {
            $db->entity('customers')->where('id', $id)->delete();
            $db->entity('customers')->insert([
                'id' => $id,
                'country' => 'FR',
                'age' => 42,
            ]);
            $row = $db->entity('customers')->find($id);
            self::assertNotNull($row);
            self::assertSame('FR', $row['country']);
        } finally {
            $db->entity('customers')->where('id', $id)->delete();
        }
    }
}
