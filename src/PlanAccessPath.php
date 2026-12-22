<?php

declare(strict_types=1);

namespace MiracleDB;

/**
 * One source node of an `EXPLAIN` plan: the `access_path` row, with the
 * `index_state` row that follows it when the server chose an index.
 */
final readonly class PlanAccessPath
{
    public function __construct(
        public string $accessPath,
        public ?string $indexState = null,
    ) {
    }
}
