<?php

declare(strict_types=1);

namespace MiracleDB;

/** Ligne de `SHOW FIELDS`. */
final readonly class SchemaField
{
    public function __construct(
        public string $entity,
        public string $field,
        public string $type,
        public bool $required,
        public bool $primary,
        public bool $unique,
    ) {
    }
}
