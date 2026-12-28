<?php

declare(strict_types=1);

namespace KaririCode\Idempotency\Tests\Unit\Core;

use KaririCode\Idempotency\Contract\IdempotencyStore;
use KaririCode\Idempotency\Contract\TransactionalStore;
use KaririCode\Idempotency\Core\Idempotency;
use KaririCode\Idempotency\Core\Store\InMemoryStore;
use KaririCode\Idempotency\Enum\Outcome;
use KaririCode\Idempotency\Exception\ClaimNotAcquiredException;
use KaririCode\Idempotency\Exception\InvalidSettingException;
use KaririCode\Idempotency\Tests\Support\ManualClock;
use KaririCode\Idempotency\ValueObject\Claim;
use KaririCode\Idempotency\ValueObject\Entry;
use KaririCode\Idempotency\ValueObject\IdempotencyKey;
use KaririCode\Idempotency\ValueObject\KeyFormat;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(Idempotency::class)]
#[CoversClass(Claim::class)]
#[CoversClass(Entry::class)]
#[CoversClass(ClaimNotAcquiredException::class)]
#[CoversClass(InvalidSettingException::class)]
#[UsesClass(InMemoryStore::class)]
#[UsesClass(IdempotencyKey::class)]
#[UsesClass(KeyFormat::class)]
final class IdempotencyTest extends TestCase
{
    private const string KEY = 'create-order-for-ana-in-recife';

    private ManualClock $clock;

    private Idempotency $idempotency;

    #[Override]
    protected function setUp(): void
    {
        $this->clock = new ManualClock();
        $this->idempotency = new Idempotency(new InMemoryStore($this->clock), ttlSeconds: 600, lockSeconds: 30);
    }

    #[Test]
    public function theFirstRequestRunsAndTheOnesThatRepeatItGetItsResult(): void
    {
        $key = new IdempotencyKey(self::KEY);
        $first = $this->idempotency->begin($key, 'order 7');

        self::assertSame([Outcome::Acquired, $key, '', null], [$first->outcome, $first->key, $first->scope, $first->payload]);
        self::assertNotNull($first->entry);
        self::assertMatchesRegularExpression('/\A[0-9a-f]{32}\z/', $first->entry->token);
        self::assertSame(['order 7', null], [$first->entry->fingerprint, $first->entry->payload]);
        self::assertSame(Outcome::Outstanding, $this->idempotency->begin($key, 'order 7')->outcome, 'the same request while the first is in flight');
        self::assertTrue($this->idempotency->complete($first, 'created 7'));

        $again = $this->idempotency->begin($key, 'order 7');

        self::assertSame([Outcome::Replayed, 'created 7', null], [$again->outcome, $again->payload, $again->entry]);
    }

    #[Test]
    #[Group('fail-closed')]
    public function aRequestWhoseResultExpiredDoesNotRunAgain(): void
    {
        $store = self::createStub(IdempotencyStore::class);
        $store->method('claim')->willReturn(new Entry('0123456789abcdef0123456789abcdef', 'order 7', 'gone')->withoutResult());
        $idempotency = new Idempotency($store);
        $key = new IdempotencyKey(self::KEY);

        $expired = $idempotency->begin($key, 'order 7', scope: 'client a');

        self::assertSame([Outcome::Expired, null, null], [$expired->outcome, $expired->entry, $expired->payload]);
        self::assertSame([$key, 'client a'], [$expired->key, $expired->scope]);
        self::assertSame(Outcome::Mismatched, $idempotency->begin($key, 'order 8')->outcome, 'another request is refused as such');
    }

    #[Test]
    public function aRequestThatWasCutOffIsSettledOnlyByWhoRecoversIt(): void
    {
        $held = new Entry('0123456789abcdef0123456789abcdef', 'order 7')->interrupted();
        $store = $this->createMock(TransactionalStore::class);
        $store->method('claim')->willReturn($held);
        $store->method('held')->with(hash('sha256', "client a\0" . self::KEY))->willReturn($held);
        $store->expects(self::once())->method('complete')->with(self::anything(), $held->completedWith('created 7'), 600)->willReturn(true);
        $idempotency = new Idempotency($store, ttlSeconds: 600);
        $key = new IdempotencyKey(self::KEY);

        $repeated = $idempotency->begin($key, 'order 7', scope: 'client a');
        self::assertSame([Outcome::Interrupted, null, null, $key, 'client a'], [$repeated->outcome, $repeated->entry, $repeated->payload, $repeated->key, $repeated->scope]);

        $recovered = $idempotency->recover($key, 'order 7', scope: 'client a');
        self::assertNotNull($recovered);
        self::assertSame([Outcome::Interrupted, $held, null, $key, 'client a'], [$recovered->outcome, $recovered->entry, $recovered->payload, $recovered->key, $recovered->scope]);
        self::assertTrue($idempotency->complete($recovered, 'created 7'));
        self::assertSame([Outcome::Mismatched, null], [$idempotency->recover($key, 'order 8', scope: 'client a')?->outcome, $idempotency->recover($key, 'order 8', scope: 'client a')?->entry]);

        $this->expectExceptionObject(ClaimNotAcquiredException::notAcquired());

        $idempotency->complete($repeated, 'created 7');
    }

    #[Test]
    public function aStoreThatGivesItsKeysBackHasNothingToRecover(): void
    {
        $this->expectExceptionObject(InvalidSettingException::storeNotRecoverable());

        $this->idempotency->recover(new IdempotencyKey(self::KEY), 'order 7');
    }

    #[Test]
    #[Group('fail-closed')]
    public function aKeyUsedWithAnotherFingerprintIsMismatchedWhateverBecameOfTheFirstRequest(): void
    {
        $key = new IdempotencyKey(self::KEY);
        $first = $this->idempotency->begin($key, 'order 7');

        $inFlight = $this->idempotency->begin($key, 'order 8');
        self::assertSame([Outcome::Mismatched, null, null], [$inFlight->outcome, $inFlight->entry, $inFlight->payload]);

        $this->idempotency->complete($first, 'created 7');
        self::assertSame(Outcome::Mismatched, $this->idempotency->begin($key, 'order 8')->outcome);
    }

    #[Test]
    public function scopesKeepTheKeysOfOneClientApartFromAnother(): void
    {
        $key = new IdempotencyKey(self::KEY);
        $ana = $this->idempotency->begin($key, 'order 7', scope: 'ana');

        self::assertSame('ana', $ana->scope);
        self::assertSame(Outcome::Acquired, $this->idempotency->begin($key, 'order 9', scope: 'bia')->outcome);
        self::assertSame(Outcome::Outstanding, $this->idempotency->begin($key, 'order 7', scope: 'ana')->outcome);
    }

    #[Test]
    public function anAbandonedClaimLetsTheRequestRunAgain(): void
    {
        $key = new IdempotencyKey(self::KEY);
        $first = $this->idempotency->begin($key, 'order 7');

        self::assertTrue($this->idempotency->abandon($first));
        self::assertSame(Outcome::Acquired, $this->idempotency->begin($key, 'order 7')->outcome);
        self::assertFalse($this->idempotency->abandon($first), 'the second claim holds the key now');
    }

    #[Test]
    #[Group('fail-closed')]
    public function aClaimWhoseLockRanOutCannotCompleteOrReleaseTheNextOne(): void
    {
        $key = new IdempotencyKey(self::KEY);
        $late = $this->idempotency->begin($key, 'order 7');
        $this->clock->advance(29_999_999);
        self::assertSame(Outcome::Outstanding, $this->idempotency->begin($key, 'order 7')->outcome, 'the lock still holds');

        $this->clock->advance(1);
        $next = $this->idempotency->begin($key, 'order 7');

        self::assertSame(Outcome::Acquired, $next->outcome);
        self::assertFalse($this->idempotency->complete($late, 'created 7'));
        self::assertFalse($this->idempotency->abandon($late));
        self::assertTrue($this->idempotency->complete($next, 'created 7'));
    }

    #[Test]
    public function aCompletedKeyLivesForItsTimeToLive(): void
    {
        $key = new IdempotencyKey(self::KEY);
        $this->idempotency->complete($this->idempotency->begin($key, 'order 7'), 'created 7');
        $this->clock->advance(599_999_999);
        self::assertSame(Outcome::Replayed, $this->idempotency->begin($key, 'order 7')->outcome);

        $this->clock->advance(1);
        self::assertSame(Outcome::Acquired, $this->idempotency->begin($key, 'order 7')->outcome);
    }

    #[Test]
    public function theStoreSeesAHashOfTheScopeAndTheKeyAndTheSettingsOfTheService(): void
    {
        $store = new class implements IdempotencyStore {
            /** @var list<array{string, string, int}> */
            public array $calls = [];

            #[Override]
            public function claim(string $key, Entry $pending, int $lockSeconds): ?Entry
            {
                $this->calls[] = ['claim', $key, $lockSeconds];

                return null;
            }

            #[Override]
            public function complete(string $key, Entry $completed, int $ttlSeconds): bool
            {
                $this->calls[] = ['complete ' . $completed->payload, $key, $ttlSeconds];

                return true;
            }

            #[Override]
            public function release(string $key, Entry $pending): bool
            {
                $this->calls[] = ['release', $key, 0];

                return true;
            }
        };
        $idempotency = new Idempotency($store);
        $key = new IdempotencyKey(self::KEY);
        $address = hash('sha256', "ana\0" . self::KEY);

        $idempotency->complete($idempotency->begin($key, 'order 7', scope: 'ana'), 'created 7');
        $idempotency->abandon($idempotency->begin($key, 'order 7', scope: 'ana'));

        self::assertSame([['claim', $address, 60], ['complete created 7', $address, 86_400], ['claim', $address, 60], ['release', $address, 0]], $store->calls);
    }

    #[Test]
    #[Group('fail-closed')]
    public function onlyAnAcquiredClaimIsCompletedOrAbandoned(): void
    {
        $key = new IdempotencyKey(self::KEY);
        $first = $this->idempotency->begin($key, 'order 7');
        $outstanding = $this->idempotency->begin($key, 'order 7');

        try {
            $this->idempotency->complete($outstanding, 'created 7');
            self::fail('an outstanding claim holds no lock');
        } catch (ClaimNotAcquiredException $error) {
            self::assertSame(ClaimNotAcquiredException::notAcquired()->getMessage(), $error->getMessage());
        }

        $this->expectExceptionObject(ClaimNotAcquiredException::notAcquired());
        $this->idempotency->complete($first, 'created 7');
        $this->idempotency->abandon($this->idempotency->begin($key, 'order 7'));
    }

    /** @return iterable<string, array{int, int, InvalidSettingException}> */
    public static function badSettings(): iterable
    {
        yield 'no time to live' => [0, 1, InvalidSettingException::ttlOutOfRange()];
        yield 'beyond 30 days' => [Idempotency::LONGEST_TTL + 1, 60, InvalidSettingException::ttlOutOfRange()];
        yield 'no lock' => [60, 0, InvalidSettingException::lockOutOfRange()];
        yield 'a lock beyond a day' => [Idempotency::LONGEST_TTL, Idempotency::LONGEST_LOCK + 1, InvalidSettingException::lockOutOfRange()];
        yield 'a lock longer than the time to live' => [60, 61, InvalidSettingException::lockOutOfRange()];
    }

    #[Test]
    #[DataProvider('badSettings')]
    public function settingsOutOfRangeAreRefused(int $ttl, int $lock, InvalidSettingException $expected): void
    {
        $this->expectExceptionObject($expected);

        new Idempotency(new InMemoryStore(), ttlSeconds: $ttl, lockSeconds: $lock);
    }

    #[Test]
    public function theBoundsOfTheSettingsAreAccepted(): void
    {
        new Idempotency(new InMemoryStore(), ttlSeconds: Idempotency::LONGEST_TTL, lockSeconds: Idempotency::LONGEST_LOCK);
        new Idempotency(new InMemoryStore(), ttlSeconds: 1, lockSeconds: 1);
        new Idempotency(new InMemoryStore(), ttlSeconds: 60, lockSeconds: 60);

        $this->expectNotToPerformAssertions();
    }

    #[Test]
    public function anEntryCompletesAndFallsBackToItsPendingForm(): void
    {
        $pending = new Entry('0123456789abcdef0123456789abcdef', 'order 7');
        $done = $pending->completedWith('created 7');

        self::assertSame(['0123456789abcdef0123456789abcdef', 'order 7', 'created 7'], [$done->token, $done->fingerprint, $done->payload]);
        self::assertEquals($pending, $done->pending());
        self::assertNull($done->pending()->payload);
    }
}
