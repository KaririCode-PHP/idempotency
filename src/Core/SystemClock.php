<?php

declare(strict_types=1);

namespace KaririCode\Idempotency\Core;

use DateTimeImmutable;
use Override;
use Psr\Clock\ClockInterface;

// ── Clock: SystemClock ───────────────────────────────────────────────
// The time of the machine, for the stores when none is given.
// ─────────────────────────────────────────────────────────────────────

/**
 * The time of the machine, which InMemoryStore reads to expire its keys, and
 * PdoStore its results, when the application gives them no clock of its own.
 *
 * Preconditions: none.
 *
 * Thread-safety: stateless.
 *
 * Side effects: reads the system clock.
 *
 * Example:
 *
 *     new InMemoryStore();   // reads a SystemClock
 *
 * References: PSR-20; ADR-002, ADR-006.
 *
 * @internal
 */
final readonly class SystemClock implements ClockInterface
{
    #[Override]
    public function now(): DateTimeImmutable
    {
        return new DateTimeImmutable();
    }
}
