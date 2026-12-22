<?php

declare(strict_types=1);

namespace MiracleDB;

/** Ligne de `FIND VALUE`. */
final readonly class FindOccurrence
{
    public function __construct(
        public string $entity,
        public string $field,
        public string $primaryKey,
    ) {
    }
}
