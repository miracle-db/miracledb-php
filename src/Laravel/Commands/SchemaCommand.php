<?php

declare(strict_types=1);

namespace MiracleDB\Laravel\Commands;

use Illuminate\Console\Command;
use MiracleDB\SchemaCliResult;
use MiracleDB\SchemaCliRunner;

abstract class SchemaCommand extends Command
{
    protected function runner(): SchemaCliRunner
    {
        $binary = $this->optionString('binary');
        if ($binary !== null) {
            return new SchemaCliRunner(binary: $binary);
        }

        return $this->laravel->make(SchemaCliRunner::class);
    }

    protected function schemaPath(string $key): ?string
    {
        $option = $this->optionString($key);
        if ($option !== null) {
            return $option;
        }

        return $this->configString($key);
    }

    /**
     * @return array{0:?string, 1:?string}
     */
    protected function schemaSource(): array
    {
        $currentOption = $this->optionString('current');
        $catalogOption = $this->optionString('catalog');

        if ($currentOption !== null || $catalogOption !== null) {
            return [$currentOption, $catalogOption];
        }

        return [
            $this->configString('current'),
            $this->configString('catalog'),
        ];
    }

    private function configString(string $key): ?string
    {
        $configured = config("miracledb.schema.{$key}");
        if (!is_string($configured)) {
            return null;
        }

        $configured = trim($configured);

        return $configured === '' ? null : $configured;
    }

    protected function optionString(string $key): ?string
    {
        $value = $this->option($key);
        if (!is_string($value)) {
            return null;
        }

        $value = trim($value);

        return $value === '' ? null : $value;
    }

    protected function emitResult(SchemaCliResult $result): int
    {
        if ($result->stdout !== '') {
            $this->line(rtrim($result->stdout, "\n"));
        }
        if ($result->stderr !== '') {
            $this->error(rtrim($result->stderr, "\n"));
        }

        return $result->successful() ? self::SUCCESS : self::FAILURE;
    }

    protected function failWith(\Throwable $e): int
    {
        $this->error($e->getMessage());

        return self::FAILURE;
    }
}
