<?php

declare(strict_types=1);

namespace MiracleDB;

/**
 * Handle returned by `listen()`. `unsubscribe()` removes the callback and,
 * once no callback is left on the channel, sends `UNLISTEN channel`.
 * Calling it again does nothing.
 */
final class Subscription
{
    private bool $active = true;

    /** @param \Closure(self): void $unsubscribe */
    public function __construct(
        public readonly string $channel,
        private readonly \Closure $unsubscribe,
    ) {
    }

    /**
     * Over a connection that is gone the subscription simply ends. While a
     * `queryEach()` / `copyTo()` callback runs on the connection this is
     * refused (`LogicException`) and the subscription stays active.
     */
    public function unsubscribe(): void
    {
        if (!$this->active) {
            return;
        }
        ($this->unsubscribe)($this);
        $this->active = false;
    }

    public function isActive(): bool
    {
        return $this->active;
    }
}
