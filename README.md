# Event Loader

A distributed event loading system that collects events from multiple sources into centralized storage. Supports parallel execution across multiple servers with conflict-free coordination.

## Architecture

The system is built around four interfaces, each owning a single responsibility:

- **EventSourceInterface** retrieves events from a remote source, protocol-agnostic
- **EventStorageInterface** persists events and tracks the last known offset per source
- **SourceCoordinatorInterface** provides distributed locking and rate limiting
- **EventLoaderInterface** orchestrates the loading loop

`EventLoader` is the only concrete implementation. It runs an infinite loop, iterating all sources in round-robin fashion, acquiring a distributed lock before fetching from each source.

## Design Decisions

**`Event::$data` is `array`, not a typed DTO.** The spec requires interfaces to be independent of the protocol or message format. A strongly-typed payload would couple the event structure to a specific schema. Implementations of `EventSourceInterface` handle deserialization and populate the array.

**Coordinator separates locking from rate limiting.** `acquire`/`release` prevent duplicate event fetching across instances. `waitForRateLimit`/`recordRequest` enforce the 200ms inter-request interval per source. These are orthogonal concerns: locking is about mutual exclusion, rate limiting is about throttling. Combining them would violate SRP and make implementations harder to test.

**Pagination: drain the source before moving on.** When a source returns exactly 1000 events (the maximum batch size), the loader continues fetching in a loop until fewer than 1000 events are returned. This maximizes throughput at the cost of strict round-robin fairness when a source has a large backlog. The rate limit is still enforced between each request within the loop.

**Conflict prevention strategy.** A conflict occurs when the same event is transported over the network more than once. Prevention relies on:
1. Distributed lock ensures only one loader instance fetches from a given source at a time
2. `getLastEventId()` reads the latest persisted offset, so each fetch starts exactly where the previous one ended
3. Storage implementations must handle duplicate IDs idempotently as a safety net

**Lock TTL.** The `SourceCoordinatorInterface` documents that implementations should use TTL or heartbeat to prevent deadlocks from crashed processes. The interface does not prescribe a mechanism, allowing Redis TTL, database row locks with timeouts, or advisory locks.

## Running

```bash
docker compose build
docker compose run --rm app composer install
docker compose run --rm app bin/console app:load-events
```

## Testing

```bash
docker compose run --rm app vendor/bin/phpunit
```
