<?php

declare(strict_types=1);

namespace KaririCode\Idempotency\ValueObject;

use KaririCode\Idempotency\Exception\IdempotencyException;
use KaririCode\Idempotency\Exception\InvalidKeyException;

// ── Value: IdempotencyKey ────────────────────────────────────────────
// A key a client sent, checked against the format of the API.
// ─────────────────────────────────────────────────────────────────────

/**
 * The key a client sends with a request it may repeat, so the API runs
 * the request once: the value of the Idempotency-Key field over HTTP, or
 * the id a queue message carries. It is checked against a KeyFormat when
 * built, so a key out of the format never reaches the store.
 *
 * Preconditions: the value is accepted by the format, KeyFormat's default
 * when none is given.
 *
 * Thread-safety: immutable.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Idempotency\ValueObject\IdempotencyKey;
 * use KaririCode\Idempotency\ValueObject\KeyFormat;
 *
 * $key = new IdempotencyKey('8e03978e-40d5-43e8-bc93-6894a57f9324', KeyFormat::uuid());
 *
 * assert($key->value === '8e03978e-40d5-43e8-bc93-6894a57f9324');
 * ```
 *
 * References: draft-ietf-httpapi-idempotency-key-header-09 §2.1, §2.2;
 * ADR-001.
 *
 * @api
 */
final readonly class IdempotencyKey
{
    /**
     * @throws IdempotencyException 5500 for a value the format does not accept
     */
    public function __construct(public string $value, KeyFormat $format = new KeyFormat())
    {
        if (!$format->accepts($value)) {
            throw $format->uuid ? InvalidKeyException::notAUuid() : InvalidKeyException::outOfFormat();
        }
    }
}
