<?php

declare(strict_types=1);

namespace MiracleDB;

/** Réponse pgwire incompatible avec contrat typé attendu par SDK. */
final class MalformedResponseException extends \RuntimeException
{
}
