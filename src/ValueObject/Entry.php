<?php

declare(strict_types=1);

namespace KaririCode\Idempotency\ValueObject;

// ── Value: Entry ─────────────────────────────────────────────────────
// What a store keeps under a key: who holds it, for what, and the result.
// ─────────────────────────────────────────────────────────────────────

/**
 * What a store keeps under a key: the token of the claim that holds it,
 * the fingerprint of the request it was claimed for, and the payload the
 * request produced, null while the request is in flight. The token tells
 * one claim from another, so a claim whose lock ran out cannot complete or
 * release the key that a later claim now holds.
 *
 * Preconditions: the token comes from Idempotency::begin(), which draws it
 * from random_bytes(); a store gives back the entries it was given.
 *
 * Thread-safety: immutable.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Idempotency\ValueObject\Entry;
 *
 * $pending = new Entry(token: str_repeat('a1', 16), fingerprint: 'amount=4990');
 * $done = $pending->completedWith('receipt-17');
 *
 * assert($done->payload === 'receipt-17' && $done->token === $pending->token);
 * assert($done->pending() == $pending);
 * assert($pending->interrupted()->lockExpired);
 * ```
 *
 * References: draft-ietf-httpapi-idempotency-key-header-09 §2.4, §2.6;
 * ADR-002.
 *
 * @api
 */
final readonly class Entry
{
    public function __construct(
        public string $token,
        public string $fingerprint,
        public ?string $payload = null,
        public bool $resultExpired = false,
        public bool $lockExpired = false,
    ) {}

    /** The entry of the claim once its request has produced $payload. */
    public function completedWith(string $payload): self
    {
        return new self(token: $this->token, fingerprint: $this->fingerprint, payload: $payload);
    }

    /** The entry of the claim while its request is in flight. */
    public function pending(): self
    {
        return new self(token: $this->token, fingerprint: $this->fingerprint);
    }

    /** The entry once its result is no longer kept: the request ran, and does not run again. */
    public function withoutResult(): self
    {
        return new self(token: $this->token, fingerprint: $this->fingerprint, resultExpired: true);
    }

    /** The entry once its lock ended and no result came: nobody knows whether the request ran. */
    public function interrupted(): self
    {
        return new self(token: $this->token, fingerprint: $this->fingerprint, lockExpired: true);
    }
}
