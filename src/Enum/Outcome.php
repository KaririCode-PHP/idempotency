<?php

declare(strict_types=1);

namespace KaririCode\Idempotency\Enum;

// ── Enum: Outcome ────────────────────────────────────────────────────
// What a claim found under its key.
// ─────────────────────────────────────────────────────────────────────

/**
 * What Idempotency::begin() found under a key: nothing, so the request
 * runs (Acquired); the result of the same request, to send again
 * (Replayed); the same request without a result, still in flight or cut off
 * (Outstanding); the key used by a request with another fingerprint
 * (Mismatched); or the same request, which ran and whose result is no longer
 * kept (Expired). Only Acquired runs anything. Over HTTP Outstanding and
 * Expired are 409 and Mismatched is 422.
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
}
