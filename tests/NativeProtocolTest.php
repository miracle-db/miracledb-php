<?php

declare(strict_types=1);

namespace MiracleDB\Tests;

use MiracleDB\Connection;
use MiracleDB\ConnectionConfig;
use MiracleDB\ConnectionException;
use MiracleDB\MiracleDB;
use MiracleDB\Native\Bytes;
use MiracleDB\Native\Cbor;
use MiracleDB\Native\CborException;
use MiracleDB\Native\Scram;
use MiracleDB\Native\ScramException;
use MiracleDB\Native\Sql;
use MiracleDB\Native\Values;
use MiracleDB\QueryException;
use PHPUnit\Framework\TestCase;

/**
 * Native protocol: codec, SCRAM and placeholders without a server, then
 * parity against the real binary (MDB_SERVER_BIN): the same statements
 * through `protocol: 'postgres'` (PDO pgsql) and `'native'` return the same
 * rows (same PHP values and types), counts and SQLSTATE codes.
 */
final class NativeProtocolTest extends TestCase
{
    private const SCHEMA = <<<'YAML'
version: 1
entities:
  typed:
    fields:
      id: { type: string, primary: true, required: true }
      i64: { type: int64 }
      i32: { type: int64, sql_type: integer }
      i16: { type: int64, sql_type: smallint }
      f64: { type: float64 }
      flag: { type: bool }
      blob: { type: bytes }
      doc: { type: json }
      at: { type: timestamp }
      day: { type: date }
      tags: { type: text_array }
      uid: { type: uuid }
      amount: { type: decimal }
      country: { type: iso_country_code }
      span: { type: interval }

YAML;

    /** @var resource|null */
    private static $server = null;
    private static string $dir = '';
    private static int $pgPort = 0;
    private static int $nativePort = 0;

    // ------------------------------------------------------------ no server

    public function testCborMatchesRfc8949Examples(): void
    {
        $cases = [
            [0, '00'], [23, '17'], [24, '1818'], [1000, '1903e8'], [-1, '20'], [-1000, '3903e7'],
            [PHP_INT_MAX, '1b7fffffffffffffff'], [PHP_INT_MIN, '3b7fffffffffffffff'],
            [1.5, 'fb3ff8000000000000'], [false, 'f4'], [true, 'f5'], [null, 'f6'], ['', '60'],
            ['IETF', '6449455446'], ["\u{fc}", '62c3bc'], [new Bytes("\x01\x02\x03\x04"), '4401020304'],
            [[1, [2, 3]], '8201820203'], [['a' => 1], 'a1616101'], [(object) [], 'a0'],
        ];
        foreach ($cases as [$value, $hex]) {
            self::assertSame($hex, bin2hex(Cbor::encode($value)));
        }
        self::assertSame([1, 'a'], Cbor::decode(Cbor::encode([1, 'a'])));
        self::assertSame(1.0, Cbor::decode(hex2bin('f93c00')));
        foreach (['5f42010243030405ff', '9f01ff', '1903', '0000', '9affffffff', 'a10101', '1bffffffffffffffff'] as $bad) {
            try {
                Cbor::decode(hex2bin($bad));
                self::fail("accepted {$bad}");
            } catch (CborException) {
                self::assertTrue(true);
            }
        }
        $this->expectException(CborException::class);
        Cbor::decode(str_repeat("\x81", Cbor::MAX_DEPTH + 2) . "\x00");
    }

    public function testCborCountsItemsOnce(): void
    {
        $rows = array_fill(0, 120000, [true]);
        self::assertCount(120000, Cbor::decode(Cbor::encode(['rows' => $rows]))['rows']);
    }

    public function testScramMatchesRfc7677AndRefusesHostileServers(): void
    {
        $scram = new Scram(Scram::PLAIN, 'pencil', null, false, 'rOprNGfwEbeRWgbNEkqO', 'user');
        try {
            $scram->verify('v=');
            self::fail('server-final before the proof accepted');
        } catch (ScramException) {
        }
        self::assertSame(
            'c=biws,r=rOprNGfwEbeRWgbNEkqO%hvYDpWUa2RaTCAfuxFIlj)hNlF$k0,p=dHzbZapWIk4jUhN+Ute9ytag9zjfMHgsqmmiz7AndVQ=',
            $scram->final('r=rOprNGfwEbeRWgbNEkqO%hvYDpWUa2RaTCAfuxFIlj)hNlF$k0,s=W22ZaJ0SNY7soEsUEjb6gQ==,i=4096'),
        );
        $scram->verify('v=6rriTRBi23WpRR/wtup+mMhUZUn/dB5nLTJRsjl95G4=');
        $other = new Scram(Scram::PLAIN, 'pw', null, false, 'abc');
        foreach (['r=other,s=AAAA,i=4096', 'r=abc,s=AAAA,i=4096', 'r=abcx,s=AAAA,i=10000000',
            'r=abcx,s=AAAA,i=1024', 'm=ext,r=abcx,s=AAAA,i=4096'] as $hostile) {
            try {
                $other->final($hostile);
                self::fail("accepted {$hostile}");
            } catch (ScramException) {
            }
        }
        self::assertSame(Scram::PLUS, Scram::choose([Scram::PLUS, Scram::PLAIN], "\x01", 'prefer'));
        self::assertSame(Scram::PLAIN, Scram::choose([Scram::PLUS, Scram::PLAIN], "\x01", 'disable'));
        self::assertStringStartsWith('y,,', (new Scram(Scram::PLAIN, 'pw', null, true))->first());
        self::assertStringStartsWith('n,,', (new Scram(Scram::PLAIN, 'pw', null, false))->first());
        self::assertSame('IX', Scram::saslPrep("I\u{ad}X"));
        self::assertSame('XII', Scram::saslPrep("\u{216b}"));
        // Refused by SASLprep (unassigned in Unicode 3.2): used as is, like the server.
        self::assertSame("\u{216b}\u{1F600}", Scram::saslPrep("\u{216b}\u{1F600}"));
    }

    public function testPlaceholdersAndValues(): void
    {
        self::assertSame(['SELECT $1, $2', [], 2], Sql::rewrite('SELECT ?, ?'));
        self::assertSame(['SELECT $1, $2, $1', ['a', 'b'], 0], Sql::rewrite('SELECT :a, :b, :a'));
        self::assertSame(["SELECT '?', E'\\'?', \"?\", x::text, \$q\$?\$q\$, \$1 -- ?\n/* ? */", [], 1],
            Sql::rewrite("SELECT '?', E'\\'?', \"?\", x::text, \$q\$?\$q\$, ? -- ?\n/* ? */"));
        self::assertSame(['SELECT d ? $1', [], 1], Sql::rewrite('SELECT d ?? ?'));
        self::assertSame('1970-01-01 00:00:00.5+00', Values::decode('timestamp', 500000));
        self::assertSame('1969-12-31 23:59:59.999999+00', Values::decode('timestamp', -1));
        self::assertSame('0001-12-31 BC', Values::decode('date', -719163));
        self::assertSame('{x,"y z","","NULL",NULL}', Values::decode('text_array', ['x', 'y z', '', 'NULL', null]));
        self::assertSame(9007199254740993, Values::decode('int64', 9007199254740993));
        self::assertSame(-0.0, Values::decode('float64', -0.0));
    }

    public function testConfigDefaultsTheNativePort(): void
    {
        self::assertSame(7777, (new ConnectionConfig(protocol: 'native'))->port);
        self::assertSame(5432, (new ConnectionConfig())->port);
        self::assertSame(9, (new ConnectionConfig(port: 9, protocol: 'native'))->port);
        $this->expectException(ConnectionException::class);
        new Connection(new ConnectionConfig(host: '10.255.255.1', sslMode: 'disable', protocol: 'native'));
    }

    // ------------------------------------------------------------ real server

    public static function setUpBeforeClass(): void
    {
        $bin = getenv('MDB_SERVER_BIN');
        if ($bin === false || $bin === '') {
            if (getenv('MDB_REQUIRE_E2E') === '1') {
                throw new \RuntimeException('MDB_SERVER_BIN is required (MDB_REQUIRE_E2E=1)');
            }
            return;
        }
        self::$dir = sys_get_temp_dir() . '/mdb-php-native-' . bin2hex(random_bytes(4));
        mkdir(self::$dir);
        file_put_contents(self::$dir . '/schema.yaml', self::SCHEMA);
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        self::$nativePort = (int) substr(strrchr(stream_socket_get_name($probe, false), ':'), 1);
        fclose($probe);
        $command = [$bin, 'serve', '--host', '127.0.0.1', '--port', '0', '--native-port', (string) self::$nativePort,
            '--data', self::$dir . '/data/wal.log', '--schema', self::$dir . '/schema.yaml', '--calibration', 'report'];
        // A fatal error skips tearDownAfterClass: stop the server anyway.
        register_shutdown_function(static function (): void {
            if (is_resource(self::$server)) {
                proc_terminate(self::$server);
            }
        });
        self::$server = proc_open($command, [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['pipe', 'w']], $pipes);
        $native = false;
        $deadline = microtime(true) + 30;
        while (microtime(true) < $deadline && (self::$pgPort === 0 || !$native)) {
            $line = fgets($pipes[2]);
            if ($line === false) {
                break;
            }
            if (!str_contains($line, 'listening on')) {
                continue;
            }
            if (str_contains($line, 'native protocol')) {
                $native = true;
            } elseif (preg_match('/listening on \S*:(\d+)/', $line, $m) === 1) {
                self::$pgPort = (int) $m[1];
            }
        }
        stream_set_blocking($pipes[2], false);
        if (self::$pgPort === 0 || !$native) {
            throw new \RuntimeException('server did not start');
        }
        $pg = self::connection('postgres');
        $pg->execute(
            "INSERT INTO typed (id,i64,i32,i16,f64,flag,blob,doc,at,day,tags,uid,amount,country,span) VALUES "
            . "('full', 9007199254740993, 2147483647, -32768, 1.5, true, ?, '{\"a\": [1, 2]}', "
            . "'2026-10-26T12:34:56.789123Z', '2026-10-26', ARRAY['x', 'y z,\"q\"', '', 'NULL'], "
            . "'6f1d2a3b-4c5d-4e6f-8a9b-0c1d2e3f4a5b', 12345.678, 'CI', '1 year 2 mons 3 days 04:05:06.5')",
            [self::lob("\xde\xad\x00\"")],
        );
        $pg->execute("INSERT INTO typed (id) VALUES ('empty')");
        $pg->execute("INSERT INTO typed (id, f64, at, day) VALUES ('old', -0.25, '1960-02-29T23:59:59.000001Z', '0001-01-01')");
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$server !== null) {
            proc_terminate(self::$server);
            proc_close(self::$server);
        }
    }

    /** @return resource */
    private static function lob(string $bytes)
    {
        $stream = fopen('php://memory', 'r+b');
        fwrite($stream, $bytes);
        rewind($stream);
        return $stream;
    }

    private static function connection(string $protocol): Connection
    {
        return new Connection(new ConnectionConfig(
            host: '127.0.0.1',
            port: $protocol === 'native' ? self::$nativePort : self::$pgPort,
            database: 'app',
            user: 'miracle',
            sslMode: $protocol === 'native' ? 'disable' : 'disable',
            protocol: $protocol,
        ));
    }

    private function requireServer(): void
    {
        if (self::$server === null) {
            self::markTestSkipped('MDB_SERVER_BIN not set');
        }
    }

    /** @param array<int|string, mixed> $params */
    private static function observe(string $protocol, string $sql, array $params = []): mixed
    {
        try {
            $rows = self::connection($protocol)->query($sql, $params);
        } catch (QueryException $e) {
            return 'error ' . $e->sqlState;
        }
        return array_map(static fn (array $row): array => array_map(
            static fn (mixed $v): mixed => is_resource($v) ? 'stream:' . bin2hex((string) stream_get_contents($v)) : $v,
            $row,
        ), $rows);
    }

    /** @param array<int|string, mixed> $params */
    private static function assertParity(string $sql, array $params = []): void
    {
        $postgres = self::observe('postgres', $sql, $params);
        $native = self::observe('native', $sql, $params);
        // Before PHP 8.4, PDO returns float4/float8 as text; the native
        // protocol returns a float on every version. Only that differs.
        if (PHP_VERSION_ID < 80400 && is_array($postgres) && is_array($native)) {
            foreach ($postgres as $index => $row) {
                foreach ($row as $column => $value) {
                    if (is_string($value) && is_numeric($value) && is_float($native[$index][$column] ?? null)) {
                        $postgres[$index][$column] = (float) $value;
                    }
                }
            }
        }
        self::assertSame($postgres, $native, $sql);
    }

    public function testStoredTypesExpressionsParametersAndErrorsMatch(): void
    {
        $this->requireServer();
        self::assertParity('SELECT * FROM typed ORDER BY id');
        foreach (['full', 'empty', 'old'] as $id) {
            self::assertParity('SELECT * FROM typed WHERE id = ?', [$id]);
            self::assertParity('SELECT * FROM typed WHERE id = :id', ['id' => $id]);
        }
        self::assertParity('SELECT 1 AS one, 2.5 AS two, true AS t, NULL AS n');
        self::assertParity('SELECT count(*) AS n, sum(i64) AS s FROM typed');
        self::assertParity('SELECT id FROM typed WHERE i64 = ?', [9007199254740993]);
        self::assertParity('SELECT id FROM typed WHERE f64 = ?', [1.5]);
        self::assertParity('SELECT id FROM typed WHERE flag = ?', [true]);
        self::assertParity('SELECT id FROM typed WHERE amount = ?', ['12345.678']);
        self::assertParity('SELECT id FROM typed WHERE at < ? ORDER BY id', ['2000-01-01T00:00:00Z']);
        self::assertParity('SELECT id FROM typed WHERE i64 = ?', ['not a number']);
        self::assertParity('SELECT * FROM missing_entity');
        self::assertParity('SELEC 1');
    }

    public function testWritesTransactionsAndBuilder(): void
    {
        $this->requireServer();
        foreach (['postgres', 'native'] as $protocol) {
            $db = self::connection($protocol);
            $key = "w-{$protocol}";
            self::assertSame(1, $db->execute('INSERT INTO typed (id, i64) VALUES (?, ?)', [$key, 1]));
            self::assertSame(1, $db->execute('UPDATE typed SET i64 = 2 WHERE id = ?', [$key]));
            $mdb = new MiracleDB($db);
            try {
                $mdb->transaction(static function (MiracleDB $tx) use ($key): void {
                    $tx->entity('typed')->where('id', $key)->update(['i64' => 3]);
                    throw new \RuntimeException('abort');
                });
            } catch (\RuntimeException) {
            }
            self::assertSame([['i64' => 2]], $db->query('SELECT i64 FROM typed WHERE id = ?', [$key]));
            $mdb->transaction(static fn (MiracleDB $tx) => $tx->entity('typed')->where('id', $key)->update(['i64' => 4]));
            self::assertSame([['i64' => 4]], $db->query('SELECT i64 FROM typed WHERE id = ?', [$key]));
            self::assertSame(1, $db->execute('DELETE FROM typed WHERE id = ?', [$key]));
        }
    }

    public function testReviewFindingsMatchPdo(): void
    {
        $this->requireServer();
        // Booleans and floats travel as PDO sends them (text).
        self::assertParity("SELECT id FROM typed WHERE country = ?", [true]);
        self::assertParity('SELECT CAST(? AS bigint) AS v', [true]);
        self::assertParity('SELECT id FROM typed WHERE amount = ?', [12345.678]);
        self::assertParity('SELECT id FROM typed WHERE i64 = ?', [1.5]);
        self::assertParity('SELECT id FROM typed WHERE id = :1x', ['1x' => 'full']);
        foreach (['postgres', 'native'] as $protocol) {
            try {
                self::connection($protocol)->query('SELECT id FROM typed WHERE id = :id', ['id' => 'full', 'x' => 1]);
                self::fail("{$protocol}: extra binding accepted");
            } catch (QueryException $e) {
                self::assertSame('HY093', $e->sqlState, $protocol);
            }
        }
        // An oversized statement is refused and the session keeps working.
        $db = self::connection('native');
        try {
            $db->query('SELECT ? AS v', [str_repeat('x', 17 << 20)]);
            self::fail('oversized parameter accepted');
        } catch (QueryException $e) {
            self::assertSame('54000', $e->sqlState);
        }
        self::assertSame([['one' => 1]], $db->query('SELECT 1 AS one'));
        $this->expectException(ConnectionException::class);
        new Connection(new ConnectionConfig(host: 'localhost', port: self::$nativePort, sslMode: 'verify-ca', protocol: 'native'));
    }

    public function testLargeNarrowResultMatches(): void
    {
        $this->requireServer();
        $pg = self::connection('postgres');
        $values = implode(', ', array_map(static fn (int $i): string => "('n{$i}', 1)", range(0, 299)));
        $pg->execute("INSERT INTO typed (id, i16) VALUES {$values}");
        try {
            // One protocol at a time, compared by digest: both results at
            // once would not fit PHP's default memory limit.
            $sql = 'SELECT a.i16 AS v FROM typed a JOIN typed b ON a.i16 = b.i16 WHERE a.i16 = 1';
            $digests = [];
            foreach (['postgres', 'native'] as $protocol) {
                $rows = self::connection($protocol)->query($sql);
                $digests[$protocol] = [count($rows), md5(serialize($rows))];
                unset($rows);
            }
            self::assertSame([90000, $digests['postgres'][1]], $digests['native']);
        } finally {
            $pg->execute("DELETE FROM typed WHERE id LIKE 'n%'");
        }
    }

    public function testTlsWithScram(): void
    {
        $this->requireServer();
        $dir = self::$dir . '/tls';
        mkdir($dir);
        $cert = "{$dir}/cert.pem";
        $key = "{$dir}/key.pem";
        exec('openssl req -x509 -newkey ec -pkeyopt ec_paramgen_curve:prime256v1 -nodes -keyout '
            . escapeshellarg($key) . ' -out ' . escapeshellarg($cert) . ' -days 2 -subj /CN=localhost'
            . ' -addext subjectAltName=DNS:localhost,IP:127.0.0.1 2>/dev/null', $_, $status);
        if ($status !== 0) {
            self::markTestSkipped('openssl missing');
        }
        $bin = (string) getenv('MDB_SERVER_BIN');
        $data = "{$dir}/data/wal.log";
        $init = proc_open([$bin, 'auth', 'init-scram', '--data', $data, '--username', 'root'],
            [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        fwrite($pipes[0], "php-native-pw\n");
        fclose($pipes[0]);
        self::assertSame(0, proc_close($init));
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) substr(strrchr(stream_socket_get_name($probe, false), ':'), 1);
        fclose($probe);
        $server = proc_open([$bin, 'serve', '--host', '127.0.0.1', '--port', '0', '--native-port', (string) $port,
            '--data', $data, '--schema', self::$dir . '/schema.yaml', '--calibration', 'report', '--require-auth',
            '--tls-cert', $cert, '--tls-key', $key], [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['pipe', 'w']], $pipes);
        try {
            $deadline = microtime(true) + 30;
            while (microtime(true) < $deadline && ($line = fgets($pipes[2])) !== false) {
                if (str_contains($line, 'native protocol listening')) {
                    break;
                }
            }
            stream_set_blocking($pipes[2], false);
            foreach ([null, 'require', 'disable'] as $binding) {
                $db = new Connection(new ConnectionConfig(host: 'localhost', port: $port, database: 'app',
                    user: 'root', password: 'php-native-pw', sslMode: 'verify-full', sslRootCert: $cert,
                    channelBinding: $binding, protocol: 'native'));
                self::assertSame([['one' => 1]], $db->query('SELECT 1 AS one'), (string) $binding);
            }
            try {
                new Connection(new ConnectionConfig(host: 'localhost', port: $port, database: 'app', user: 'root',
                    password: 'wrong', sslMode: 'verify-full', sslRootCert: $cert, protocol: 'native'));
                self::fail('wrong password accepted');
            } catch (ConnectionException $e) {
                self::assertStringContainsString('28P01', $e->getMessage());
            }
            try {
                new Connection(new ConnectionConfig(host: 'localhost', port: $port, database: 'app', user: 'root',
                    password: 'php-native-pw', sslMode: 'verify-full', sslRootCert: __FILE__, protocol: 'native'));
                self::fail('untrusted certificate accepted');
            } catch (ConnectionException) {
                self::assertTrue(true);
            }
        } finally {
            proc_terminate($server);
            proc_close($server);
        }
    }
}
