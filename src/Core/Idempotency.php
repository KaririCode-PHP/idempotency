<?php

declare(strict_types=1);

namespace KaririCode\Idempotency\Core;

use KaririCode\Idempotency\Contract\IdempotencyStore;
use KaririCode\Idempotency\Exception\ClaimNotAcquiredException;
use KaririCode\Idempotency\Exception\IdempotencyException;
use KaririCode\Idempotency\Exception\InvalidSettingException;
use KaririCode\Idempotency\ValueObject\Claim;
use KaririCode\Idempotency\ValueObject\Entry;
use KaririCode\Idempotency\ValueObject\IdempotencyKey;

// ── Service: Idempotency ─────────────────────────────────────────────
// Runs an operation once per key: claim, then complete or abandon.
// ─────────────────────────────────────────────────────────────────────

/**
 * Runs an operation once per key, whatever carries the key: begin() claims
 * the key for a request with its fingerprint and says what to do; the
 * caller runs the request when the claim is Acquired, then complete()s it
 * with the result, which later requests with the key get back, or
 * abandon()s it, so the key can run again. A key is held in a scope, such
 * as the authenticated client, so two clients never share one; the store
 * sees only a SHA-256 of the scope and the key.
 *
 * Preconditions: 1 <= lockSeconds <= ttlSeconds; ttlSeconds is at most 30
 * days and lockSeconds at most a day. A request that runs longer than the
 * lock can run twice: the lock is the longest the operation takes. Over
 * PdoStore neither time makes a key new: the first ends the result alone.
 *
 * Thread-safety: immutable; safe to share as far as the store is.
 *
 * Side effects: claims, completes and releases keys in the store; begin()
 * draws 16 random bytes for the token of a claim.
 *
 * Example:
 *
 *     $claim = $idempotency->begin(new IdempotencyKey($messageId), hash('sha256', $body), scope: $tenant);
 *     if ($claim->outcome === Outcome::Acquired) { $idempotency->complete($claim, $handle($body)); }
 *
 * References: draft-ietf-httpapi-idempotency-key-header-09 §2.2–§2.6;
 * ARFA 1.3 P4; ADR-001, ADR-002, ADR-006; SPEC-001 §3.
 *
 * @api
 */
final readonly class Idempotency
{
    /** The longest a completed key lives: 30 days. */
    public const int LONGEST_TTL = 2_592_000;

    /** The longest a key in flight stays locked: a day. */
    public const int LONGEST_LOCK = 86_400;

    /**
     * @throws IdempotencyException 5570 for a time to live or a lock out of range
     */
    public function __construct(
        private IdempotencyStore $store,
        private int $ttlSeconds = 86_400,
        private int $lockSeconds = 60,
    ) {
        if ($ttlSeconds < 1 || $ttlSeconds > self::LONGEST_TTL) {
            throw InvalidSettingException::ttlOutOfRange();
        }

        if ($lockSeconds < 1 || $lockSeconds > self::LONGEST_LOCK || $lockSeconds > $ttlSeconds) {
            throw InvalidSettingException::lockOutOfRange();
        }
    }

    /**
     * Claims $key in $scope for a request with $fingerprint. Another
     * fingerprint under the key is Mismatched before anything else, as the
     * draft refuses a key reused with another payload whatever became of
     * the first request.
     *
     * @throws IdempotencyException 5540 for a store that could not be reached, 5541 for an entry that does not read
     */
    public function begin(IdempotencyKey $key, string $fingerprint, string $scope = ''): Claim
    {
        $pending = new Entry(token: bin2hex(random_bytes(16)), fingerprint: $fingerprint);
        $found = $this->store->claim(key: self::address(key: $key, scope: $scope), pending: $pending, lockSeconds: $this->lockSeconds);

        return match (true) {
            $found === null => Claim::acquired(key: $key, scope: $scope, entry: $pending),
            !hash_equals($found->fingerprint, $fingerprint) => Claim::mismatched(key: $key, scope: $scope),
            $found->resultExpired => Claim::expired(key: $key, scope: $scope),
            $found->payload === null => Claim::outstanding(key: $key, scope: $scope),
            default => Claim::replayed(key: $key, scope: $scope, payload: $found->payload),
        };
    }

    /**
     * Keeps $payload under the key of an acquired claim, for the requests
     * that repeat it; false when the lock ran out and another claim holds
     * the key, which keeps it.
     *
     * @throws IdempotencyException 5520 for a claim that was not acquired, 5540 for a store that could not be reached
     */
    public function complete(Claim $claim, string $payload): bool
    {
        $entry = $claim->entry ?? throw ClaimNotAcquiredException::notAcquired();

        return $this->store->complete(key: self::address(key: $claim->key, scope: $claim->scope), completed: $entry->completedWith($payload), ttlSeconds: $this->ttlSeconds);
    }

    /**
     * Gives the key of an acquired claim back, so the request can run
     * again; false when the lock ran out and another claim holds the key.
     *
     * @throws IdempotencyException 5520 for a claim that was not acquired, 5540 for a store that could not be reached
     */
    public function abandon(Claim $claim): bool
    {
        $entry = $claim->entry ?? throw ClaimNotAcquiredException::notAcquired();

        return $this->store->release(key: self::address(key: $claim->key, scope: $claim->scope), pending: $entry);
    }

    /** Where the store keeps a key: the scope and the key, which holds no NUL, hashed so neither reaches the store. */
    private static function address(IdempotencyKey $key, string $scope): string
    {
        return hash('sha256', $scope . "\0" . $key->value);
    }
}
