<?php

declare(strict_types=1);

namespace MiracleDB;

/**
 * Résultat typé de `RevertBuilder::preview()` (`REVERT … PREVIEW`).
 *
 * `rows` : une `RevertPreviewRow` par row que le `REVERT` écrirait, triées
 * par clé primaire (ordre du serveur). `count` : leur nombre, égal à ce que
 * `execute()` appliquerait sur les mêmes données. L'aperçu est indicatif :
 * il ne réserve pas l'état jusqu'à `execute()`.
 */
final readonly class RevertPreview
{
    public int $count;

    /** @param list<RevertPreviewRow> $rows */
    public function __construct(public array $rows)
    {
        $this->count = count($rows);
    }

    /**
     * Décode les rows `(primary_key, action, current_values, restored_values)`.
     *
     * @param array<int, array<string, mixed>> $rows
     * @throws MalformedResponseException colonne absente, action inconnue ou JSON qui n'est pas un objet
     */
    public static function fromRows(array $rows): self
    {
        $decoded = [];
        foreach ($rows as $i => $row) {
            foreach (['primary_key', 'action', 'current_values', 'restored_values'] as $column) {
                if (!array_key_exists($column, $row)) {
                    throw new MalformedResponseException("REVERT PREVIEW row {$i} has no `{$column}` column");
                }
            }
            $primaryKey = $row['primary_key'];
            $action = $row['action'];
            if (!is_string($primaryKey) || !is_string($action)) {
                throw new MalformedResponseException("REVERT PREVIEW row {$i}: primary_key and action must be text");
            }
            if (!in_array($action, RevertPreviewRow::ACTIONS, true)) {
                throw new MalformedResponseException(
                    sprintf('REVERT PREVIEW row %d: unknown action `%s`', $i, self::truncate($action)),
                );
            }
            $decoded[] = new RevertPreviewRow(
                primaryKey: $primaryKey,
                action: $action,
                current: self::jsonObject($row['current_values'], $i, 'current_values'),
                restored: self::jsonObject($row['restored_values'], $i, 'restored_values'),
            );
        }
        return new self($decoded);
    }

    /** @return array<string, mixed>|null */
    private static function jsonObject(mixed $value, int $row, string $column): ?array
    {
        if ($value === null) {
            return null;
        }
        if (!is_string($value)) {
            throw new MalformedResponseException("REVERT PREVIEW row {$row}: {$column} must be JSON text");
        }
        try {
            $object = json_decode($value, false, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new MalformedResponseException(
                sprintf('REVERT PREVIEW row %d: %s is not JSON: `%s`', $row, $column, self::truncate($value)),
                previous: $e,
            );
        }
        if (!$object instanceof \stdClass) {
            throw new MalformedResponseException(
                sprintf('REVERT PREVIEW row %d: %s is not a JSON object: `%s`', $row, $column, self::truncate($value)),
            );
        }
        /** @var array<string, mixed> */
        return json_decode($value, true, 512, JSON_THROW_ON_ERROR);
    }

    private static function truncate(string $value): string
    {
        return strlen($value) > 64 ? substr($value, 0, 64) . '…' : $value;
    }
}
