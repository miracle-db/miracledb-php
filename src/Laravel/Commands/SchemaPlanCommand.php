<?php

declare(strict_types=1);

namespace MiracleDB\Laravel\Commands;

final class SchemaPlanCommand extends SchemaCommand
{
    protected $signature = 'miracledb:schema:plan
        {--current= : Current schema YAML path}
        {--catalog= : Deployed schema catalog path}
        {--desired= : Desired schema YAML path}
        {--binary= : miracledb binary path}';

    protected $description = 'Plan a MiracleDB schema migration without mutating files or runtime state.';

    public function handle(): int
    {
        try {
            $desired = $this->schemaPath('desired');
            if ($desired === null) {
                throw new \InvalidArgumentException('desired schema path is required');
            }
            [$current, $catalog] = $this->schemaSource();

            return $this->emitResult($this->runner()->plan(
                desired: $desired,
                current: $current,
                catalog: $catalog,
            ));
        } catch (\Throwable $e) {
            return $this->failWith($e);
        }
    }
}
