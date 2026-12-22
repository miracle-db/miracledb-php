<?php

declare(strict_types=1);

namespace MiracleDB;

/**
 * Résultat typé d'un `REVERT`.
 *
 * `applied` : nombre de lignes annulées, lu dans la réponse `REVERT <n>` du
 * serveur. Sur le protocole natif il est exact (`appliedKnown` vrai). Sur
 * PDO pgsql, libpq ne lit pas le nombre d'un tag `REVERT` : `applied` vaut
 * alors `0` et `appliedKnown` est faux, le REVERT ayant bien été appliqué ;
 * `RevertBuilder::preview()` donne le nombre attendu sur tous les protocoles.
 *
 * Le SQL `REVERT` n'a pas de stratégie de conflit : `skippedConflicts` vaut
 * toujours `0` (gardé pour compatibilité).
 */
final readonly class RevertResult
{
    public function __construct(
        public int $applied,
        public int $skippedConflicts = 0,
        public bool $appliedKnown = true,
    ) {
    }
}
