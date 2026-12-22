<?php

declare(strict_types=1);

namespace MiracleDB;

/**
 * Parse les result sets de `SHOW ENTITIES` / `SHOW FIELDS` ().
 * Séparé de l'exécution pour tests unitaires sans serveur.
 */
final class SchemaParser
{
    private const IDENT_REGEX = '/\A[A-Za-z_][A-Za-z0-9_]*\z/';

    /** Valide un nom d'entité avant interpolation dans `SHOW FIELDS FROM`. */
    public static function validateEntityName(string $entity): void
    {
        if (!preg_match(self::IDENT_REGEX, $entity)) {
            throw new \InvalidArgumentException(
                'invalid entity name '
                . json_encode($entity, JSON_THROW_ON_ERROR)
                . ' (must match [A-Za-z_][A-Za-z0-9_]*)',
            );
        }
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     * @return list<SchemaEntity>
     */
    public static function parseEntities(array $rows): array
    {
        $out = [];
        foreach ($rows as $row) {
            $out[] = new SchemaEntity(
                entity: self::asString($row['entity'] ?? null),
                fields: self::asInt($row['fields'] ?? null),
                primaryKey: self::asString($row['primary_key'] ?? null),
                tenantScoped: self::asBool($row['tenant_scoped'] ?? null),
            );
        }

        return $out;
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     * @return list<SchemaField>
     */
    public static function parseFields(array $rows): array
    {
        $out = [];
        foreach ($rows as $row) {
            $out[] = new SchemaField(
                entity: self::asString($row['entity'] ?? null),
                field: self::asString($row['field'] ?? null),
                type: self::asString($row['type'] ?? null),
                required: self::asBool($row['required'] ?? null),
                primary: self::asBool($row['primary'] ?? null),
                unique: self::asBool($row['unique'] ?? null),
            );
        }

        return $out;
    }

    private static function asString(mixed $v): string
    {
        return is_string($v) ? $v : '';
    }

    private static function asInt(mixed $v): int
    {
        if (is_int($v)) {
            return $v;
        }
        if (is_string($v) && is_numeric($v)) {
            return (int) $v;
        }

        return 0;
    }

    private static function asBool(mixed $v): bool
    {
        if (is_bool($v)) {
            return $v;
        }
        if ($v === 't' || $v === true || $v === 1 || $v === '1') {
            return true;
        }
        if ($v === 'f' || $v === false || $v === 0 || $v === '0') {
            return false;
        }

        return false;
    }
}
