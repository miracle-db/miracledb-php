<?php

declare(strict_types=1);

namespace MiracleDB;

/** Ligne de `SHOW ENTITIES`. */
final readonly class SchemaEntity
{
    public function __construct(
        public string $entity,
        public int $fields,
        public string $primaryKey,
        public bool $tenantScoped,
    ) {
    }
}
