<?php

declare(strict_types=1);

namespace KaririCode\Idempotency\Tests\Unit\Core\Store;

use KaririCode\Idempotency\Core\Store\InMemoryStore;
use KaririCode\Idempotency\Core\SystemClock;
use KaririCode\Idempotency\Tests\Support\ManualClock;
use KaririCode\Idempotency\ValueObject\Entry;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(InMemoryStore::class)]
#[CoversClass(SystemClock::class)]
#[UsesClass(Entry::class)]
final class InMemoryStoreTest extends TestCase
{
    private const string TOKEN = 'abababababababababababababababab';

    #[Test]
    public function aKeyIsClaimedOnceAndThenNamesWhatHoldsIt(): void
    {
        $store = new InMemoryStore(new ManualClock());
        $pending = new Entry(self::TOKEN, 'order 7');

        self::assertNull($store->claim('k', $pending, lockSeconds: 30));
        self::assertSame($pending, $store->claim('k', new Entry('ffffffffffffffffffffffffffffffff', 'order 7'), lockSeconds: 30));
        self::assertTrue($store->complete('k', $pending->completedWith('created 7'), ttlSeconds: 60));
        self::assertSame('created 7', $store->claim('k', $pending, lockSeconds: 30)?->payload);
        self::assertCount(1, $store);
    }

    #[Test]
    #[Group('fail-closed')]
    public function onlyThePendingEntryOfTheSameTokenIsCompletedOrReleased(): void
    {
        $store = new InMemoryStore(new ManualClock());
        $pending = new Entry(self::TOKEN, 'order 7');
        $other = new Entry('ffffffffffffffffffffffffffffffff', 'order 7');

        self::assertFalse($store->complete('k', $pending->completedWith('x'), ttlSeconds: 60), 'nothing holds the key');
        self::assertFalse($store->release('k', $pending));

        $store->claim('k', $pending, lockSeconds: 30);

        self::assertFalse($store->complete('k', $other->completedWith('x'), ttlSeconds: 60), 'another token');
        self::assertFalse($store->release('k', $other));
        self::assertTrue($store->complete('k', $pending->completedWith('created 7'), ttlSeconds: 60));
        self::assertFalse($store->complete('k', $pending->completedWith('again'), ttlSeconds: 60), 'a completed entry is not pending');
        self::assertFalse($store->release('k', $pending));
        self::assertSame('created 7', $store->claim('k', $pending, lockSeconds: 30)?->payload);
    }

    #[Test]
    public function aReleasedKeyIsFreeAgain(): void
    {
        $store = new InMemoryStore(new ManualClock());
        $pending = new Entry(self::TOKEN, 'order 7');
        $store->claim('k', $pending, lockSeconds: 30);

        self::assertTrue($store->release('k', $pending));
        self::assertCount(0, $store);
        self::assertNull($store->claim('k', $pending, lockSeconds: 30));
    }

    #[Test]
    public function theLockAndTheTimeToLiveExpireByTheClock(): void
    {
        $clock = new ManualClock();
        $store = new InMemoryStore($clock);
        $pending = new Entry(self::TOKEN, 'order 7');
        $store->claim('k', $pending, lockSeconds: 2);
        $clock->advance(1_999_999);

        self::assertSame($pending, $store->claim('k', $pending, lockSeconds: 2));
        self::assertTrue($store->complete('k', $pending->completedWith('created 7'), ttlSeconds: 3));

        $clock->advance(2_999_999);
        self::assertSame('created 7', $store->claim('k', $pending, lockSeconds: 2)?->payload);

        $clock->advance(1);
        self::assertNull($store->claim('k', $pending, lockSeconds: 2), 'the completed entry expired');

        $clock->advance(2_000_000);
        self::assertFalse($store->complete('k', $pending->completedWith('created 7'), ttlSeconds: 3), 'the lock expired');
        self::assertCount(0, $store, 'an expired key is dropped when read');
    }

    #[Test]
    public function expiredKeysAreSweptWhenTheStoreDoubles(): void
    {
        $clock = new ManualClock();
        $store = new InMemoryStore($clock);

        for ($i = 0; $i < 1_023; ++$i) {
            $store->claim('k' . $i, new Entry(self::TOKEN, 'f'), lockSeconds: 1);
        }

        $clock->advance(1_000_000);
        self::assertCount(1_023, $store);

        $store->claim('live', new Entry(self::TOKEN, 'f'), lockSeconds: 1);
        self::assertCount(1, $store, 'the 1024th key sweeps the expired ones');

        for ($i = 0; $i < 1_022; ++$i) {
            $store->claim('n' . $i, new Entry(self::TOKEN, 'f'), lockSeconds: 1);
        }

        self::assertCount(1_023, $store, 'no sweep below 1024 keys');
    }

    #[Test]
    public function theSweepWaitsForTheStoreToDoubleAgain(): void
    {
        $clock = new ManualClock();
        $store = new InMemoryStore($clock);

        for ($i = 0; $i < 1_024; ++$i) {
            $store->claim('k' . $i, new Entry(self::TOKEN, 'f'), lockSeconds: 10);
        }

        self::assertCount(1_024, $store, 'nothing had expired');

        $clock->advance(10_000_000);

        for ($i = 0; $i < 1_023; ++$i) {
            $store->claim('n' . $i, new Entry(self::TOKEN, 'f'), lockSeconds: 10);
        }

        self::assertCount(2_047, $store, 'the next sweep waits for 2048 keys');

        $store->claim('last', new Entry(self::TOKEN, 'f'), lockSeconds: 10);
        self::assertCount(1_024, $store, 'the 2048th key sweeps the 1024 that expired');
    }

    #[Test]
    public function withoutAClockTheStoreReadsTheTimeOfTheMachine(): void
    {
        $store = new InMemoryStore();
        $before = new \DateTimeImmutable();
        $now = (new SystemClock())->now();

        self::assertNull($store->claim('k', new Entry(self::TOKEN, 'f'), lockSeconds: 30));
        self::assertNotNull($store->claim('k', new Entry(self::TOKEN, 'f'), lockSeconds: 30));
        self::assertGreaterThanOrEqual($before, $now);
        self::assertLessThanOrEqual(new \DateTimeImmutable(), $now);
    }
}
