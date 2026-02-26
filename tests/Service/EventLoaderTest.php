<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Contract\EventSourceInterface;
use App\Contract\EventStorageInterface;
use App\Contract\SourceCoordinatorInterface;
use App\DTO\Event;
use App\Exception\EventSourceException;
use App\Service\EventLoader;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class EventLoaderTest extends TestCase
{
    private EventSourceInterface&MockObject $source;
    private EventStorageInterface&MockObject $storage;
    private SourceCoordinatorInterface&MockObject $coordinator;
    private LoggerInterface&MockObject $logger;

    protected function setUp(): void
    {
        $this->source = $this->createMock(EventSourceInterface::class);
        $this->storage = $this->createMock(EventStorageInterface::class);
        $this->coordinator = $this->createMock(SourceCoordinatorInterface::class);
        $this->logger = $this->createMock(LoggerInterface::class);

        $this->source->method('getName')->willReturn('test-source');
        $this->coordinator->method('acquire')->willReturn(true);
    }

    public function testFetchesAndSavesEvents(): void
    {
        $events = [
            new Event(1, ['key' => 'value1']),
            new Event(2, ['key' => 'value2']),
        ];

        $this->storage->method('getLastEventId')->with('test-source')->willReturn(0);
        $this->source->expects($this->once())->method('fetchEvents')->with(0)->willReturn($events);
        $this->storage->expects($this->once())->method('saveEvents')->with('test-source', $events);

        $this->createLoader()->tick();
    }

    public function testSkipsLockedSource(): void
    {
        $this->coordinator = $this->createMock(SourceCoordinatorInterface::class);
        $this->coordinator->method('acquire')->willReturn(false);

        $this->source->expects($this->never())->method('fetchEvents');
        $this->storage->expects($this->never())->method('saveEvents');

        $this->createLoader()->tick();
    }

    public function testHandlesSourceException(): void
    {
        $this->storage->method('getLastEventId')->willReturn(0);
        $this->source->method('fetchEvents')->willThrowException(new EventSourceException('Connection refused'));

        $this->logger->expects($this->once())
            ->method('error')
            ->with(
                $this->stringContains('Event source unavailable'),
                $this->callback(fn(array $ctx) =>
                    $ctx['source'] === 'test-source'
                    && $ctx['exception'] instanceof EventSourceException
                )
            );
        $this->storage->expects($this->never())->method('saveEvents');

        $this->createLoader()->tick();
    }

    public function testRecordsRequestOnSuccess(): void
    {
        $this->storage->method('getLastEventId')->willReturn(0);
        $this->source->method('fetchEvents')->willReturn([new Event(1, [])]);

        $this->coordinator->expects($this->once())->method('recordRequest')->with('test-source');

        $this->createLoader()->tick();
    }

    public function testRecordsRequestEvenOnFailure(): void
    {
        $this->storage->method('getLastEventId')->willReturn(0);
        $this->source->method('fetchEvents')->willThrowException(new EventSourceException('Timeout'));

        $this->coordinator->expects($this->once())->method('recordRequest')->with('test-source');

        $this->createLoader()->tick();
    }

    public function testSkipsStorageForEmptyResults(): void
    {
        $this->storage->method('getLastEventId')->willReturn(100);
        $this->source->method('fetchEvents')->with(100)->willReturn([]);

        $this->storage->expects($this->never())->method('saveEvents');

        $this->createLoader()->tick();
    }

    public function testCallsRateLimitBeforeFetch(): void
    {
        $callOrder = [];

        $this->coordinator->expects($this->once())
            ->method('waitForRateLimit')
            ->with('test-source')
            ->willReturnCallback(function () use (&$callOrder) {
                $callOrder[] = 'waitForRateLimit';
            });

        $this->storage->method('getLastEventId')->willReturn(0);

        $this->source->expects($this->once())
            ->method('fetchEvents')
            ->willReturnCallback(function () use (&$callOrder) {
                $callOrder[] = 'fetchEvents';
                return [];
            });

        $this->createLoader()->tick();

        $this->assertSame(['waitForRateLimit', 'fetchEvents'], $callOrder);
    }

    public function testProcessesAllSourcesInSingleTick(): void
    {
        $sourceA = $this->createMock(EventSourceInterface::class);
        $sourceA->method('getName')->willReturn('source-a');

        $sourceB = $this->createMock(EventSourceInterface::class);
        $sourceB->method('getName')->willReturn('source-b');

        $this->storage->method('getLastEventId')->willReturn(0);
        $sourceA->expects($this->once())->method('fetchEvents')->with(0)->willReturn([]);
        $sourceB->expects($this->once())->method('fetchEvents')->with(0)->willReturn([]);

        $loader = new EventLoader(
            [$sourceA, $sourceB],
            $this->storage,
            $this->coordinator,
            $this->logger,
        );

        $loader->tick();
    }

    public function testReleasesLockOnSuccess(): void
    {
        $this->storage->method('getLastEventId')->willReturn(0);
        $this->source->method('fetchEvents')->willReturn([new Event(1, [])]);

        $this->coordinator->expects($this->once())->method('release')->with('test-source');

        $this->createLoader()->tick();
    }

    public function testReleasesLockAfterException(): void
    {
        $this->storage->method('getLastEventId')->willReturn(0);
        $this->source->method('fetchEvents')->willThrowException(new EventSourceException('Error'));

        $this->coordinator->expects($this->once())->method('release')->with('test-source');

        $this->createLoader()->tick();
    }

    public function testPassesLastEventIdFromStorage(): void
    {
        $this->storage->method('getLastEventId')->with('test-source')->willReturn(500);
        $this->source->expects($this->once())->method('fetchEvents')->with(500)->willReturn([]);

        $this->createLoader()->tick();
    }

    public function testRunProcessesSourcesUntilStopped(): void
    {
        $callCount = 0;
        $this->storage->method('getLastEventId')->willReturn(0);

        $loader = $this->createLoader();

        $this->source->method('fetchEvents')->willReturnCallback(
            function () use (&$callCount, $loader): array {
                $callCount++;
                if ($callCount >= 3) {
                    $loader->stop();
                }
                return [];
            }
        );

        $loader->run();

        $this->assertSame(3, $callCount);
    }

    public function testContinuesProcessingAfterOneSourceFails(): void
    {
        $sourceA = $this->createMock(EventSourceInterface::class);
        $sourceA->method('getName')->willReturn('source-a');
        $sourceA->method('fetchEvents')->willThrowException(new EventSourceException('Down'));

        $sourceB = $this->createMock(EventSourceInterface::class);
        $sourceB->method('getName')->willReturn('source-b');
        $sourceB->expects($this->once())->method('fetchEvents')->with(0)->willReturn([]);

        $this->storage->method('getLastEventId')->willReturn(0);

        $loader = new EventLoader(
            [$sourceA, $sourceB],
            $this->storage,
            $this->coordinator,
            $this->logger,
        );

        $loader->tick();
    }

    public function testEachSourceReceivesItsOwnLastEventId(): void
    {
        $sourceA = $this->createMock(EventSourceInterface::class);
        $sourceA->method('getName')->willReturn('source-a');

        $sourceB = $this->createMock(EventSourceInterface::class);
        $sourceB->method('getName')->willReturn('source-b');

        $this->storage->method('getLastEventId')->willReturnMap([
            ['source-a', 42],
            ['source-b', 99],
        ]);

        $sourceA->expects($this->once())->method('fetchEvents')->with(42)->willReturn([]);
        $sourceB->expects($this->once())->method('fetchEvents')->with(99)->willReturn([]);

        $loader = new EventLoader(
            [$sourceA, $sourceB],
            $this->storage,
            $this->coordinator,
            $this->logger,
        );

        $loader->tick();
    }

    public function testTickReturnsTrueWhenSourceProcessed(): void
    {
        $this->storage->method('getLastEventId')->willReturn(0);
        $this->source->method('fetchEvents')->willReturn([]);

        $this->assertTrue($this->createLoader()->tick());
    }

    public function testTickReturnsFalseWhenAllSourcesLocked(): void
    {
        $this->coordinator = $this->createMock(SourceCoordinatorInterface::class);
        $this->coordinator->method('acquire')->willReturn(false);

        $this->assertFalse($this->createLoader()->tick());
    }

    public function testContinuesFetchingWhenBatchIsFull(): void
    {
        $firstBatch = array_map(
            fn(int $i) => new Event($i, []),
            range(1, EventLoader::BATCH_SIZE)
        );
        $secondBatch = [new Event(EventLoader::BATCH_SIZE + 1, [])];

        $this->storage->method('getLastEventId')
            ->with('test-source')
            ->willReturnOnConsecutiveCalls(0, EventLoader::BATCH_SIZE);

        $this->source->expects($this->exactly(2))
            ->method('fetchEvents')
            ->willReturnOnConsecutiveCalls($firstBatch, $secondBatch);

        $this->storage->expects($this->exactly(2))
            ->method('saveEvents');

        $this->coordinator->expects($this->exactly(2))
            ->method('waitForRateLimit');

        $this->coordinator->expects($this->exactly(2))
            ->method('recordRequest');

        $this->createLoader()->tick();
    }

    public function testStopsFetchingWhenBatchIsNotFull(): void
    {
        $events = array_map(
            fn(int $i) => new Event($i, []),
            range(1, 500)
        );

        $this->storage->method('getLastEventId')->willReturn(0);
        $this->source->expects($this->once())
            ->method('fetchEvents')
            ->willReturn($events);

        $this->createLoader()->tick();
    }

    private function createLoader(): EventLoader
    {
        return new EventLoader(
            [$this->source],
            $this->storage,
            $this->coordinator,
            $this->logger,
        );
    }
}
