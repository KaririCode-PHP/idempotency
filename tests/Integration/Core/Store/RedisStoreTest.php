<?php

declare(strict_types=1);

namespace KaririCode\Idempotency\Tests\Integration\Core\Store;

use KaririCode\Idempotency\Core\Idempotency;
use KaririCode\Idempotency\Core\Store\EntryCodec;
use KaririCode\Idempotency\Core\Store\RedisStore;
use KaririCode\Idempotency\Enum\Outcome;
use KaririCode\Idempotency\Exception\CorruptRecordException;
use KaririCode\Idempotency\Exception\InvalidSettingException;
use KaririCode\Idempotency\Exception\StoreUnavailableException;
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
use Redis;
use RedisException;

/**
 * RedisStore against a Redis server (REDIS_HOST, REDIS_PORT; 127.0.0.1:6379
 * when unset), each test under a prefix of its own. Without ext-redis or a
 * server the suite is skipped; CI runs it with one.
 */
#[CoversClass(RedisStore::class)]
#[CoversClass(StoreUnavailableException::class)]
#[UsesClass(EntryCodec::class)]
#[UsesClass(Entry::class)]
#[UsesClass(Idempotency::class)]
#[UsesClass(Claim::class)]
#[UsesClass(IdempotencyKey::class)]
#[UsesClass(KeyFormat::class)]
#[UsesClass(CorruptRecordException::class)]
#[UsesClass(InvalidSettingException::class)]
final class RedisStoreTest extends TestCase
{
    private const string TOKEN = 'abababababababababababababababab';

    private Redis $redis;

    private string $prefix;

    #[Override]
    protected function setUp(): void
    {
        if (!extension_loaded('redis')) {
            self::markTestSkipped('ext-redis is not loaded');
        }

        $this->redis = new Redis();

        try {
            $this->redis->connect(getenv('REDIS_HOST') ?: '127.0.0.1', (int) (getenv('REDIS_PORT') ?: 6379), 1.0);
        } catch (RedisException) {
            self::markTestSkipped('no Redis server answers');
        }

        $this->prefix = 'idempotency-test:' . bin2hex(random_bytes(6)) . ':';
    }

    #[Override]
    protected function tearDown(): void
    {
        if (isset($this->prefix) && $this->redis->isConnected()) {
            $keys = $this->redis->keys($this->prefix . '*');
            $this->redis->del(is_array($keys) ? $keys : []);
        }
    }

    #[Test]
    public function aKeyIsClaimedOnceThenCompletedThenNamesItsResult(): void
    {
        $store = new RedisStore($this->redis, $this->prefix);
        $pending = new Entry(self::TOKEN, "\x00fingerprint");

        self::assertNull($store->claim('k', $pending, lockSeconds: 30));
        self::assertEquals($pending, $store->claim('k', new Entry('ffffffffffffffffffffffffffffffff', 'other'), lockSeconds: 30));
        self::assertTrue($store->complete('k', $pending->completedWith("\xFFcreated"), ttlSeconds: 3_600));
        self::assertEquals($pending->completedWith("\xFFcreated"), $store->claim('k', $pending, lockSeconds: 30));
        self::assertMilliseconds(3_600, $this->redis->pttl($this->prefix . 'k'));
    }

    #[Test]
    public function aPendingKeyIsLockedForItsLock(): void
    {
        $store = new RedisStore($this->redis, $this->prefix);
        $store->claim('k', new Entry(self::TOKEN, 'f'), lockSeconds: 600);

        self::assertMilliseconds(600, $this->redis->pttl($this->prefix . 'k'));
    }

    #[Test]
    #[Group('fail-closed')]
    public function onlyThePendingEntryOfTheSameTokenIsCompletedOrReleased(): void
    {
        $store = new RedisStore($this->redis, $this->prefix);
        $pending = new Entry(self::TOKEN, 'order 7');
        $other = new Entry('ffffffffffffffffffffffffffffffff', 'order 7');

        self::assertFalse($store->complete('k', $pending->completedWith('x'), ttlSeconds: 60), 'nothing holds the key');
        self::assertFalse($store->release('k', $pending));

        $store->claim('k', $pending, lockSeconds: 30);

        self::assertFalse($store->complete('k', $other->completedWith('x'), ttlSeconds: 60));
        self::assertFalse($store->release('k', $other));
        self::assertTrue($store->release('k', $pending));
        self::assertSame(0, $this->redis->exists($this->prefix . 'k'));
        self::assertNull($store->claim('k', $pending, lockSeconds: 30));
        self::assertTrue($store->complete('k', $pending->completedWith('created 7'), ttlSeconds: 60));
        self::assertFalse($store->release('k', $pending), 'a completed key is not given back');
    }

    #[Test]
    public function aLockThatRanOutFreesTheKey(): void
    {
        $store = new RedisStore($this->redis, $this->prefix);
        $store->claim('k', new Entry(self::TOKEN, 'f'), lockSeconds: 1);
        $this->redis->pexpire($this->prefix . 'k', 1);
        usleep(20_000);

        self::assertNull($store->claim('k', new Entry('ffffffffffffffffffffffffffffffff', 'f'), lockSeconds: 1));
    }

    #[Test]
    public function scriptsAreLoadedAgainAfterRedisForgetsThem(): void
    {
        $store = new RedisStore($this->redis, $this->prefix);
        $this->redis->script('flush');

        self::assertNull($store->claim('k', new Entry(self::TOKEN, 'f'), lockSeconds: 30));
        self::assertNull($this->redis->getLastError(), 'the NOSCRIPT error is cleared');
        $this->redis->script('flush');
        self::assertTrue($store->release('k', new Entry(self::TOKEN, 'f')));
        self::assertNull($this->redis->getLastError());
    }

    #[Test]
    public function anOldErrorOfTheConnectionDoesNotRunAScriptTwice(): void
    {
        $store = new RedisStore($this->redis, $this->prefix);
        $store->claim('warm', new Entry(self::TOKEN, 'f'), lockSeconds: 30);
        $this->redis->evalSha(sha1: sha1('return "never loaded"'), args: [], num_keys: 0);
        self::assertStringStartsWith('NOSCRIPT', (string) $this->redis->getLastError());

        self::assertNull($store->claim('k', new Entry(self::TOKEN, 'f'), lockSeconds: 30), 'the script ran once and claimed the key');
    }

    /** @return iterable<string, array{string, mixed}> */
    public static function repliesOfNoScript(): iterable
    {
        yield 'claim answers 0' => ['claim', 0];
        yield 'claim answers a list' => ['claim', ['a']];
        yield 'claim answers a float' => ['claim', 1.5];
        yield 'complete answers 2' => ['complete', 2];
        yield 'complete answers text' => ['complete', '1'];
        yield 'release answers -1' => ['release', -1];
    }

    #[Test]
    #[Group('fail-closed')]
    #[DataProvider('repliesOfNoScript')]
    public function aReplyNoScriptReturnsMakesTheStoreUnavailable(string $step, mixed $reply): void
    {
        $redis = $this->createStub(Redis::class);
        $redis->method('evalSha')->willReturn($reply);
        $store = new RedisStore($redis, $this->prefix);
        $entry = new Entry(self::TOKEN, 'f');

        $this->expectExceptionObject(StoreUnavailableException::malformedReply());

        match ($step) {
            'claim' => $store->claim('k', $entry, lockSeconds: 30),
            'complete' => $store->complete('k', $entry->completedWith('p'), ttlSeconds: 60),
            default => $store->release('k', $entry),
        };
    }

    #[Test]
    public function theServiceRunsARequestOnceAcrossStoresThatShareRedis(): void
    {
        $first = new Idempotency(new RedisStore($this->redis, $this->prefix));
        $second = new Idempotency(new RedisStore($this->redis, $this->prefix));
        $key = new IdempotencyKey('8e03978e-40d5-43e8-bc93-6894a57f9324');

        $claim = $first->begin($key, 'order 7', scope: 'ana');
        self::assertSame(Outcome::Outstanding, $second->begin($key, 'order 7', scope: 'ana')->outcome);
        self::assertTrue($first->complete($claim, 'created 7'));
        self::assertSame('created 7', $second->begin($key, 'order 7', scope: 'ana')->payload);
        self::assertSame(1, $this->redis->exists($this->prefix . hash('sha256', "ana\0" . $key->value)));
    }

    #[Test]
    #[Group('fail-closed')]
    public function aKeyHoldingSomethingElseIsCorrupt(): void
    {
        $this->redis->set($this->prefix . 'k', 'garbage');

        $this->expectExceptionObject(CorruptRecordException::notAnEntry());
        (new RedisStore($this->redis, $this->prefix))->claim('k', new Entry(self::TOKEN, 'f'), lockSeconds: 30);
    }

    #[Test]
    #[Group('fail-closed')]
    public function aCommandRedisRefusesMakesTheStoreUnavailable(): void
    {
        $this->redis->hSet($this->prefix . 'k', 'field', 'value');

        $this->expectExceptionObject(StoreUnavailableException::commandRejected());

        try {
            (new RedisStore($this->redis, $this->prefix))->claim('k', new Entry(self::TOKEN, 'f'), lockSeconds: 30);
        } finally {
            self::assertNull($this->redis->getLastError(), 'the error is cleared');
        }
    }

    #[Test]
    #[Group('fail-closed')]
    public function aConnectionThatFailsMakesTheStoreUnavailable(): void
    {
        $refused = new Redis();

        try {
            $refused->connect('127.0.0.1', 1, 0.5);
        } catch (RedisException) {
            // nothing listens on port 1: the connection the store gets has failed
        }

        try {
            (new RedisStore($refused, $this->prefix))->release('k', new Entry(self::TOKEN, 'f'));
            self::fail('a failed connection makes the store unavailable');
        } catch (StoreUnavailableException $error) {
            self::assertSame(StoreUnavailableException::unreachable(new RedisException())->getMessage(), $error->getMessage());
            self::assertInstanceOf(RedisException::class, $error->getPrevious());
        }
    }


    private static function assertMilliseconds(int $seconds, mixed $pttl): void
    {
        self::assertIsInt($pttl);
        self::assertLessThanOrEqual($seconds * 1_000, $pttl, 'no longer than asked');
        self::assertGreaterThan($seconds * 999, $pttl, 'no shorter than asked, but the time the test took');
    }

    #[Test]
    public function theDefaultPrefixNamesTheKeysOfThePackage(): void
    {
        $key = 'k-' . bin2hex(random_bytes(6));

        try {
            self::assertNull((new RedisStore($this->redis))->claim($key, new Entry(self::TOKEN, 'f'), lockSeconds: 30));
            self::assertSame(1, $this->redis->exists('idempotency:' . $key));
        } finally {
            $this->redis->del('idempotency:' . $key);
        }
    }

    /** @return iterable<string, array{string}> */
    public static function badPrefixes(): iterable
    {
        yield 'empty' => [''];
        yield 'a space' => ['idem potency:'];
        yield 'beyond ASCII' => ['idempotência:'];
        yield 'longer than 64' => [str_repeat('p', 65)];
        yield 'a line feed at the end' => ["idempotency:\n"];
    }

    #[Test]
    #[DataProvider('badPrefixes')]
    public function prefixesFollowTheirRules(string $prefix): void
    {
        $this->expectExceptionObject(InvalidSettingException::prefixOutOfRules());

        new RedisStore($this->redis, $prefix);
    }

    #[Test]
    public function theLongestPrefixIsAccepted(): void
    {
        $store = new RedisStore($this->redis, $this->prefix . str_repeat('p', 64 - strlen($this->prefix)));

        self::assertNull($store->claim('k', new Entry(self::TOKEN, 'f'), lockSeconds: 30));
        self::assertSame(1, $this->redis->exists($this->prefix . str_repeat('p', 64 - strlen($this->prefix)) . 'k'));
    }
}
