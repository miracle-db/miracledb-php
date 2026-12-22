<?php

declare(strict_types=1);

namespace MiracleDB\Laravel;

use Illuminate\Support\ServiceProvider;
use MiracleDB\ConnectionConfig;
use MiracleDB\Laravel\Commands\SchemaAdoptCommand;
use MiracleDB\Laravel\Commands\SchemaApplyCommand;
use MiracleDB\Laravel\Commands\SchemaPlanCommand;
use MiracleDB\MiracleDB;
use MiracleDB\SchemaCliRunner;
use MiracleDB\SchemaDdlPublisher;

final class MiracleDBServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/../../config/miracledb.php', 'miracledb');

        $this->app->singleton(ConnectionConfig::class, function (): ConnectionConfig {
            $connection = config('miracledb.connection', []);

            return new ConnectionConfig(
                host: (string) ($connection['host'] ?? '127.0.0.1'),
                port: (int) ($connection['port'] ?? 5432),
                database: (string) ($connection['database'] ?? 'miracledb'),
                user: (string) ($connection['user'] ?? 'miracle'),
                password: $connection['password'] ?? null,
                sslMode: $connection['ssl_mode'] ?? null,
                sslRootCert: $connection['ssl_root_cert'] ?? null,
            );
        });

        $this->app->singleton(MiracleDB::class, function ($app): MiracleDB {
            return new MiracleDB($app->make(ConnectionConfig::class));
        });

        $this->app->singleton(SchemaCliRunner::class, function (): SchemaCliRunner {
            $schema = config('miracledb.schema', []);

            return new SchemaCliRunner(
                binary: (string) ($schema['binary'] ?? 'miracledb'),
                cwd: $schema['cwd'] ?? null,
            );
        });

        $this->app->singleton(SchemaDdlPublisher::class, function ($app): SchemaDdlPublisher {
            return new SchemaDdlPublisher($app->make(SchemaCliRunner::class));
        });

        $this->app->singleton(SchemaHybridHook::class, function ($app): SchemaHybridHook {
            return new SchemaHybridHook($app->make(SchemaDdlPublisher::class));
        });
    }

    public function boot(): void
    {
        if (!$this->app->runningInConsole()) {
            return;
        }

        $this->publishes([
            __DIR__ . '/../../config/miracledb.php' => config_path('miracledb.php'),
        ], 'miracledb-config');

        $this->commands([
            SchemaPlanCommand::class,
            SchemaApplyCommand::class,
            SchemaAdoptCommand::class,
        ]);

        if (filter_var(config('miracledb.schema.hybrid.enabled', false), FILTER_VALIDATE_BOOL)) {
            $this->app->make(SchemaHybridHook::class)->register();
        }
    }
}
