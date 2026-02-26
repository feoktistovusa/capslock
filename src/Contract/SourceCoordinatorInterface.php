<?php

declare(strict_types=1);

namespace App\Contract;

interface SourceCoordinatorInterface
{
    /**
     * Attempts to acquire an exclusive lock for the given source.
     * Implementations should use a TTL or heartbeat mechanism to prevent
     * deadlocks from crashed processes.
     *
     * @return bool true if the lock was acquired, false if another instance holds it
     */
    public function acquire(string $sourceName): bool;

    public function release(string $sourceName): void;

    public function waitForRateLimit(string $sourceName): void;

    public function recordRequest(string $sourceName): void;
}
