<?php

declare(strict_types=1);

namespace MiracleDB\Native;

/** A CBOR byte string (binary data, not text). @internal */
final class Bytes
{
    public function __construct(public readonly string $bytes)
    {
    }
}
