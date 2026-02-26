<?php

declare(strict_types=1);

namespace App\Contract;

use App\DTO\Event;
use App\Exception\EventSourceException;

interface EventSourceInterface
{
    public function getName(): string;

    /**
     * @return Event[]
     * @throws EventSourceException
     */
    public function fetchEvents(int $lastEventId): array;
}
