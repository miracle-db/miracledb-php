<?php

declare(strict_types=1);

namespace MiracleDB\Laravel\Commands;

final class SchemaApplyCommand extends SchemaCommand
{
    protected $signature = 'miracledb:schema:apply
        {--current= : Current schema YAML path}
        {--catalog= : Deployed schema catalog path}
        {--desired= : Desired schema YAML path}
        {--output= : Output schema YAML path when catalog is not used}
        {--allow-backfill : Allow RequiresBackfill schema changes}
        {--allow-destructive : Allow destructive schema changes}
        {--confirm-destructive : Alias for --allow-destructive}
        {--allow-offline : Allow OfflineRequired schema changes}
        {--dry-run : Validate and print the plan without mutation}
        {--data= : WAL path for --as-user authorization}
        {--key-file= : At-rest key file for encrypted WAL authorization}
        {--as-user= : Actor requiring schema_management or admin}
        {--audit-file= : JSONL audit file for successful non-dry-run apply}
        {--binary= : miracledb binary path}';

    protected $description = 'Apply a MiracleDB schema migration through the native schema-as-code CLI.';

    public function handle(): int
    {
        try {
            $desired = $this->schemaPath('desired');
            if ($desired === null) {
                throw new \InvalidArgumentException('desired schema path is required');
            }
            [$current, $catalog] = $this->schemaSource();

            return $this->emitResult($this->runner()->apply(
                desired: $desired,
                current: $current,
                catalog: $catalog,
                output: $this->schemaPath('output'),
                allowBackfill: (bool) $this->option('allow-backfill'),
                allowDestructive: (bool) $this->option('allow-destructive')
                    || (bool) $this->option('confirm-destructive'),
                allowOffline: (bool) $this->option('allow-offline'),
                dryRun: (bool) $this->option('dry-run'),
                data: $this->schemaPath('data'),
                keyFile: $this->schemaPath('key-file'),
                asUser: $this->optionString('as-user'),
                auditFile: $this->schemaPath('audit-file'),
            ));
        } catch (\Throwable $e) {
            return $this->failWith($e);
        }
    }
}
