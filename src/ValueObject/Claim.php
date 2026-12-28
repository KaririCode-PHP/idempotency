<?php

declare(strict_types=1);

namespace KaririCode\Idempotency\ValueObject;

use KaririCode\Idempotency\Enum\Outcome;

// ── Value: Claim ─────────────────────────────────────────────────────
// The answer of begin(): run the request, replay it, or refuse it.
// ─────────────────────────────────────────────────────────────────────

/**
 * The answer Idempotency::begin() gives for a key in a scope: Acquired
 * with the entry that now holds the key, which complete() or abandon()
 * takes back; Replayed with the payload of the request that ran before;
 * Outstanding, Mismatched or Expired with neither; Interrupted with the entry
 * only when recover() gives it, so that claim alone can be settled.
 *
 * Preconditions: built by begin(); the named constructors set the members
 * each outcome has.
 *
 * Thread-safety: immutable.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Idempotency\Core\Idempotency;
 * use KaririCode\Idempotency\Core\Store\InMemoryStore;
 * use KaririCode\Idempotency\Enum\Outcome;
 * use KaririCode\Idempotency\ValueObject\IdempotencyKey;
 *
 * $idempotency = new Idempotency(new InMemoryStore());
 * $claim = $idempotency->begin(new IdempotencyKey('order-991-payment-1'), 'amount=4990');
 *
 * $answer = match ($claim->outcome) {
 *     Outcome::Acquired => 'charge the card',
 *     Outcome::Replayed => $claim->payload,
 *     default => 'refuse',
 * };
 * assert($answer === 'charge the card' && $claim->entry?->payload === null);
 * ```
 *
 * References: draft-ietf-httpapi-idempotency-key-header-09 §2.6;
 * ADR-001, ADR-002.
 *
 * @api
 */
final readonly class Claim
{
    private function __construct(
        public Outcome $outcome,
        public IdempotencyKey $key,
        public string $scope,
        public ?Entry $entry,
        public ?string $payload,
    ) {}

    /** The key is now held by $entry: run the request, then complete or abandon the claim. */
    public static function acquired(IdempotencyKey $key, string $scope, Entry $entry): self
    {
        return new self(outcome: Outcome::Acquired, key: $key, scope: $scope, entry: $entry, payload: null);
    }

    /** The same request ran before and produced $payload. */
    public static function replayed(IdempotencyKey $key, string $scope, string $payload): self
    {
        return new self(outcome: Outcome::Replayed, key: $key, scope: $scope, entry: null, payload: $payload);
    }

    /** The same request is still in flight. */
    public static function outstanding(IdempotencyKey $key, string $scope): self
    {
        return new self(outcome: Outcome::Outstanding, key: $key, scope: $scope, entry: null, payload: null);
    }

    /** The key was used by a request with another fingerprint. */
    public static function mismatched(IdempotencyKey $key, string $scope): self
    {
        return new self(outcome: Outcome::Mismatched, key: $key, scope: $scope, entry: null, payload: null);
    }

    /** The same request ran before, and what it produced is no longer kept. */
    public static function expired(IdempotencyKey $key, string $scope): self
    {
        return new self(outcome: Outcome::Expired, key: $key, scope: $scope, entry: null, payload: null);
    }

    /** The same request was cut off. A repeated one learns it, and cannot settle it. */
    public static function interrupted(IdempotencyKey $key, string $scope): self
    {
        return new self(outcome: Outcome::Interrupted, key: $key, scope: $scope, entry: null, payload: null);
    }

    /** The request that was cut off is held by $entry: find out what happened, then complete or abandon the claim. */
    public static function recovered(IdempotencyKey $key, string $scope, Entry $entry): self
    {
        return new self(outcome: Outcome::Interrupted, key: $key, scope: $scope, entry: $entry, payload: null);
    }
}
