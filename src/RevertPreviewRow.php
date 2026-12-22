<?php

declare(strict_types=1);

namespace MiracleDB;

/**
 * Une ligne de `REVERT … PREVIEW` : ce que le `REVERT` écrirait pour une clé.
 *
 * - `primaryKey` : clé primaire en texte (`(a,b)` pour une clé composite) ;
 * - `action` : `delete` (row insérée dans la fenêtre), `restore` (row
 *   supprimée dans la fenêtre, recréée), `update` (valeurs remises à la
 *   baseline) ;
 * - `current` : row actuelle décodée du JSON, `null` si absente ;
 * - `restored` : row après le `REVERT`, `null` si le `REVERT` la supprime.
 *
 * Une row insérée puis supprimée dans la fenêtre est un `delete` avec
 * `current` et `restored` à `null` : le `REVERT` écrit quand même sa
 * tombstone et la compte.
 */
final readonly class RevertPreviewRow
{
    public const ACTIONS = ['delete', 'restore', 'update'];

    /**
     * @param array<string, mixed>|null $current
     * @param array<string, mixed>|null $restored
     */
    public function __construct(
        public string $primaryKey,
        public string $action,
        public ?array $current,
        public ?array $restored,
    ) {
    }
}
