<?php

declare(strict_types=1);

namespace MiracleDB\Native;

/** Authentication exchange failed on the client side. @internal */
final class ScramException extends \RuntimeException
{
    public function __construct(string $message)
    {
        parent::__construct('SCRAM authentication: ' . $message);
    }
}
