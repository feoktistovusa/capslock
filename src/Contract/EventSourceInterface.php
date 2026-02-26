<?php

declare(strict_types=1);

namespace App\Contract;

use App\DTO\Event;
use App\Exception\EventSourceException;

interface EventSourceInterface
{
    public function getName(): string;

    /**
     * @param int $lastEventId Return events with ID strictly greater than this value
     * @return Event[] Up to 1000 events ordered by ID ascending
     * @throws EventSourceException Implementations MUST wrap all transport/protocol
     *         errors in this exception type
     */
    public function fetchEvents(int $lastEventId): array;
}
