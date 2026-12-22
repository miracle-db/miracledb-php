<?php

declare(strict_types=1);

namespace MiracleDB\Native;

/** Malformed or oversized native protocol data (connection-fatal). @internal */
final class CborException extends \RuntimeException
{
    public function __construct(string $message)
    {
        parent::__construct('native protocol: ' . $message);
    }
}
