<?php

declare(strict_types=1);

namespace MiracleDB\Native;

use MiracleDB\ConnectionException;

/**
 * The connection deadline passed during the handshake.
 *
 * @internal Reported as a `ConnectionException` naming the timeout.
 */
final class TimeoutException extends ConnectionException
{
}
