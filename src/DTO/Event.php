<?php

declare(strict_types=1);

namespace App\DTO;

final readonly class Event
{
    public function __construct(
        public int $id,
        public array $data,
    ) {
    }
}
