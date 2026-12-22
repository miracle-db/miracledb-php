<?php

declare(strict_types=1);

namespace MiracleDB;

/**
 * Configuration de connexion à MiracleDB.
 *
 * MiracleDB parle le wire protocol PostgreSQL natif sur le port 5432
 * par défaut. Le SDK ouvre une connexion PDO `pgsql` standard — pas de
 * driver maison.
 */
final class ConnectionConfig
{
    /** Default `connectionTimeoutMillis`, as in the Node SDK. */
    public const DEFAULT_CONNECTION_TIMEOUT_MILLIS = 10_000;

    /** Upper bound of every `*Millis` option (signed 32-bit, as in the Node SDK). */
    public const MAX_MILLIS = 2_147_483_647;

    /** 5432 for `postgres`, 7777 for `native` when not given. */
    public readonly int $port;

    /**
     * Connection establishment timeout in ms (TCP, TLS, authentication):
     * 10 000 by default, 0 disables it. Natively the whole handshake shares
     * this one deadline, including the TLS then clear-text attempts of
     * `sslMode: 'prefer'` / `'allow'`. Over `postgres` libpq counts whole
     * seconds: the value is rounded up to seconds and libpq waits at least
     * 2 s.
     */
    public readonly int $connectionTimeoutMillis;

    /**
     * @param string $protocol `postgres` (PDO pgsql, default) or `native`:
     *     MiracleDB native protocol (`miracledb serve --native-port`), same
     *     API and same values as PDO returns; one statement per call, no
     *     PostgreSQL catalog queries, TLS required outside loopback
     *     (`sslMode` with libpq's meaning, ALPN `miracledb/1`), SCRAM bound
     *     to the server certificate (SCRAM-SHA-256-PLUS) whenever offered
     *     unless `channelBinding: 'disable'`. `Connection::pdo()` is not
     *     available over it.
     */
    public function __construct(
        public readonly string $host = '127.0.0.1',
        ?int $port = null,
        public readonly string $database = 'miracledb',
        public readonly string $user = 'miracle',
        #[\SensitiveParameter] public readonly ?string $password = null,
        public readonly ?string $sslMode = null,
        public readonly ?string $sslRootCert = null,
        /**
         * Channel binding SCRAM (libpq) : `disable`, `prefer` (défaut libpq)
         * ou `require` (SCRAM-SHA-256-PLUS obligatoire : refuse toute
         * authentification qui ne lie pas le canal TLS).
         */
        public readonly ?string $channelBinding = null,
        /**
         * Méthodes d'authentification acceptées (libpq ≥ 16), ex.
         * `scram-sha-256` : refuse un serveur qui demande le mot de passe
         * en clair.
         */
        public readonly ?string $requireAuth = null,
        public readonly string $protocol = 'postgres',
        ?int $connectionTimeoutMillis = null,
        /**
         * Local per-statement timeout in ms, counted from the call; 0 (the
         * default) disables it. Native protocol only: on expiry the SDK
         * sends CANCEL for the statement, waits for its answer (up to 10 s,
         * otherwise the connection is closed) and throws
         * `QueryTimeoutException`. Its SQLSTATE is `57014` only when the
         * server reports the statement cancelled; without it the statement
         * may have completed (do not replay a write blindly). PDO pgsql can
         * neither interrupt nor cancel a running statement, so this is
         * refused over `postgres`: use `serverStatementTimeoutMillis`.
         */
        public readonly int $statementTimeoutMillis = 0,
        /**
         * Server-side `statement_timeout` in ms, set with
         * `SET statement_timeout` right after connecting (both protocols).
         * The server cancels a longer statement with SQLSTATE `57014`.
         * 0 (the default) keeps the server's default.
         */
        public readonly int $serverStatementTimeoutMillis = 0,
    ) {
        if (!in_array($protocol, ['postgres', 'native'], true)) {
            throw new \InvalidArgumentException('protocol must be postgres or native');
        }
        $this->port = $port ?? ($protocol === 'native' ? 7777 : 5432);
        if ($this->port < 1 || $this->port > 65535) {
            throw new \InvalidArgumentException('port must be an integer between 1 and 65535');
        }
        $this->connectionTimeoutMillis = $connectionTimeoutMillis ?? self::DEFAULT_CONNECTION_TIMEOUT_MILLIS;
        foreach ([
            'connectionTimeoutMillis' => $this->connectionTimeoutMillis,
            'statementTimeoutMillis' => $statementTimeoutMillis,
            'serverStatementTimeoutMillis' => $serverStatementTimeoutMillis,
        ] as $name => $value) {
            if ($value < 0 || $value > self::MAX_MILLIS) {
                throw new \InvalidArgumentException("{$name} must be an integer between 0 and " . self::MAX_MILLIS);
            }
        }
        if ($statementTimeoutMillis > 0 && $protocol !== 'native') {
            throw new \InvalidArgumentException(
                'statementTimeoutMillis needs protocol native: PDO pgsql cannot interrupt or cancel a running '
                . 'statement; use serverStatementTimeoutMillis (server-side statement_timeout, SQLSTATE 57014)',
            );
        }
        if ($channelBinding !== null
            && !in_array($channelBinding, ['disable', 'prefer', 'require'], true)) {
            throw new \InvalidArgumentException('channelBinding must be disable, prefer or require');
        }
        if ($requireAuth !== null && preg_match('/^!?[a-z0-9-]+(,!?[a-z0-9-]+)*$/', $requireAuth) !== 1) {
            throw new \InvalidArgumentException('requireAuth must be a libpq require_auth list');
        }
    }

    /**
     * Configuration from a connection URL:
     * `miracledb://user:password@host:port/database?option=value&…`
     * (schemes `miracledb`, `postgres`, `postgresql`). User, password, host
     * and database are percent-decoded (`%40` for `@`, `%2F` for `/`, `%23`
     * for `#`…); a bracketed IPv6 host is accepted (`[::1]`). Missing parts
     * keep the constructor defaults. Options (each at most once, unknown
     * ones refused): `protocol`, `sslmode`, `sslrootcert`, `channel_binding`,
     * `require_auth`, `connectionTimeoutMillis`, `statementTimeoutMillis`,
     * `serverStatementTimeoutMillis`, and `user` / `password` / `host` /
     * `port` / `database`, which override the URL's own parts. The scheme
     * never chooses the protocol: `?protocol=native` does.
     *
     * Error messages never contain the URL nor any of its values.
     */
    public static function fromUrl(#[\SensitiveParameter] string $url): self
    {
        return new self(...ConnectionUrl::parse($url));
    }

    /**
     * Construit la DSN PDO PostgreSQL correspondante.
     */
    public function toDsn(): string
    {
        $parts = [
            'host' => $this->host,
            'port' => (string) $this->port,
            'dbname' => $this->database,
        ];
        if ($this->sslMode !== null) {
            $parts['sslmode'] = $this->sslMode;
        }
        if ($this->sslRootCert !== null) {
            $parts['sslrootcert'] = $this->sslRootCert;
        }
        if ($this->channelBinding !== null) {
            $parts['channel_binding'] = $this->channelBinding;
        }
        if ($this->requireAuth !== null) {
            $parts['require_auth'] = $this->requireAuth;
        }

        foreach ($parts as $key => $value) {
            if (preg_match('/[;\\\\\s\x00]/', $value) === 1
                || str_contains($value, 'user=')
                || str_contains($value, 'password=')) {
                throw new \InvalidArgumentException("Invalid PDO PostgreSQL DSN value for {$key}");
            }
        }

        return 'pgsql:' . implode(
            ';',
            array_map(
                static fn (string $key, string $value): string => "{$key}={$value}",
                array_keys($parts),
                $parts,
            ),
        );
    }

    /**
     * Helper pour le tableau d'options PDO recommandé pour MiracleDB :
     * - mode d'erreur exception (lève sur SQLSTATE)
     * - fetch mode associatif par défaut
     * - prepared statements émulés OFF (force les vrais prepared PG, ce qui
     *   donne accès aux types corrects et au binding binaire)
     */
    public static function defaultPdoOptions(): array
    {
        return [
            \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
            \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
            \PDO::ATTR_EMULATE_PREPARES => false,
        ];
    }

    /**
     * `var_dump()` / `print_r()` / error pages: every property but the
     * password, which is shown as `[redacted]` when set.
     *
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        $properties = get_object_vars($this);
        if (($properties['password'] ?? null) !== null) {
            $properties['password'] = '[redacted]';
        }
        return $properties;
    }
}
