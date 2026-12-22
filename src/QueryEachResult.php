<?php

declare(strict_types=1);

namespace MiracleDB;

/**
 * What `queryEach()` returns once every row has been visited: the result's
 * metadata, without its rows.
 */
final class QueryEachResult
{
    /**
     * @param list<string> $columns column names, in result order
     * @param int $rowCount rows of the result, all handed to the callback
     */
    public function __construct(
        public readonly array $columns,
        public readonly int $rowCount,
    ) {
    }
}
