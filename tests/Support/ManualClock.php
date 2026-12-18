<?php

declare(strict_types=1);

namespace KaririCode\Idempotency\Tests\Support;

use DateTimeImmutable;
use Override;
use Psr\Clock\ClockInterface;

/**
 * A clock the tests move by hand, so expiry is checked without waiting.
 */
final class ManualClock implements ClockInterface
{
    private DateTimeImmutable $now;

    public function __construct(string $at = '2026-12-18 12:00:00.000000')
    {
        $this->now = new DateTimeImmutable($at);
    }

    #[Override]
    public function now(): DateTimeImmutable
    {
        return $this->now;
    }

    public function advance(int $microseconds): void
    {
        $this->now = $this->now->modify(sprintf('+%d microseconds', $microseconds));
    }
}
