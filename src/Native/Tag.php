<?php

declare(strict_types=1);

namespace MiracleDB\Native;

/** A tagged CBOR item (parameters only). @internal */
final class Tag
{
    public function __construct(public readonly int $tag, public readonly mixed $value)
    {
    }
}
