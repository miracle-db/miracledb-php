<?php

declare(strict_types=1);

namespace MiracleDB;

/**
 * Options of `MiracleDB::transaction()`: isolation level, read-only mode and
 * retries on serialization failures (`40001`) and deadlocks (`40P01`).
 *
 *   $db->transaction($callback, new TransactionOptions(
 *       isolation: TransactionOptions::SERIALIZABLE,
 *       readOnly: false,
 *       retries: 3,
 *   ));
 *   $db->transaction($callback, ['isolation' => 'serializable', 'retries' => 3]);
 *
 * The SDK writes the `BEGIN` statement itself from these validated values;
 * nothing from user text is interpolated.
 *
 * With `retries > 0` the callback may run more than once: it must not have
 * side effects outside the database (emails, HTTP calls, files, ...).
 */
final class TransactionOptions
{
    public const READ_COMMITTED = 'read committed';
    public const REPEATABLE_READ = 'repeatable read';
    public const SERIALIZABLE = 'serializable';

    private const ISOLATION_LEVELS = [self::READ_COMMITTED, self::REPEATABLE_READ, self::SERIALIZABLE];

    private const KEYS = ['isolation', 'readOnly', 'retries'];

    /** One of the `*_COMMITTED` / `*_READ` / `SERIALIZABLE` constants, or null for the server default. */
    public readonly ?string $isolation;

    /**
     * @param string|null $isolation `read committed`, `repeatable read` or
     *                               `serializable` (case-insensitive); null:
     *                               server default
     * @param bool        $readOnly  adds `READ ONLY` (writes fail with `25006`)
     * @param int         $retries   extra attempts on `40001` / `40P01`, >= 0
     */
    public function __construct(
        ?string $isolation = null,
        public readonly bool $readOnly = false,
        public readonly int $retries = 0,
    ) {
        if ($isolation !== null) {
            $normalized = strtolower($isolation);
            if (!in_array($normalized, self::ISOLATION_LEVELS, true)) {
                throw new \InvalidArgumentException(
                    'transaction isolation must be one of `read committed`, `repeatable read`, `serializable`, got `'
                    . mb_strimwidth($isolation, 0, 40, '...', 'UTF-8') . '`'
                );
            }
            $isolation = $normalized;
        }
        if ($retries < 0) {
            throw new \InvalidArgumentException("transaction retries must be >= 0, got {$retries}");
        }
        $this->isolation = $isolation;
    }

    /**
     * Accepts an options object, an array with the keys `isolation`,
     * `readOnly` and `retries` (any other key is refused), or null.
     *
     * @param self|array<array-key, mixed>|null $options
     */
    public static function from(self|array|null $options): self
    {
        if ($options instanceof self) {
            return $options;
        }
        if ($options === null || $options === []) {
            return new self();
        }
        foreach (array_keys($options) as $key) {
            if (!in_array($key, self::KEYS, true)) {
                throw new \InvalidArgumentException(
                    'unknown transaction option `' . mb_strimwidth((string) $key, 0, 40, '...', 'UTF-8')
                    . '`; expected isolation, readOnly, retries'
                );
            }
        }
        $isolation = $options['isolation'] ?? null;
        $readOnly = $options['readOnly'] ?? false;
        $retries = $options['retries'] ?? 0;
        if ($isolation !== null && !is_string($isolation)) {
            throw new \InvalidArgumentException('transaction option `isolation` must be a string or null');
        }
        if (!is_bool($readOnly)) {
            throw new \InvalidArgumentException('transaction option `readOnly` must be a bool');
        }
        if (!is_int($retries)) {
            throw new \InvalidArgumentException('transaction option `retries` must be an int');
        }
        return new self($isolation, $readOnly, $retries);
    }

    /**
     * The `BEGIN` statement these options produce.
     *
     * @internal
     */
    public function beginSql(): string
    {
        $sql = 'BEGIN';
        if ($this->isolation !== null) {
            $sql .= ' ISOLATION LEVEL ' . strtoupper($this->isolation);
        }
        if ($this->readOnly) {
            $sql .= ' READ ONLY';
        }
        return $sql;
    }

    /**
     * Upper bound of the wait before retry number `$attempt + 1` (0-based:
     * 0 is the wait after the first failed attempt):
     * `min(200 ms, 10 ms × 2^attempt)`, in microseconds.
     *
     * @internal
     */
    public static function backoffCeilingMicros(int $attempt): int
    {
        if ($attempt < 0) {
            throw new \InvalidArgumentException("retry attempt must be >= 0, got {$attempt}");
        }
        // 10 ms × 2^5 = 320 ms is already above the cap; avoids shifting far.
        return $attempt >= 5 ? 200_000 : min(200_000, 10_000 << $attempt);
    }

    /**
     * Full jitter: a uniform wait between 0 and the ceiling, in microseconds.
     *
     * @internal
     */
    public static function backoffMicros(int $attempt): int
    {
        return random_int(0, self::backoffCeilingMicros($attempt));
    }
}
