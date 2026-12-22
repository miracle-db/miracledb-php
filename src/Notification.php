<?php

declare(strict_types=1);

namespace MiracleDB;

/** A notification received on a channel `listen()`ed to. */
final class Notification
{
    public function __construct(
        public readonly string $channel,
        public readonly string $payload,
        /** Process id of the notifying session. */
        public readonly int $pid,
    ) {
    }
}
