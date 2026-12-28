<?php

declare(strict_types=1);

namespace KaririCode\Idempotency\Enum;

// ── Enum: Outcome ────────────────────────────────────────────────────
// What a claim found under its key.
// ─────────────────────────────────────────────────────────────────────

/**
 * What Idempotency::begin() found under a key: nothing, so the request
 * runs (Acquired); the result of the same request, to send again
 * (Replayed); the same request still in flight (Outstanding); the key used by
 * a request with another fingerprint (Mismatched); the same request, which ran
 * and whose result is no longer kept (Expired); or the same request, whose
 * lock ended without a result, so nobody knows whether it ran (Interrupted).
 * Only Acquired runs anything. Over HTTP Mismatched is 422, and Outstanding,
 * Expired and Interrupted are 409.
 *
 * Preconditions: none.
 *
 * Thread-safety: an enum.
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
 * $key = new IdempotencyKey('order-991-payment-1');
 * $idempotency->begin($key, 'amount=4990');   // still in flight
 *
 * assert($idempotency->begin($key, 'amount=4990')->outcome === Outcome::Outstanding);
 * assert($idempotency->begin($key, 'amount=9999')->outcome === Outcome::Mismatched);
 * ```
 *
 * References: draft-ietf-httpapi-idempotency-key-header-09 §2.6, §2.7;
 * ADR-001, ADR-006.
 *
 * @api
 */
enum Outcome
{
    case Acquired;
    case Replayed;
    case Outstanding;
    case Mismatched;
    case Expired;
    case Interrupted;
}
