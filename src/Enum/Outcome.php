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
 *     if ($claim->outcome === Outcome::Replayed) { return $claim->payload; }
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
