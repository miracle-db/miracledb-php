<?php

declare(strict_types=1);

namespace MiracleDB;

/**
 * Resultat type de `QueryBuilder::plan()`.
 *
 * Le serveur retourne EXPLAIN comme rows `(metric, value)` pour rester
 * compatible SQL. Le SDK expose les champs courants en camelCase et garde
 * les rows reçues :
 *
 * - `rawRows` : toutes les rows, dans l'ordre reçu, métriques répétées
 *   comprises (`access_path` / `index_state` une fois par nœud source) ;
 * - `accessPaths` : chaque `access_path`, avec son `index_state` quand le
 *   serveur l'a envoyé ;
 * - `raw` : map `metric => value` (compat) ; pour une métrique répétée,
 *   elle garde la dernière valeur, d'où `rawRows` et `accessPaths`.
 *
 * Le parsing n'échoue jamais sur une métrique absente ou inconnue : entier
 * absent = `0`, `rows_returned` absent ou `unknown` = `null`, `confidence`
 * absent = `unknown`. Une métrique inconnue reste dans `raw` / `rawRows`.
 */
final readonly class EstimatedPlan
{
    /** valeur en millisecondes. */
    public int $estimatedDuration;

    /** Alias explicite : valeur en millisecondes. */
    public int $estimatedDurationMs;

    /** @var list<array{metric: string, value: string}> */
    public array $rawRows;

    /** @var list<PlanAccessPath> */
    public array $accessPaths;

    /**
     * @param array<string, string> $raw
     * @param list<array{metric: string, value: string}>|null $rawRows null: derived from `$raw`
     * @param list<PlanAccessPath>|null $accessPaths null: derived from `$rawRows`
     */
    public function __construct(
        public string $planKind,
        public int $rowsScanned,
        public ?int $rowsReturned,
        public int $bytesRead,
        public int $durationMs,
        public float $cloudCostUsd,
        public string $confidence,
        public array $raw = [],
        ?array $rawRows = null,
        ?array $accessPaths = null,
    ) {
        $this->estimatedDuration = $durationMs;
        $this->estimatedDurationMs = $durationMs;
        if ($rawRows === null) {
            $rawRows = [];
            foreach ($raw as $metric => $value) {
                $rawRows[] = ['metric' => (string) $metric, 'value' => (string) $value];
            }
        }
        $this->rawRows = $rawRows;
        $this->accessPaths = $accessPaths ?? self::accessPathsOf($rawRows);
    }

    /**
     * @param array<string, mixed> $metrics
     */
    public static function fromMetrics(array $metrics): self
    {
        $raw = [];
        foreach ($metrics as $metric => $value) {
            $raw[(string) $metric] = self::text($value);
        }

        return new self(
            planKind: $raw['plan_kind'] ?? '',
            rowsScanned: self::parseInt($raw['rows_scanned'] ?? null),
            rowsReturned: self::parseNullableInt($raw['rows_returned'] ?? null),
            bytesRead: self::parseInt($raw['bytes_read'] ?? null),
            durationMs: self::parseInt($raw['duration_ms'] ?? null),
            cloudCostUsd: self::parseFloat($raw['cloud_cost_usd'] ?? null),
            confidence: $raw['confidence'] ?? 'unknown',
            raw: $raw,
        );
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     */
    public static function fromExplainRows(array $rows): self
    {
        $rawRows = [];
        $metrics = [];
        foreach ($rows as $row) {
            if (!is_array($row) || !array_key_exists('metric', $row) || !array_key_exists('value', $row)) {
                continue;
            }
            $metric = self::text($row['metric']);
            $value = self::text($row['value']);
            $rawRows[] = ['metric' => $metric, 'value' => $value];
            $metrics[$metric] = $value;
        }

        $plan = self::fromMetrics($metrics);

        return new self(
            planKind: $plan->planKind,
            rowsScanned: $plan->rowsScanned,
            rowsReturned: $plan->rowsReturned,
            bytesRead: $plan->bytesRead,
            durationMs: $plan->durationMs,
            cloudCostUsd: $plan->cloudCostUsd,
            confidence: $plan->confidence,
            raw: $plan->raw,
            rawRows: $rawRows,
        );
    }

    /**
     * Pairs each `index_state` with the `access_path` before it; an
     * `index_state` without one stays only in `rawRows`.
     *
     * @param list<array{metric: string, value: string}> $rawRows
     * @return list<PlanAccessPath>
     */
    private static function accessPathsOf(array $rawRows): array
    {
        /** @var list<array{0: string, 1: ?string}> $pairs */
        $pairs = [];
        foreach ($rawRows as $row) {
            if ($row['metric'] === 'access_path') {
                $pairs[] = [$row['value'], null];
            } elseif ($row['metric'] === 'index_state' && $pairs !== []) {
                $last = count($pairs) - 1;
                if ($pairs[$last][1] === null) {
                    $pairs[$last][1] = $row['value'];
                }
            }
        }

        return array_map(
            static fn (array $pair): PlanAccessPath => new PlanAccessPath($pair[0], $pair[1]),
            $pairs,
        );
    }

    private static function text(mixed $value): string
    {
        if (is_string($value)) {
            return $value;
        }
        if (is_int($value) || is_float($value) || $value instanceof \Stringable) {
            return (string) $value;
        }
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        return '';
    }

    /**
     * @return array<string, string>
     */
    public function toArray(): array
    {
        return $this->raw;
    }

    private static function parseInt(mixed $value): int
    {
        if (!is_string($value) || !preg_match('/^\d+$/', $value)) {
            return 0;
        }

        return (int) $value;
    }

    private static function parseNullableInt(mixed $value): ?int
    {
        if (!is_string($value) || !preg_match('/^\d+$/', $value)) {
            return null;
        }

        return (int) $value;
    }

    private static function parseFloat(mixed $value): float
    {
        if (!is_string($value) || !is_numeric($value)) {
            return 0.0;
        }

        return (float) $value;
    }
}
