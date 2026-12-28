<?php

declare(strict_types=1);

namespace KaririCode\Idempotency\Exception;

use KaririCode\Exception\ProtocolException;

// ── Exception: InvalidKeyException ───────────────────────────────────
// A key out of the format the API publishes (code 5500).
// ─────────────────────────────────────────────────────────────────────

/**
 * An idempotency key that breaks the format the API publishes for it: its
 * length or its characters, or not a UUID where the format asks for one.
 * The sender fixes the key, so the family is Protocol, which an HTTP API
 * answers with 400, the status the draft gives a malformed key.
 *
 * One final class per failure (KaririCode Specification 4.8.1 §8.4,
 * ADR-004): a kariricode/contract Protocol failure, code IDEM_5500
 * (IdempotencyCode::InvalidKey). Its private constructor fixes the code;
 * each named constructor states one rule. It implements
 * IdempotencyException.
 *
 * Preconditions: built only by its named constructors; a message states
 * the rule and never repeats the key it was given (E-047).
 *
 * Thread-safety: an exception, created per failure.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Idempotency\Exception\IdempotencyCode;
 * use KaririCode\Idempotency\Exception\InvalidKeyException;
 * use KaririCode\Idempotency\ValueObject\IdempotencyKey;
 * use KaririCode\Idempotency\ValueObject\KeyFormat;
 *
 * try {
 *     new IdempotencyKey('order-991-payment-1', KeyFormat::uuid());
 * } catch (InvalidKeyException $refused) {
 *     assert($refused->errorCode === IdempotencyCode::InvalidKey);
 * }
 * assert(isset($refused));
 * ```
 *
 * References: draft-ietf-httpapi-idempotency-key-header-09 §2.2, §5;
 * KaririCode Specification 4.8.1 §8.4; ADR-001, ADR-004.
 *
 * @api
 */
final class InvalidKeyException extends ProtocolException implements IdempotencyException
{
    private function __construct(string $message)
    {
        parent::__construct(errorCode: IdempotencyCode::InvalidKey, message: $message);
    }

    public static function outOfFormat(): self
    {
        return new self('An idempotency key has the length its format sets, in letters, digits, "-", ".", "_" and "~".');
    }

    public static function notAUuid(): self
    {
        return new self('An idempotency key of this API is a UUID in its text form (RFC 9562).');
    }
}
