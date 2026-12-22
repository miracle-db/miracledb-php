<?php

declare(strict_types=1);

namespace MiracleDB;

/**
 * Builder typé pour rollback applicatif `REVERT`.
 *
 * Utilisation :
 *
 *   $db->revert('wallets')
 *      ->actor('admin@example.com')
 *      ->between($from, $to)
 *      ->execute();
 *
 * `preview()` envoie la même commande suivie de ` PREVIEW` : lecture seule,
 * elle liste ce que `execute()` écrirait (`RevertPreview`), sans rien écrire.
 * Le SQL `REVERT` n'a pas de stratégie de conflit : un conflit est `40001`.
 *
 * Refusé avant tout SQL, par `execute()` comme par `preview()` : entité hors
 * `[a-z_][a-z0-9_]*`, fenêtre dont le début suit la fin, appel sans
 * `between()`, appel dans `MiracleDB::transaction()` (`QueryException`
 * `0A000`, comme le refus serveur de REVERT dans `BEGIN … COMMIT`, sans rien
 * envoyer).
 * Les refus serveur (entité tenant-scoped hors admin `0A000`, historique
 * purgé `0A000`, verrous `FOR UPDATE/SHARE` `0A000`, conflits `40001`,
 * permission manquante `42501` : l'aperçu demande `Read` en plus de
 * `Revert`) arrivent en `QueryException` avec leur SQLSTATE.
 */
final class RevertBuilder
{
    private ?string $actor = null;
    private ?string $from = null;
    private ?string $to = null;

    public function __construct(
        private readonly Connection $connection,
        private readonly string $entity,
    ) {
        if (!self::isValidIdent($entity)) {
            throw new \InvalidArgumentException("invalid entity name `{$entity}`");
        }
    }

    /**
     * Acteur dont les écritures sont annulées ; `null` retire le filtre.
     *
     * @throws \InvalidArgumentException acteur vide ou contenant un octet NUL
     */
    public function actor(?string $actor): self
    {
        if ($actor !== null && ($actor === '' || str_contains($actor, "\0"))) {
            throw new \InvalidArgumentException('REVERT actor must be a non-empty string without NUL characters');
        }
        $this->actor = $actor;
        return $this;
    }

    /**
     * Fenêtre `[from, to]`. Un `DateTimeInterface` est converti en UTC ; une
     * chaîne est envoyée telle quelle (lue en UTC pour la comparaison).
     *
     * @throws \InvalidArgumentException si `from` suit `to`
     */
    public function between(string|\DateTimeInterface $from, string|\DateTimeInterface $to): self
    {
        $fromInstant = self::instant($from);
        $toInstant = self::instant($to);
        if ($fromInstant !== null && $toInstant !== null && $fromInstant > $toInstant) {
            throw new \InvalidArgumentException('REVERT window start must not follow its end');
        }
        $this->from = self::normalizeTimestamp($from);
        $this->to = self::normalizeTimestamp($to);
        return $this;
    }

    /**
     * Ce que `execute()` ferait, sans rien écrire : `toSql()` suivi de
     * ` PREVIEW`. `count` est le nombre de rows que `execute()` appliquerait
     * sur les mêmes données (exact sur tous les protocoles). Indicatif : ne
     * réserve pas l'état jusqu'à `execute()`.
     *
     * @throws \InvalidArgumentException sans `between()`
     * @throws QueryException `0A000` dans `transaction()` (rien n'est envoyé) ou refus serveur
     * @throws MalformedResponseException réponse hors contrat
     */
    public function preview(): RevertPreview
    {
        $sql = $this->toSql() . ' PREVIEW';
        $this->refuseInsideTransaction($sql);
        return RevertPreview::fromRows($this->connection->query($sql, []));
    }

    public function execute(): RevertResult
    {
        $sql = $this->toSql();
        $this->refuseInsideTransaction($sql);
        return new RevertResult(
            applied: $this->connection->execute($sql, []),
            appliedKnown: $this->connection->reportsRevertRowCount(),
        );
    }

    /**
     * The server refuses REVERT (and its PREVIEW) inside BEGIN with 0A000:
     * refuse the same way without sending it, so the transaction stays usable.
     */
    private function refuseInsideTransaction(string $sql): void
    {
        if ($this->connection->isInTransaction()) {
            throw new QueryException(
                'REVERT cannot run inside transaction(); run it on its own',
                sqlState: '0A000',
                sql: $sql,
            );
        }
    }

    public function toSql(): string
    {
        if ($this->from === null || $this->to === null) {
            throw new \InvalidArgumentException('REVERT requires ->between($from, $to) before execute() or preview()');
        }

        $whereClause = '';
        if ($this->actor !== null) {
            $whereClause = sprintf(' WHERE actor = %s', self::quoteStringLiteral($this->actor));
        }

        return sprintf(
            'REVERT FROM %s%s BETWEEN %s AND %s',
            $this->entity,
            $whereClause,
            self::quoteTimestamp($this->from),
            self::quoteTimestamp($this->to),
        );
    }

    private static function normalizeTimestamp(string|\DateTimeInterface $timestamp): string
    {
        if (is_string($timestamp)) {
            return $timestamp;
        }

        return \DateTimeImmutable::createFromInterface($timestamp)
            ->setTimezone(new \DateTimeZone('UTC'))
            ->format('Y-m-d H:i:s.v');
    }

    /** The instant of a bound, or null when a string cannot be parsed (left to the server). */
    private static function instant(string|\DateTimeInterface $timestamp): ?\DateTimeImmutable
    {
        if ($timestamp instanceof \DateTimeInterface) {
            return \DateTimeImmutable::createFromInterface($timestamp);
        }
        try {
            return new \DateTimeImmutable($timestamp, new \DateTimeZone('UTC'));
        } catch (\Exception) {
            return null;
        }
    }

    private static function quoteTimestamp(string $ts): string
    {
        return "'" . str_replace("'", "''", $ts) . "'";
    }

    private static function quoteStringLiteral(string $s): string
    {
        return "'" . str_replace("'", "''", $s) . "'";
    }

    private static function isValidIdent(string $name): bool
    {
        return $name !== '' && (bool) preg_match('/\A[a-z_][a-z0-9_]*\z/', $name);
    }
}
