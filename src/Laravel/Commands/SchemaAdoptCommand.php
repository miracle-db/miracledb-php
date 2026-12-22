<?php

declare(strict_types=1);

namespace MiracleDB\Laravel\Commands;

final class SchemaAdoptCommand extends SchemaCommand
{
    protected $signature = 'miracledb:schema:adopt
        {--desired= : Desired schema YAML path to adopt as local baseline}
        {--catalog= : Deployed schema catalog path to create}
        {--force : Overwrite an existing catalog file}
        {--binary= : miracledb binary path}';

    protected $description = 'Bootstrap a local schema-as-code catalog from an existing desired YAML file.';

    public function handle(): int
    {
        try {
            $desired = $this->schemaPath('desired');
            $catalog = $this->schemaPath('catalog');
            if ($desired === null) {
                throw new \InvalidArgumentException('desired schema path is required');
            }
            if ($catalog === null) {
                throw new \InvalidArgumentException('catalog schema path is required');
            }

            return $this->emitResult($this->runner()->adopt(
                desired: $desired,
                catalog: $catalog,
                force: (bool) $this->option('force'),
            ));
        } catch (\Throwable $e) {
            return $this->failWith($e);
        }
    }
}
