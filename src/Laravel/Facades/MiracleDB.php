<?php

declare(strict_types=1);

namespace MiracleDB\Laravel\Facades;

use Illuminate\Support\Facades\Facade;

final class MiracleDB extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return \MiracleDB\MiracleDB::class;
    }
}
