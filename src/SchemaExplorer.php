<?php

declare(strict_types=1);

namespace MiracleDB;

/**
 * Découverte de schéma via `SHOW ENTITIES` / `SHOW FIELDS`.
 */
final class SchemaExplorer
{
    public function __construct(
        private readonly Connection $connection,
    ) {
    }

    /** @return list<SchemaEntity> */
    public function entities(): array
    {
        return SchemaParser::parseEntities(
            $this->connection->query('SHOW ENTITIES'),
        );
    }

    /**
     * @return list<SchemaField>
     */
    public function fields(?string $entity = null): array
    {
        $sql = 'SHOW FIELDS';
        if ($entity !== null) {
            SchemaParser::validateEntityName($entity);
            $sql = "SHOW FIELDS FROM {$entity}";
        }

        return SchemaParser::parseFields(
            $this->connection->query($sql),
        );
    }

    /**
     * Compat:
     * - findField('customers', 'country') retourne le champ dans une entité.
     * - findField('country') retourne toutes les occurrences globales.
     *
     * @return SchemaField|list<SchemaField>|null
     */
    public function findField(string $entityOrField, ?string $field = null): SchemaField|array|null
    {
        if ($field === null) {
            return $this->findFields($entityOrField);
        }

        foreach ($this->fields($entityOrField) as $f) {
            if ($f->field === $field) {
                return $f;
            }
        }

        return null;
    }

    /** @return list<SchemaField> */
    public function findFields(string $field): array
    {
        $matches = [];
        foreach ($this->fields() as $f) {
            if ($f->field === $field) {
                $matches[] = $f;
            }
        }

        return $matches;
    }

    public function describe(string $entity): ?SchemaEntity
    {
        SchemaParser::validateEntityName($entity);
        foreach ($this->entities() as $e) {
            if ($e->entity === $entity) {
                return $e;
            }
        }

        return null;
    }

    /**
     * @return list<array{entity:string, field:string, targetEntity:string, targetField:string}>
     */
    public function relationsOf(string $entity): array
    {
        if ($this->describe($entity) === null) {
            throw new \InvalidArgumentException("unknown entity {$entity}");
        }

        return [];
    }
}
