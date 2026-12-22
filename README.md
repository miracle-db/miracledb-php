# MiracleDB client for PHP

[MiracleDB](https://miracledb.app) is a SQL database that keeps every version of every row: read any past
instant, follow the history of a row, and undo the writes of one author without touching the rest.

This package talks to MiracleDB directly, over its native protocol. No PostgreSQL is involved.

## Install

```bash
composer require miracledb/sdk
```

PHP 8.2 or later with `intl`, `mbstring` and `openssl`. `pdo_pgsql` is only needed for the PostgreSQL protocol.

## Quick start

Describe your data and start a server:

```yaml
# accounts.yaml
version: 1
entities:
  accounts:
    fields:
      id: { type: string, primary: true, required: true }
      balance: { type: int64, required: true }
```

```bash
miracledb serve --schema accounts.yaml --native-port 7777
```

Write, change, then read the past:

```php
<?php

require __DIR__ . '/vendor/autoload.php';

use MiracleDB\ConnectionConfig;
use MiracleDB\MiracleDB;

$db = new MiracleDB(new ConnectionConfig(
    host: '127.0.0.1',
    port: 7777,
    database: 'miracledb',
    user: 'app',
    protocol: 'native',
));

$db->entity('accounts')->insert(['id' => 'ama', 'balance' => 1000]);
usleep(20_000);
$before = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d H:i:s.v');
usleep(20_000);
$db->entity('accounts')->where('id', 'ama')->update(['balance' => 0]);

$now = $db->entity('accounts')->find('ama');
$past = $db->entity('accounts')->asOf($before)->find('ama');
echo "now {$now['balance']}, before {$past['balance']}\n";
```

```text
now 0, before 1000
```

## What you get

- A query builder that sends values separately from the SQL text, and plain SQL when you want it.
- Transactions with retries on conflicts and savepoints.
- Past reads, row history, and `REVERT` with a preview.
- Notifications, session limits, schema discovery, and a query observer for your traces.
- The server's SQLSTATE on every error. A lost answer to `COMMIT` is reported as `08007`, never as a failure.

## Production

Outside the machine itself, the server requires TLS and an account: add `sslMode: 'verify-full'`, `sslRootCert: 'ca.pem'` and `password`.
The [tutorial](https://miracledb.app/docs/en/construire-php) goes through accounts, certificates and error handling.

The PostgreSQL protocol is available too, for existing servers and tools; it uses PDO `pgsql` underneath.

## Documentation

- [Reference for this client](https://miracledb.app/docs/en/sdk-php)
- [MiracleDB without PostgreSQL](https://miracledb.app/docs/en/natif)
- [SQLSTATE codes](https://miracledb.app/docs/en/erreurs)

## License

Apache License 2.0, see `LICENSE`. The MiracleDB server is distributed under a separate license.
