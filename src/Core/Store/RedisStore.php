<?php

declare(strict_types=1);

namespace KaririCode\Idempotency\Core\Store;

use KaririCode\Idempotency\Contract\IdempotencyStore;
use KaririCode\Idempotency\Exception\IdempotencyException;
use KaririCode\Idempotency\Exception\InvalidSettingException;
use KaririCode\Idempotency\Exception\StoreUnavailableException;
use KaririCode\Idempotency\ValueObject\Entry;
use Override;
use Redis;
use RedisException;

// ── Store: RedisStore ────────────────────────────────────────────────
// The keys of every node, in Redis, each step one script over one key.
// ─────────────────────────────────────────────────────────────────────

/**
 * Keeps the keys in Redis, which every node of the application shares:
 * each step is one Lua script over one key, so it is atomic, and Redis
 * Cluster routes it. claim() returns what the key holds or writes the
 * pending entry with a lock (SET … PX); complete() and release() change
 * the key only while it holds the pending entry of the claim, compared as
 * the text EntryCodec writes, so a claim whose lock ran out cannot undo a
 * later one. Redis expires the keys: nothing needs sweeping.
 *
 * Preconditions: ext-redis >= 6.0, Redis >= 5.0, and a connection without
 * OPT_SERIALIZER, since the scripts compare the text they are given.
 * Scripts run with EVALSHA and are loaded again with EVAL on NOSCRIPT, as
 * Redis empties its script cache on restart and failover. The prefix is 1
 * to 64 printable ASCII characters without spaces.
 *
 * Thread-safety: a \Redis connection is not shared by concurrent
 * coroutines; on a level-2 runtime, build one store per borrowed
 * connection.
 *
 * Side effects: one round trip to Redis per step; writes and deletes keys
 * under the prefix.
 *
 * Example:
 *
 * ```php
 * // illustrative: needs ext-redis and a running Redis server
 * use KaririCode\Idempotency\Core\Idempotency;
 * use KaririCode\Idempotency\Core\Store\RedisStore;
 * use KaririCode\Idempotency\Enum\Outcome;
 * use KaririCode\Idempotency\ValueObject\IdempotencyKey;
 *
 * $redis = new \Redis();
 * $redis->connect('127.0.0.1', 6379);
 *
 * $idempotency = new Idempotency(new RedisStore($redis, prefix: 'shop:idempotency:'));
 * $claim = $idempotency->begin(new IdempotencyKey('order-991-payment-1'), 'amount=4990');
 *
 * if ($claim->outcome === Outcome::Acquired) {
 *     $idempotency->complete($claim, 'receipt-17');
 * }
 * ```
 *
 * References: Redis documentation, "Scripting with Lua", EVALSHA, SET;
 * ASVS 5.0 V15.4.2; ADR-002; SPEC-001 §4.
 *
 * @api
 */
final readonly class RedisStore implements IdempotencyStore
{
    /** What the key holds, or 1 once the pending entry holds it for ARGV[2] milliseconds. */
    private const string CLAIM = <<<'LUA'
        local current = redis.call('GET', KEYS[1])
        if current then return current end
        redis.call('SET', KEYS[1], ARGV[1], 'PX', ARGV[2])
        return 1
        LUA;

    /** 1 once the completed entry replaces the pending one for ARGV[3] milliseconds; 0 when the key holds another. */
    private const string COMPLETE = <<<'LUA'
        if redis.call('GET', KEYS[1]) ~= ARGV[1] then return 0 end
        redis.call('SET', KEYS[1], ARGV[2], 'PX', ARGV[3])
        return 1
        LUA;

    /** 1 once the pending entry is removed; 0 when the key holds another. */
    private const string RELEASE = <<<'LUA'
        if redis.call('GET', KEYS[1]) ~= ARGV[1] then return 0 end
        redis.call('DEL', KEYS[1])
        return 1
        LUA;

    /** A prefix: 1 to 64 printable ASCII characters without spaces. */
    private const string PREFIX = '/\A[\x21-\x7E]{1,64}\z/';

    /**
     * @throws IdempotencyException 5570 for a prefix out of the rules
     */
    public function __construct(
        private Redis $redis,
        private string $prefix = 'idempotency:',
    ) {
        if (preg_match(self::PREFIX, $prefix) !== 1) {
            throw InvalidSettingException::prefixOutOfRules();
        }
    }

    #[Override]
    public function claim(string $key, Entry $pending, int $lockSeconds): ?Entry
    {
        $reply = $this->run(script: self::CLAIM, key: $key, arguments: [EntryCodec::encode($pending), $lockSeconds * 1000]);

        return match (true) {
            $reply === 1 => null,
            is_string($reply) => EntryCodec::decode($reply),
            default => throw StoreUnavailableException::malformedReply(),
        };
    }

    #[Override]
    public function complete(string $key, Entry $completed, int $ttlSeconds): bool
    {
        return self::done($this->run(script: self::COMPLETE, key: $key, arguments: [EntryCodec::encode($completed->pending()), EntryCodec::encode($completed), $ttlSeconds * 1000]));
    }

    #[Override]
    public function release(string $key, Entry $pending): bool
    {
        return self::done($this->run(script: self::RELEASE, key: $key, arguments: [EntryCodec::encode($pending)]));
    }

    /**
     * @param list<string|int> $arguments ARGV
     *
     * @throws IdempotencyException 5540 for a connection that failed or a command Redis refused
     */
    private function run(string $script, string $key, array $arguments): int|string
    {
        $arguments = [$this->prefix . $key, ...$arguments];

        try {
            $reply = self::reply($this->redis->evalSha(sha1: sha1($script), args: $arguments, num_keys: 1));

            if ($reply === null && str_starts_with((string) $this->redis->getLastError(), 'NOSCRIPT')) {
                $this->redis->clearLastError();
                $reply = self::reply($this->redis->eval(script: $script, args: $arguments, num_keys: 1));
            }
        } catch (RedisException $failure) {
            throw StoreUnavailableException::unreachable($failure);
        }

        if ($reply === null) {
            $this->redis->clearLastError();

            throw StoreUnavailableException::commandRejected();
        }

        return $reply;
    }

    /**
     * A reply a script of the package returns; null stands for phpredis'
     * false, an error Redis answered with, which getLastError() holds.
     *
     * @throws IdempotencyException 5540 for a reply of another kind
     */
    private static function reply(mixed $reply): int|string|null
    {
        return match (true) {
            $reply === false => null,
            is_int($reply), is_string($reply) => $reply,
            default => throw StoreUnavailableException::malformedReply(),
        };
    }

    /** @throws IdempotencyException 5540 for a reply other than 0 or 1 */
    private static function done(int|string $reply): bool
    {
        return match ($reply) {
            1 => true,
            0 => false,
            default => throw StoreUnavailableException::malformedReply(),
        };
    }
}
