<?php

declare(strict_types=1);

namespace MiracleDB;

/**
 * Erreur levée quand la connexion à MiracleDB échoue (TCP refusé, handshake
 * PG cassé, etc.).
 */
class ConnectionException extends \RuntimeException
{
}
