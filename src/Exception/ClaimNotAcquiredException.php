<?php

declare(strict_types=1);

namespace KaririCode\Idempotency\Exception;

use KaririCode\Exception\ConfigurationException;

// ── Exception: ClaimNotAcquiredException ─────────────────────────────
// A claim completed or abandoned that begin() did not acquire (5520).
// ─────────────────────────────────────────────────────────────────────

/**
 * complete() or abandon() given a claim whose outcome is not Acquired: a
 * replay, a request still in flight or a reused key holds no lock to
 * complete or give back. The code that drives the claim is wrong, so the
 * family is Configuration, which an API answers with 500.
 *
 * One final class per failure (KaririCode Specification 4.8.1 §8.4,
 * ADR-004): a kariricode/contract Configuration failure, code IDEM_5520
 * (IdempotencyCode::ClaimNotAcquired). Its private constructor fixes the
 * code; each named constructor states one rule. It implements
 * IdempotencyException.
 *
 * Preconditions: built only by its named constructors; a message states
 * the rule and never repeats a value it was given (E-047).
 *
 * Thread-safety: an exception, created per failure.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Idempotency\Core\Idempotency;
 * use KaririCode\Idempotency\Core\Store\InMemoryStore;
 * use KaririCode\Idempotency\Exception\ClaimNotAcquiredException;
 * use KaririCode\Idempotency\Exception\IdempotencyCode;
 * use KaririCode\Idempotency\ValueObject\IdempotencyKey;
 *
 * $idempotency = new Idempotency(new InMemoryStore());
 * $key = new IdempotencyKey('order-991-payment-1');
 * $idempotency->begin($key, 'amount=4990');
 * $second = $idempotency->begin($key, 'amount=4990');   // Outstanding: it holds no lock
 *
 * try {
 *     $idempotency->complete($second, 'receipt-17');
 * } catch (ClaimNotAcquiredException $refused) {
 *     assert($refused->errorCode === IdempotencyCode::ClaimNotAcquired);
 * }
 * assert(isset($refused));
 * ```
 *
 * References: KaririCode Specification 4.8.1 §8.4; ADR-002, ADR-004.
 *
 * @api
 */
final class ClaimNotAcquiredException extends ConfigurationException implements IdempotencyException
{
    private function __construct(string $message)
    {
        parent::__construct(errorCode: IdempotencyCode::ClaimNotAcquired, message: $message);
    }

    public static function notAcquired(): self
    {
        return new self('complete() and abandon() take a claim that begin() acquired or recover() found; any other claim holds nothing to settle.');
    }
}
