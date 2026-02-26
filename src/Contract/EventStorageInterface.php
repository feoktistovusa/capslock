<?php

declare(strict_types=1);

namespace App\Contract;

use App\DTO\Event;

interface EventStorageInterface
{
    /**
     * Persists events for the given source. Implementations must guarantee that after this method
     * returns, a subsequent getLastEventId() call from any process reflects the saved events.
     *
     * @param Event[] $events
     */
    public function saveEvents(string $sourceName, array $events): void;

    /**
     * @return int The highest event ID stored for this source, or 0 if no events have been stored yet
     */
    public function getLastEventId(string $sourceName): int;
}
