<?php

declare(strict_types=1);

namespace App\Service;

use App\Contract\EventLoaderInterface;
use App\Contract\EventSourceInterface;
use App\Contract\EventStorageInterface;
use App\Contract\SourceCoordinatorInterface;
use App\Exception\EventSourceException;
use Psr\Log\LoggerInterface;

final class EventLoader implements EventLoaderInterface
{
    public const int BATCH_SIZE = 1000;

    /** @var EventSourceInterface[] */
    private readonly array $sources;

    private bool $running = true;

    /**
     * @param iterable<EventSourceInterface> $sources
     */
    public function __construct(
        iterable $sources,
        private readonly EventStorageInterface $storage,
        private readonly SourceCoordinatorInterface $coordinator,
        private readonly LoggerInterface $logger,
    ) {
        $this->sources = $sources instanceof \Traversable
            ? iterator_to_array($sources)
            : (array) $sources;
    }

    public function run(): void
    {
        $this->running = true;

        while ($this->running) {
            if (!$this->tick()) {
                usleep(10_000);
            }
        }
    }

    public function stop(): void
    {
        $this->running = false;
    }

    /** @internal Exposed for testing only */
    public function tick(): bool
    {
        $processed = false;

        foreach ($this->sources as $source) {
            if ($this->processSource($source)) {
                $processed = true;
            }
        }

        return $processed;
    }

    private function processSource(EventSourceInterface $source): bool
    {
        $sourceName = $source->getName();

        if (!$this->coordinator->acquire($sourceName)) {
            return false;
        }

        try {
            $this->loadEvents($source);
        } finally {
            $this->coordinator->release($sourceName);
        }

        return true;
    }

    private function loadEvents(EventSourceInterface $source): void
    {
        $sourceName = $source->getName();

        do {
            $this->coordinator->waitForRateLimit($sourceName);
            $lastEventId = $this->storage->getLastEventId($sourceName);

            try {
                $events = $source->fetchEvents($lastEventId);
            } catch (EventSourceException $e) {
                $this->logger->error('Event source unavailable: {source}', [
                    'source' => $sourceName,
                    'exception' => $e,
                ]);
                return;
            } finally {
                $this->coordinator->recordRequest($sourceName);
            }

            if ($events !== []) {
                $this->storage->saveEvents($sourceName, $events);
            }
        } while (count($events) >= self::BATCH_SIZE);
    }
}
