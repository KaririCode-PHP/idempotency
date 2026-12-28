<?php

declare(strict_types=1);

namespace KaririCode\Idempotency\Core\Store;

use Countable;
use KaririCode\Idempotency\Contract\IdempotencyStore;
use KaririCode\Idempotency\Core\SystemClock;
use KaririCode\Idempotency\ValueObject\Entry;
use Override;
use Psr\Clock\ClockInterface;

// ── Store: InMemoryStore ─────────────────────────────────────────────
// The keys of one process, in its memory.
// ─────────────────────────────────────────────────────────────────────

/**
 * Keeps the keys in the memory of one process: for tests, and for a
 * long-running server with one worker. Several workers or nodes each hold
 * keys of their own, so a retry that reaches another one runs again: they
 * need a store they share, such as RedisStore. A key expires when its lock
 * or its time to live ends, by the clock given; expired keys are swept
 * when the store has doubled since the last sweep.
 *
 * Preconditions: one process; the clock moves forward.
 *
 * Thread-safety: not for concurrent coroutines without a lock of their
 * own; each call is atomic within one thread of PHP.
 *
 * Side effects: holds the entries in memory until they expire or the
 * process ends.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Idempotency\Core\Idempotency;
 * use KaririCode\Idempotency\Core\Store\InMemoryStore;
 * use KaririCode\Idempotency\ValueObject\IdempotencyKey;
 *
 * $store = new InMemoryStore();
 * $idempotency = new Idempotency($store);
 *
 * $claim = $idempotency->begin(new IdempotencyKey('order-991-payment-1'), 'amount=4990');
 * assert(count($store) === 1);
 *
 * $idempotency->abandon($claim);   // the request failed: the key may run again
 * assert(count($store) === 0);
 * ```
 *
 * References: ADR-002; SPEC-001 §4.
 *
 * @api
 */
final class InMemoryStore implements IdempotencyStore, Countable
{
    private const int SWEEP_FLOOR = 1_024;

    /** @var array<string, array{entry: Entry, expiresAt: int}> microseconds since the epoch */
    private array $records = [];

    private int $sweepAt = self::SWEEP_FLOOR;

    public function __construct(private readonly ClockInterface $clock = new SystemClock()) {}

    #[Override]
    public function claim(string $key, Entry $pending, int $lockSeconds): ?Entry
    {
        $found = $this->live($key);

        if ($found === null) {
            $this->records[$key] = ['entry' => $pending, 'expiresAt' => $this->now() + $lockSeconds * 1_000_000];
            $this->sweep();
        }

        return $found;
    }

    #[Override]
    public function complete(string $key, Entry $completed, int $ttlSeconds): bool
    {
        if (!$this->holds(key: $key, pending: $completed)) {
            return false;
        }

        $this->records[$key] = ['entry' => $completed, 'expiresAt' => $this->now() + $ttlSeconds * 1_000_000];

        return true;
    }

    #[Override]
    public function release(string $key, Entry $pending): bool
    {
        if (!$this->holds(key: $key, pending: $pending)) {
            return false;
        }

        unset($this->records[$key]);

        return true;
    }

    /** The keys held, expired ones not yet swept among them. */
    #[Override]
    public function count(): int
    {
        return count($this->records);
    }

    /** Whether $key holds the pending entry of $pending's token. */
    private function holds(string $key, Entry $pending): bool
    {
        $found = $this->live($key);

        return $found !== null && $found->payload === null && $found->token === $pending->token;
    }

    private function live(string $key): ?Entry
    {
        $record = $this->records[$key] ?? null;

        if ($record === null || $record['expiresAt'] > $this->now()) {
            return $record['entry'] ?? null;
        }

        unset($this->records[$key]);

        return null;
    }

    private function sweep(): void
    {
        if (count($this->records) < $this->sweepAt) {
            return;
        }

        $now = $this->now();
        $this->records = array_filter($this->records, static fn(array $record): bool => $record['expiresAt'] > $now);
        $this->sweepAt = max(self::SWEEP_FLOOR, 2 * count($this->records));
    }

    /** Microseconds since the epoch, as an integer, so expiry compares exactly. */
    private function now(): int
    {
        return (int) $this->clock->now()->format('Uu');
    }
}
