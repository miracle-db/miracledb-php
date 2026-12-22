<?php

declare(strict_types=1);

namespace MiracleDB;

/**
 * Query Builder fluide pour MiracleDB.
 *
 * Génère du SQL paramétré avec des placeholders `?` (style PDO). PDO PgSQL
 * les réécrit en `$1`, `$2`, … avant d'envoyer l'Extended Query Protocol à
 * MiracleDB. Les valeurs passent en paramètres bindés. Les identifiants et
 * chemins JSON, non paramétrables côté SQL, sont validés avant interpolation.
 * Donc pas d'injection SQL possible via ce chemin.
 *
 * opérations supportées
 * - `find($pk)`            : SELECT * FROM t WHERE <pk_field> = ?
 * - `get()`                : SELECT [DISTINCT] [cols] FROM t [FOR SYSTEM_TIME …]
 *                            [WHERE …] [GROUP BY …] [HAVING …] [ORDER BY …]
 *                            [LIMIT … OFFSET …]
 * - `insert($row)`         : INSERT INTO t (...) VALUES (...)
 * - `update($row)`         : UPDATE t SET ... WHERE ...
 * - `delete()`             : DELETE FROM t WHERE ...
 * - `allRows()`            : opt-in explicite pour UPDATE/DELETE sans WHERE
 * - `asOf($ts)`            : ajoute `FOR SYSTEM_TIME AS OF`
 * - `history($from, $to)`  : ajoute `FOR SYSTEM_TIME BETWEEN`
 * - `fieldHistory($field, $from, $to)` : versions PK + champ dans une fenêtre
 * - `orderBy($col, $dir)`  : ORDER BY ASC/DESC, NULLS FIRST/LAST
 * - `limit($n, $offset)`   : LIMIT [OFFSET]
 * - `distinct()`           : SELECT DISTINCT
 * - `orWhere(...)`         : connecteur OR au lieu de AND
 * - `whereJson(...)`       : filtre texte sur chemin JSON (`field.path = ?`)
 * - `groupBy(...)` + `having(...)` : agrégation
 * - `count() / min() / max()` : exécution agrégat immédiate
 * - `explain()`            : EXPLAIN — retourne les métriques brutes
 * - `plan()`               : EXPLAIN — retourne `EstimatedPlan` typé
 * - `revert($actor, $from, $to)` : REVERT FROM (RBAC séparée)
 */
class QueryBuilder
{
    /** @var list<array{expr: string, op: string, value: mixed, connector: string}> */
    private array $wheres = [];

    /** @var list<string> */
    private array $select = [];

    /**
     * agrégations dans le SELECT, ajoutées via `selectAgg()`.
     * Conservées séparément de `$select` parce qu'elles passent par un
     * validator distinct (= `isValidHavingExpression` côté composition,
     * `isValidIdent` pour les noms de colonnes simples). Concaténées
     * après `$select` dans le SQL final.
     *
     * @var list<string>
     */
    private array $selectAggs = [];

    private bool $distinct = false;

    /** @var list<string> */
    private array $groupBy = [];

    /**
     * HAVING : expression brute + opérateur + valeur. L'expression
     * est interpolée telle quelle (= alias ou agg comme `COUNT(*)`), la
     * valeur passe en paramètre bindé.
     *
     * @var list<array{expr: string, op: string, value: mixed}>
     */
    private array $havings = [];

    /** @var list<array{column: string, dir: string, nulls: string}> */
    private array $orderBy = [];

    private ?int $limit = null;
    private ?int $offset = null;

    /**
     * Temporal clause : `FOR SYSTEM_TIME AS OF :ts` OU `BETWEEN :from AND :to`.
     * Mutuellement exclusifs — `asOf()` après `history()` (ou inverse) lève
     * une exception.
     */
    private ?string $temporalAsOf = null;
    private ?string $temporalBetweenFrom = null;
    private ?string $temporalBetweenTo = null;

    /** Explicit opt-in for UPDATE/DELETE without predicates. */
    private bool $allRows = false;

    /** Primary-key value `find()` adds to the filters (`[$value]`), or null. */
    private ?array $primaryKeyFilter = null;

    /**
     * @internal Construire via Connection-based facade ; ne pas instancier
     *           directement.
     */
    public function __construct(
        private readonly Connection $connection,
        private readonly string $entity,
        private readonly string $primaryKey = 'id',
    ) {
        if (!self::isValidIdent($entity)) {
            throw new \InvalidArgumentException("invalid entity name `{$entity}`");
        }
        if (!self::isValidIdent($primaryKey)) {
            throw new \InvalidArgumentException("invalid primary key name `{$primaryKey}`");
        }
    }

    /**
     * Limite les colonnes retournées par `get()` / `find()`. Sans appel,
     * `SELECT *` est utilisé.
     *
     * @param string ...$columns
     */
    public function select(string ...$columns): self
    {
        foreach ($columns as $col) {
            if (!self::isValidIdent($col)) {
                throw new \InvalidArgumentException("invalid column name `{$col}`");
            }
        }
        $this->select = $columns;
        return $this;
    }

    /**
     * Ajoute une **agrégation aliasée** au SELECT.
     *
     * Forme : `selectAgg('COUNT', '*', 'n')` produit `COUNT(*) AS n`.
     * Forme : `selectAgg('MIN', 'age', 'min_age')` produit `MIN(age) AS min_age`.
     *
     * Ferme une dette signalée en revue :
     * `select('COUNT(*) AS n')` est refusé par `isValidIdent`, donc le
     * pattern `HAVING n > 5` qui référence un alias de SELECT n'était
     * pas Builder-constructible. Avec `selectAgg()`, c'est désormais :
     *
     *   $db->entity('customers')
     *     ->select('country')
     *     ->selectAgg('COUNT', '*', 'n')
     *     ->groupBy('country')
     *     ->having('n', '>', 1)
     *     ->get();
     *
     * **Validation stricte** :
     * - `$func` ∈ {COUNT, MIN, MAX, SUM, AVG} (uppercase ou lowercase).
     *   SUM/AVG ajoutés (SUM → int8 sur champ entier, AVG → float8).
     * - `$column` = identifier valide (snake_case lowercase) OU `'*'`
     *   (uniquement pour COUNT — `MIN(*)`/`MAX(*)`/`SUM(*)`/`AVG(*)`
     *   sont refusés côté serveur).
     * - `$alias` = identifier valide.
     *
     * Pas d'injection SQL : `$func`/`$alias` validés par allowlist,
     * `$column` validé par `isValidIdent`.
     */
    public function selectAgg(string $func, string $column, string $alias): self
    {
        $func_upper = strtoupper($func);
        $allowed = [
            'COUNT', 'MIN', 'MAX', 'SUM', 'AVG',
            // stats. VARIANCE=VAR_SAMP, STDDEV=STDDEV_SAMP côté serveur.
            'VAR_POP', 'VAR_SAMP', 'VARIANCE', 'STDDEV_POP', 'STDDEV_SAMP', 'STDDEV',
        ];
        if (!in_array($func_upper, $allowed, true)) {
            throw new \InvalidArgumentException(
                "selectAgg func must be one of " . implode('/', $allowed) . ", got `{$func}`"
            );
        }
        if ($column === '*') {
            if ($func_upper !== 'COUNT') {
                throw new \InvalidArgumentException(
                    "selectAgg with `*` is only valid for COUNT, got `{$func_upper}(*)`"
                );
            }
        } elseif (!self::isValidIdent($column)) {
            throw new \InvalidArgumentException(
                "selectAgg column must be a valid identifier or `*`, got `{$column}`"
            );
        }
        if (!self::isValidIdent($alias)) {
            throw new \InvalidArgumentException(
                "selectAgg alias must be a valid identifier, got `{$alias}`"
            );
        }
        $this->selectAggs[] = sprintf(
            '%s(%s) AS %s',
            $func_upper,
            $column === '*' ? '*' : self::ident($column),
            self::ident($alias),
        );
        return $this;
    }

    /**
     * `SELECT DISTINCT` : déduplique les rows sur l'égalité de toutes
     * les colonnes du SELECT. PG-aligned : NULL traités comme égaux.
     */
    public function distinct(): self
    {
        $this->distinct = true;
        return $this;
    }

    /**
     * Ajoute une condition WHERE reliée aux précédentes par `AND`. Trois
     * formes possibles :
     *
     *   ->where('country', 'FR')          // implicite '=' : country = $n
     *   ->where('age', '>', 18)           // operateur explicite
     *   ->where('country', '=', 'FR')     // forme explicite équivalente à la 1ère
     */
    public function where(string $column, mixed $opOrValue, mixed $value = null): self
    {
        return $this->addWhere('AND', $column, $opOrValue, $value, func_num_args());
    }

    /**
     * Ajoute une condition WHERE reliée aux précédentes par `OR`.
     * Mêmes formes que `where()`. Si appelé en premier (sans `where()`
     * préalable), comporte comme `where()` (le connecteur n'a pas d'effet
     * sur la première clause).
     *
     * pas de parenthèses auto. L'ordre d'évaluation suit le SQL
     * brut produit (= AND a plus de priorité que OR côté PG). Pour des
     * conditions complexes, passer par SQL brut PDO.
     */
    public function orWhere(string $column, mixed $opOrValue, mixed $value = null): self
    {
        return $this->addWhere('OR', $column, $opOrValue, $value, func_num_args());
    }

    /**
     * Filtre sur chemin JSON public `field.path.to.scalar`.
     *
     * Le SDK cible le support serveur existant `json #>> text[]` et compare le
     * résultat texte : `processor_response.response_code = '00'` devient
     * `(processor_response #>> ARRAY['response_code']::text[]) = ?`.
     *
     * Deux formes :
     *
     *   ->whereJson('processor_response.response_code', '00')
     *   ->whereJson('processor_response.response_code', '!=', '05')
     *
     * Égalité texte seulement (`=`/`!=`), pas de comparaison numérique typée.
     * Chemin : `champ.segment[.segment…]`, segments `[A-Za-z0-9_-]+`. Valeur
     * envoyée en texte : string telle quelle, int en décimal, bool en
     * `true`/`false`, float fini en JSON court (`1.0` garde son `.0`).
     * null, tableaux, NaN et infinis refusés avant tout SQL.
     */
    public function whereJson(string $path, mixed $opOrValue, mixed $value = null): self
    {
        return $this->addJsonWhere('AND', $path, $opOrValue, $value, func_num_args());
    }

    /**
     * Variante OR de `whereJson()`.
     */
    public function orWhereJson(string $path, mixed $opOrValue, mixed $value = null): self
    {
        return $this->addJsonWhere('OR', $path, $opOrValue, $value, func_num_args());
    }

    /**
     * Autorise explicitement un UPDATE/DELETE sans prédicat.
     *
     * Le builder PHP est mutable : cet opt-in reste actif sur cette instance.
     * Les filtres déjà présents, ou ajoutés ensuite, restent appliqués.
     */
    public function allRows(): self
    {
        $this->allRows = true;
        return $this;
    }

    private function addWhere(
        string $connector,
        string $column,
        mixed $opOrValue,
        mixed $value,
        int $argCount,
    ): self {
        if (!self::isValidIdent($column)) {
            throw new \InvalidArgumentException("invalid column name `{$column}`");
        }
        // Détecte la forme à 2 args : where(col, value).
        if ($value === null && $argCount === 2) {
            $op = '=';
            $val = $opOrValue;
        } else {
            $op = (string) $opOrValue;
            $val = $value;
        }
        $allowed = ['=', '!=', '<', '<=', '>', '>='];
        if (!in_array($op, $allowed, true)) {
            throw new \InvalidArgumentException(
                "operator `{$op}` not supported (allowed: " . implode(', ', $allowed) . ')'
            );
        }
        if ($val === null) {
            // `col = NULL` never matches in SQL: compare with IS [NOT] NULL.
            if ($op !== '=' && $op !== '!=') {
                throw new \InvalidArgumentException("operator `{$op}` cannot compare with null");
            }
            $this->wheres[] = [
                'expr' => self::ident($column),
                'op' => $op === '=' ? 'IS NULL' : 'IS NOT NULL',
                'value' => null,
                'connector' => $connector,
                'bind' => false,
            ];
            return $this;
        }
        $this->wheres[] = [
            'expr' => self::ident($column),
            'op' => $op,
            'value' => $val,
            'connector' => $connector,
        ];
        return $this;
    }

    private function addJsonWhere(
        string $connector,
        string $path,
        mixed $opOrValue,
        mixed $value,
        int $argCount,
    ): self {
        if ($argCount === 2) {
            $op = '=';
            $val = $opOrValue;
        } else {
            if (!is_string($opOrValue)) {
                throw new \InvalidArgumentException('whereJson operator must be a string (`=` or `!=`)');
            }
            $op = $opOrValue;
            $val = $value;
        }
        $allowed = ['=', '!='];
        if (!in_array($op, $allowed, true)) {
            throw new \InvalidArgumentException(
                "whereJson operator `{$op}` not supported (allowed: " . implode(', ', $allowed) . ')'
            );
        }
        $this->wheres[] = [
            'expr' => $this->jsonPathTextExpression($path),
            'op' => $op,
            'value' => self::jsonComparableToText($val),
            'connector' => $connector,
        ];
        return $this;
    }

    /**
     * Temporal `FOR SYSTEM_TIME AS OF '<ts>'` : lit l'état de
     * l'entité à l'instant `$ts`. Format accepté : ISO-8601 ou
     * `YYYY-MM-DD HH:MM:SS[.fff]` (cf. temporal-mvcc.md).
     *
     * Mutuellement exclusif avec `history()`.
     */
    public function asOf(string|\DateTimeInterface $timestamp): self
    {
        if ($this->temporalBetweenFrom !== null) {
            throw new \LogicException('cannot combine asOf() and history() — use one or the other');
        }
        $this->temporalAsOf = self::normalizeTimestamp($timestamp);
        return $this;
    }

    /**
     * Temporal `FOR SYSTEM_TIME BETWEEN '<from>' AND '<to>'` :
     * retourne toutes les versions tombant dans la fenêtre `[from, to]`
     * (inclusif). Une row peut apparaître N fois si elle a N versions.
     *
     * Mutuellement exclusif avec `asOf()`.
     */
    public function history(string|\DateTimeInterface $from, string|\DateTimeInterface $to): self
    {
        if ($this->temporalAsOf !== null) {
            throw new \LogicException('cannot combine asOf() and history() — use one or the other');
        }
        $this->temporalBetweenFrom = self::normalizeTimestamp($from);
        $this->temporalBetweenTo = self::normalizeTimestamp($to);
        return $this;
    }

    /**
     * Historique d'un champ via SQL temporal `BETWEEN`.
     *
     * Retourne les versions visibles pour le champ demandé, projetées avec
     * la primary key. Les `where()` déjà posés sont conservés pour cibler
     * une ligne ou un sous-ensemble ; `select()`/`orderBy()`/`limit()` du
     * builder courant sont ignorés pour ne pas tronquer l'historique par
     * accident.
     *
     * Le SQL temporal ne renvoie pas de timestamp de version : le résultat
     * contient les valeurs historiques dans l'ordre fourni par le serveur,
     * qui n'est pas un ordre chronologique garanti.
     *
     * Défauts : `from` = `1970-01-01 00:00:00`, `to` = maintenant (UTC).
     * Avec une limite `max_temporal_window_ms` active (session ou serveur),
     * la fenêtre par défaut est refusée en `54000` : passer `from` et `to`.
     *
     * @return array<int, array<string, mixed>>
     */
    public function fieldHistory(
        string $field,
        string|\DateTimeInterface|null $from = null,
        string|\DateTimeInterface|null $to = null,
    ): array
    {
        if (!self::isValidIdent($field)) {
            throw new \InvalidArgumentException("invalid column name `{$field}`");
        }

        $clone = new self($this->connection, $this->entity, $this->primaryKey);
        $clone->wheres = $this->wheres;
        $clone->select = $field === $this->primaryKey
            ? [$this->primaryKey]
            : [$this->primaryKey, $field];
        $clone->history(
            $from === null ? '1970-01-01 00:00:00' : $from,
            $to === null ? new \DateTimeImmutable('now', new \DateTimeZone('UTC')) : $to,
        );

        return $clone->get();
    }

    /**
     * `ORDER BY col [ASC|DESC] [NULLS FIRST|LAST]`. Multi-clé en
     * chaînant : `->orderBy('country')->orderBy('age', 'DESC')`.
     *
     * `$direction` : `'ASC'` (défaut) ou `'DESC'`. `$nulls` : `null`
     * (défaut PG-aligned : LAST en ASC, FIRST en DESC), `'FIRST'`, ou
     * `'LAST'`.
     */
    public function orderBy(string $column, string $direction = 'ASC', ?string $nulls = null): self
    {
        if (!self::isValidIdent($column)) {
            throw new \InvalidArgumentException("invalid column name `{$column}`");
        }
        $dir = strtoupper($direction);
        if (!in_array($dir, ['ASC', 'DESC'], true)) {
            throw new \InvalidArgumentException(
                "orderBy direction must be ASC or DESC, got `{$direction}`"
            );
        }
        $nullsClause = '';
        if ($nulls !== null) {
            $upper = strtoupper($nulls);
            if (!in_array($upper, ['FIRST', 'LAST'], true)) {
                throw new \InvalidArgumentException(
                    "orderBy nulls must be FIRST or LAST, got `{$nulls}`"
                );
            }
            $nullsClause = " NULLS {$upper}";
        }
        $this->orderBy[] = ['column' => $column, 'dir' => $dir, 'nulls' => $nullsClause];
        return $this;
    }

    /**
     * `LIMIT N [OFFSET M]`. `$offset = 0` (défaut) = pas de skip.
     */
    public function limit(int $count, int $offset = 0): self
    {
        if ($count < 0) {
            throw new \InvalidArgumentException("limit must be >= 0, got {$count}");
        }
        if ($offset < 0) {
            throw new \InvalidArgumentException("offset must be >= 0, got {$offset}");
        }
        $this->limit = $count;
        $this->offset = $offset;
        return $this;
    }

    /**
     * `GROUP BY col1, col2, ...`. Au moins une colonne.
     * seuls les identifiants de colonnes acceptés (pas d'expression).
     */
    public function groupBy(string ...$columns): self
    {
        if ($columns === []) {
            throw new \InvalidArgumentException('groupBy() requires at least one column');
        }
        foreach ($columns as $col) {
            if (!self::isValidIdent($col)) {
                throw new \InvalidArgumentException("invalid column name `{$col}`");
            }
        }
        $this->groupBy = $columns;
        return $this;
    }

    /**
     * `HAVING <expr> <op> <value>` : filtre post-aggregate.
     *
     * `$expression` est interpolé tel quel — peut être :
     * - le nom d'un field `GROUP BY` : `->having('country', '=', 'FR')`
     * - un appel d'agg direct : `->having('COUNT(*)', '>', 5)`,
     *   `->having('MIN(age)', '>', 18)`
     * - un alias d'agg défini par le `SELECT` (`->having('n', '>', 5)`) —
     *    **note** : créer un alias d'agg via le Builder n'est pas
     *   encore exposé (`select('COUNT(*) AS n')` est refusé par
     *   `isValidIdent`). Pour cette forme, passer pour l'instant par
     *   l'agg direct ci-dessus ou par SQL brut PDO.
     *
     * SÉCURITÉ : la valeur `$value` passe systématiquement en paramètre
     * bindé PDO (= safe, pas d'injection). L'inférence côté serveur
     * résout le type depuis l'alias d'agg (`COUNT(*)` →
     * INT8, etc.), donc pas besoin d'interpolation côté SDK.
     *
     * `$expression` n'est jamais paramétré côté SQL ; **ne JAMAIS y
     * passer une valeur d'origine utilisateur final**. Le validator
     * `isValidHavingExpression` refuse tout ce qui n'est pas un
     * identifier nu ou un agg simple `COUNT(*) | COUNT|MIN|MAX(<ident>)`.
     */
    public function having(string $expression, string $op, mixed $value): self
    {
        if (!self::isValidHavingExpression($expression)) {
            throw new \InvalidArgumentException(
                "invalid HAVING expression `{$expression}` — must be a column name or simple agg call"
            );
        }
        $allowed = ['=', '!=', '<', '<=', '>', '>='];
        if (!in_array($op, $allowed, true)) {
            throw new \InvalidArgumentException(
                "having operator `{$op}` not supported (allowed: " . implode(', ', $allowed) . ')'
            );
        }
        $this->havings[] = ['expr' => $expression, 'op' => $op, 'value' => $value];
        return $this;
    }

    /**
     * Convenience : retrouve la ligne par sa primary key. Renvoie `null`
     * si introuvable.
     *
     * **Important** : `find()` ignore les clauses qui n'ont pas de sens
     * pour une lookup PK (`limit`, `offset`, `groupBy`, `having`,
     * `orderBy`, `distinct`, `selectAgg`) : sinon un `->limit(0)->find('x')`
     * retournerait faussement `null`. Il garde `select(...)`, l'état
     * temporel (`asOf` / `history`) et les filtres `where()` /
     * `orWhere()`, combinés avec la clé :
     * `SELECT [cols] FROM t [FOR SYSTEM_TIME ...] WHERE (<filtres>) AND <pk> = ?`.
     * `->where('tenant_id', $t)->find($id)` ne renvoie donc jamais la ligne
     * d'un autre tenant.
     *
     * @return array<string, mixed>|null
     */
    public function find(mixed $primaryKeyValue): ?array
    {
        $clone = new self($this->connection, $this->entity, $this->primaryKey);
        $clone->select = $this->select;
        $clone->temporalAsOf = $this->temporalAsOf;
        $clone->temporalBetweenFrom = $this->temporalBetweenFrom;
        $clone->temporalBetweenTo = $this->temporalBetweenTo;
        $clone->wheres = $this->wheres;
        $clone->primaryKeyFilter = [$primaryKeyValue];
        $rows = $clone->get();
        return $rows[0] ?? null;
    }

    /**
     * Exécute le SELECT et renvoie toutes les lignes matchées.
     *
     * @return array<int, array<string, mixed>>
     */
    public function get(): array
    {
        [$sql, $params] = $this->buildSelect();
        return $this->connection->query($sql, $params);
    }

    /**
     * `EXPLAIN <stmt>` qui prédit le coût d'exécution du
     * SELECT courant sans l'exécuter.
     *
     * Côté wire, EXPLAIN retourne des rows clé-valeur `(metric, value)` ;
     * on les reformate ici en map associative directement utilisable.
     * Pour un objet typé, utiliser `plan()`.
     *
     *   ['plan_kind', 'rows_scanned', 'rows_returned',
     *    'bytes_read', 'duration_ms', 'cloud_cost_usd', 'confidence']
     *
     * @return array<string, string>
     */
    public function explain(): array
    {
        return $this->plan()->toArray();
    }

    /**
     * `EXPLAIN <stmt>` parse en `EstimatedPlan` fortement typé.
     */
    public function plan(): EstimatedPlan
    {
        [$sql, $params] = $this->buildSelect();
        $rows = $this->connection->query("EXPLAIN {$sql}", $params);
        return EstimatedPlan::fromExplainRows($rows);
    }

    /**
     * agg `COUNT(*)` ou `COUNT(col)` exécuté
     * immédiatement. `$column = null` (défaut) = `COUNT(*)`.
     *
     * Respecte les WHERE / temporal accumulés mais ignore `select()`,
     * `orderBy()`, `limit()`, `groupBy()` (= compte global).
     */
    public function count(?string $column = null): int
    {
        if ($column !== null && !self::isValidIdent($column)) {
            throw new \InvalidArgumentException("invalid column name `{$column}`");
        }
        $expr = $column === null ? 'COUNT(*) AS c' : 'COUNT(' . self::ident($column) . ') AS c';
        return (int) $this->aggregateScalar($expr);
    }

    /**
     * `MIN(col)` immédiat.
     */
    public function min(string $column): mixed
    {
        if (!self::isValidIdent($column)) {
            throw new \InvalidArgumentException("invalid column name `{$column}`");
        }
        return $this->aggregateScalar('MIN(' . self::ident($column) . ') AS v');
    }

    /**
     * `MAX(col)` immédiat.
     */
    public function max(string $column): mixed
    {
        if (!self::isValidIdent($column)) {
            throw new \InvalidArgumentException("invalid column name `{$column}`");
        }
        return $this->aggregateScalar('MAX(' . self::ident($column) . ') AS v');
    }

    /**
     * INSERT d'une ligne. Renvoie le nombre de lignes insérées (1 si OK).
     *
     * @param array<string, mixed> $row
     */
    public function insert(array $row): int
    {
        $this->assertInsertAllowed();
        if ($row === []) {
            throw new \InvalidArgumentException('insert(): empty row');
        }
        foreach (array_keys($row) as $col) {
            if (!self::isValidIdent($col)) {
                throw new \InvalidArgumentException("invalid column name `{$col}`");
            }
        }
        $cols = array_keys($row);
        $placeholders = array_fill(0, count($row), '?');
        $params = array_values($row);
        $sql = sprintf(
            'INSERT INTO %s (%s) VALUES (%s)',
            self::ident($this->entity),
            implode(', ', array_map(self::ident(...), $cols)),
            implode(', ', $placeholders),
        );
        return $this->connection->execute($sql, $params);
    }

    /**
     * UPDATE des lignes matchées par le WHERE courant. Sans WHERE, exige
     * `allRows()` pour prévenir une mutation globale accidentelle. Renvoie
     * le nombre de lignes affectées.
     *
     * @param array<string, mixed> $row
     */
    public function update(array $row): int
    {
        $this->assertMutationAllowed('update');
        if ($row === []) {
            throw new \InvalidArgumentException('update(): empty row');
        }
        foreach (array_keys($row) as $col) {
            if (!self::isValidIdent($col)) {
                throw new \InvalidArgumentException("invalid column name `{$col}`");
            }
        }
        $params = [];
        $sets = [];
        foreach ($row as $col => $value) {
            $sets[] = sprintf('%s = ?', self::ident((string) $col));
            $params[] = $value;
        }
        [$whereSql, $whereParams] = $this->compileWheres();
        foreach ($whereParams as $p) {
            $params[] = $p;
        }
        $sql = sprintf(
            'UPDATE %s SET %s%s',
            self::ident($this->entity),
            implode(', ', $sets),
            $whereSql === '' ? '' : ' WHERE ' . $whereSql,
        );
        return $this->connection->execute($sql, $params);
    }

    /**
     * DELETE des lignes matchées par le WHERE courant. Sans WHERE, exige
     * `allRows()` pour prévenir une mutation globale accidentelle. Renvoie
     * le nombre de lignes affectées.
     */
    public function delete(): int
    {
        $this->assertMutationAllowed('delete');
        [$whereSql, $params] = $this->compileWheres();
        $sql = sprintf(
            'DELETE FROM %s%s',
            self::ident($this->entity),
            $whereSql === '' ? '' : ' WHERE ' . $whereSql,
        );
        return $this->connection->execute($sql, $params);
    }

    private function assertMutationAllowed(string $operation): void
    {
        if ($this->temporalAsOf !== null || $this->temporalBetweenFrom !== null) {
            throw new \LogicException('temporal builders cannot perform mutations');
        }
        if ($this->hasReadOnlyClauses()) {
            throw new \LogicException(
                "{$operation} cannot use select, distinct, aggregate, group, having, order, or limit clauses"
            );
        }
        if ($this->wheres === [] && !$this->allRows) {
            throw new \LogicException(
                "{$operation} requires a predicate or explicit allRows()"
            );
        }
    }

    private function assertInsertAllowed(): void
    {
        if (
            $this->wheres !== []
            || $this->allRows
            || $this->temporalAsOf !== null
            || $this->temporalBetweenFrom !== null
            || $this->hasReadOnlyClauses()
        ) {
            throw new \LogicException('insert cannot use predicates, allRows(), temporal, or read clauses');
        }
    }

    private function hasReadOnlyClauses(): bool
    {
        return $this->select !== []
            || $this->selectAggs !== []
            || $this->distinct
            || $this->groupBy !== []
            || $this->havings !== []
            || $this->orderBy !== []
            || $this->limit !== null
            || $this->offset !== null;
    }

    /**
     * `REVERT FROM <entity> [WHERE actor = '<a>'] BETWEEN '<from>' AND '<to>'`.
     * Annule toutes les writes de l'entité tombant dans la fenêtre,
     * optionnellement filtrées par `actor`. Permission RBAC distincte
     * de Write.
     *
     * `$actor = null` revert TOUTES les writes de la fenêtre (admin only).
     *
     * **pas de placeholder côté REVERT** : `Plan::Revert`
     * n'expose pas de paramètres bindables (cf. `max_parameter_index`
     * dans postgres.rs). On interpole donc l'actor comme literal SQL
     * quoté après échappement standard (doublage `'`). Le format des
     * bornes temporelles est `YYYY-MM-DD HH:MM:SS[.fff]` ou ISO-8601 —
     * pas de date-only.
     *
     * Retourne le nombre de versions annulées.
     */
    public function revert(
        ?string $actor,
        string|\DateTimeInterface $from,
        string|\DateTimeInterface $to,
    ): int
    {
        $whereClause = '';
        if ($actor !== null) {
            $whereClause = sprintf(' WHERE actor = %s', $this->quoteStringLiteral($actor));
        }
        $sql = sprintf(
            'REVERT FROM %s%s BETWEEN %s AND %s',
            $this->entity,
            $whereClause,
            $this->quoteTimestamp(self::normalizeTimestamp($from)),
            $this->quoteTimestamp(self::normalizeTimestamp($to)),
        );
        return $this->connection->execute($sql, []);
    }

    /**
     * Compose le SQL et la liste de paramètres pour un SELECT.
     *
     * @return array{0: string, 1: array<int, mixed>}
     */
    private function buildSelect(): array
    {
        $distinct = $this->distinct ? 'DISTINCT ' : '';
        // concatène colonnes simples + agrégations aliasées.
        // Cas dégénéré : ni l'un ni l'autre → `SELECT *`. Sinon on
        // joint les deux listes (`select` d'abord, puis `selectAggs`
        // pour respecter l'ordre intuitif `country, COUNT(*) AS n`).
        $selected = array_map(self::ident(...), $this->select);
        $cols = match (true) {
            $selected === [] && $this->selectAggs === [] => '*',
            $selected === [] => implode(', ', $this->selectAggs),
            $this->selectAggs === [] => implode(', ', $selected),
            default => implode(', ', array_merge($selected, $this->selectAggs)),
        };

        $temporal = '';
        if ($this->temporalAsOf !== null) {
            $temporal = sprintf(
                ' FOR SYSTEM_TIME AS OF %s',
                $this->quoteTimestamp($this->temporalAsOf),
            );
        } elseif ($this->temporalBetweenFrom !== null && $this->temporalBetweenTo !== null) {
            $temporal = sprintf(
                ' FOR SYSTEM_TIME BETWEEN %s AND %s',
                $this->quoteTimestamp($this->temporalBetweenFrom),
                $this->quoteTimestamp($this->temporalBetweenTo),
            );
        }

        [$whereSql, $params] = $this->compileWheres();
        $whereClause = $whereSql === '' ? '' : ' WHERE ' . $whereSql;

        $groupBy = $this->groupBy === []
            ? ''
            : ' GROUP BY ' . implode(', ', array_map(self::ident(...), $this->groupBy));

        [$havingSql, $havingParams] = $this->compileHavings();
        $havingClause = $havingSql === '' ? '' : ' HAVING ' . $havingSql;
        foreach ($havingParams as $p) {
            $params[] = $p;
        }

        $orderBy = '';
        if ($this->orderBy !== []) {
            $parts = [];
            foreach ($this->orderBy as $o) {
                $parts[] = self::ident($o['column']) . " {$o['dir']}{$o['nulls']}";
            }
            $orderBy = ' ORDER BY ' . implode(', ', $parts);
        }

        $limitClause = '';
        if ($this->limit !== null) {
            $limitClause = " LIMIT {$this->limit}";
            if ($this->offset !== null && $this->offset > 0) {
                $limitClause .= " OFFSET {$this->offset}";
            }
        }

        $sql = sprintf(
            'SELECT %s%s FROM %s%s%s%s%s%s%s',
            $distinct,
            $cols,
            self::ident($this->entity),
            $temporal,
            $whereClause,
            $groupBy,
            $havingClause,
            $orderBy,
            $limitClause,
        );
        return [$sql, $params];
    }

    /**
     * Compose la liste des WHERE en SQL paramétré avec des `?` (PDO style).
     * Le premier WHERE n'a pas de connecteur ; les suivants utilisent
     * `AND` ou `OR` selon `where()` vs `orWhere()`.
     *
     * @return array{0: string, 1: array<int, mixed>}
     */
    private function compileWheres(): array
    {
        $sql = '';
        $params = [];
        foreach ($this->wheres as $i => $w) {
            if ($i > 0) {
                $sql .= ' ' . $w['connector'] . ' ';
            }
            if (($w['bind'] ?? true) === false) {
                $sql .= sprintf('%s %s', $w['expr'], $w['op']);
                continue;
            }
            $sql .= sprintf('%s %s ?', $w['expr'], $w['op']);
            $params[] = $w['value'];
        }
        if ($this->primaryKeyFilter !== null) {
            $key = sprintf('%s = ?', self::ident($this->primaryKey));
            $sql = $sql === '' ? $key : "({$sql}) AND {$key}";
            $params[] = $this->primaryKeyFilter[0];
        }
        return [$sql, $params];
    }

    /**
     * Compose la liste des HAVING. L'expression est interpolée telle
     * quelle (= les agg comme `COUNT(*)` sont supportés directement) ;
     * la valeur de comparaison passe en paramètre bindé.
     *
     * **Note** : avant le fix
     * d'inférence côté serveur (`walk_plan_for_inference` ne
     * propageait pas le type d'un alias d'agg vers le param HAVING),
     * on interpolait les valeurs `int`/`float` directement dans le
     * SQL (cast strict = safe). Le serveur sait maintenant inférer
     * `INT8` depuis l'alias d'agg → on peut tout faire en param bindé.
     *
     * @return array{0: string, 1: array<int, mixed>}
     */
    private function compileHavings(): array
    {
        if ($this->havings === []) {
            return ['', []];
        }
        $clauses = [];
        $params = [];
        foreach ($this->havings as $h) {
            $clauses[] = sprintf('%s %s ?', self::havingSql($h['expr']), $h['op']);
            $params[] = $h['value'];
        }
        return [implode(' AND ', $clauses), $params];
    }

    /** HAVING expression with its identifiers quoted (validated shape). */
    private static function havingSql(string $expression): string
    {
        if (self::isValidIdent($expression)) {
            return self::ident($expression);
        }
        return (string) preg_replace_callback(
            '/\\(([a-z_][a-z0-9_]*)\\)/',
            fn (array $m): string => '(' . self::ident($m[1]) . ')',
            $expression,
        );
    }

    /**
     * Helper interne pour count/min/max : exécute un SELECT agg unique,
     * retourne la valeur scalaire de la 1ère colonne de la 1ère row.
     */
    private function aggregateScalar(string $aggExpression): mixed
    {
        $temporal = '';
        if ($this->temporalAsOf !== null) {
            $temporal = sprintf(
                ' FOR SYSTEM_TIME AS OF %s',
                $this->quoteTimestamp($this->temporalAsOf),
            );
        } elseif ($this->temporalBetweenFrom !== null && $this->temporalBetweenTo !== null) {
            $temporal = sprintf(
                ' FOR SYSTEM_TIME BETWEEN %s AND %s',
                $this->quoteTimestamp($this->temporalBetweenFrom),
                $this->quoteTimestamp($this->temporalBetweenTo),
            );
        }
        [$whereSql, $params] = $this->compileWheres();
        $whereClause = $whereSql === '' ? '' : ' WHERE ' . $whereSql;
        $sql = sprintf(
            'SELECT %s FROM %s%s%s',
            $aggExpression,
            self::ident($this->entity),
            $temporal,
            $whereClause,
        );
        $rows = $this->connection->query($sql, $params);
        if ($rows === []) {
            return null;
        }
        $first = $rows[0];
        return reset($first);
    }

    /**
     * Quote un timestamp pour interpolation directe dans le SQL (les
     * clauses temporelles `FOR SYSTEM_TIME` ne sont pas paramétrables
     * côté MiracleDB — les bornes sont parsées avant l'IR). On
     * échappe les `'` par doublage SQL standard.
     */
    private function quoteTimestamp(string $ts): string
    {
        return "'" . str_replace("'", "''", $ts) . "'";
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

    /**
     * Quote une string pour interpolation directe dans le SQL. Utilisé
     * pour les cas où le serveur n'accepte pas de placeholders bindables
     * (`Plan::Revert` notamment). Échappement SQL standard par doublage
     * du `'` — pas d'injection possible tant que l'appelant utilise
     * cette fonction au lieu de concaténer.
     */
    private function quoteStringLiteral(string $s): string
    {
        return "'" . str_replace("'", "''", $s) . "'";
    }

    private function jsonPathTextExpression(string $path): string
    {
        $segments = explode('.', $path);
        if (count($segments) < 2) {
            throw new \InvalidArgumentException(
                "whereJson path `{$path}` must be `json_field.path` with at least one JSON segment"
            );
        }
        $field = array_shift($segments);
        if (!is_string($field) || !self::isValidIdent($field)) {
            throw new \InvalidArgumentException("invalid JSON field name `{$field}`");
        }
        foreach ($segments as $segment) {
            if (!self::isValidJsonPathSegment($segment)) {
                throw new \InvalidArgumentException(
                    "invalid JSON path segment `{$segment}` in `{$path}`"
                );
            }
        }
        $quoted = array_map(fn (string $segment): string => $this->quoteStringLiteral($segment), $segments);
        return sprintf('(%s #>> ARRAY[%s]::text[])', self::ident($field), implode(',', $quoted));
    }

    private static function jsonComparableToText(mixed $value): string
    {
        if (is_string($value)) {
            return $value;
        }
        if (is_int($value)) {
            return (string) $value;
        }
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        if (is_float($value)) {
            if (!is_finite($value)) {
                throw new \InvalidArgumentException('whereJson value must be a finite scalar');
            }
            $encoded = json_encode($value, JSON_PRESERVE_ZERO_FRACTION);
            if (!is_string($encoded)) {
                throw new \InvalidArgumentException('whereJson float value could not be encoded');
            }
            return $encoded;
        }
        if ($value instanceof \Stringable) {
            return (string) $value;
        }
        throw new \InvalidArgumentException(
            'whereJson value must be string, int, float, bool, or Stringable; null/array/object are not supported'
        );
    }

    /**
     * snake_case lowercase identifiers seulement. Empêche l'injection via
     * le nom de table ou de colonne (les noms ne sont pas paramétrables côté
     * SQL, ils sont interpolés en clair — donc la validation est critique).
     */
    /**
     * Double-quoted identifier. Names are validated by `isValidIdent`
     * (lowercase snake_case, no quote), so quoting never changes the name;
     * it keeps names such as `user` or `current_user` from being read as
     * SQL session functions.
     */
    private static function ident(string $name): string
    {
        return '"' . $name . '"';
    }

    private static function isValidIdent(string $name): bool
    {
        return $name !== '' && (bool) preg_match('/\A[a-z_][a-z0-9_]*\z/', $name);
    }

    private static function isValidJsonPathSegment(string $segment): bool
    {
        return $segment !== '' && (bool) preg_match('/\A[A-Za-z0-9_-]+\z/', $segment);
    }

    /**
     * Valide une expression HAVING : doit être (a) un identifier nu
     * (= alias ou nom de field GROUP BY) ou (b) un appel d'agrégat simple
     * `COUNT(*)`, ou `<agg>(col)` pour COUNT/MIN/MAX/SUM/AVG et les stats
     * VAR_POP/VAR_SAMP/VARIANCE/STDDEV_POP/STDDEV_SAMP/STDDEV. Tout le
     * reste est refusé pour empêcher l'injection via une expression
     * arbitraire.
     *
     * **Note** : seul `COUNT` accepte l'argument `*` côté serveur ;
     * `<agg>(*)` pour les autres est refusé par le parser SQL en amont,
     * donc on le refuse dès le SDK pour une erreur plus claire et plus tôt.
     */
    private static function isValidHavingExpression(string $expr): bool
    {
        if (self::isValidIdent($expr)) {
            return true;
        }
        // Un seul groupe ancré `\A...\z` (= plus lisible et moins fragile
        // qu'une alternance d'ancres répétées, vu que c'est une barrière
        // anti-injection) : soit COUNT(*) (seule wildcard valide), soit
        // <agg>(col) typé (stats VAR_*/STDDEV_* ajoutés).
        return (bool) preg_match(
            '/\A(?:COUNT\(\*\)|'
            . '(?:COUNT|MIN|MAX|SUM|AVG|VAR_POP|VAR_SAMP|VARIANCE|STDDEV_POP|STDDEV_SAMP|STDDEV)'
            . '\([a-z_][a-z0-9_]*\))\z/i',
            $expr
        );
    }
}
