<?php

declare(strict_types=1);

namespace KaririCode\Idempotency\Exception;

use KaririCode\Exception\ConfigurationException;

// ── Exception: TransactionRequiredException ──────────────────────────
// A key claimed in a database without a transaction open (5521).
// ─────────────────────────────────────────────────────────────────────

/**
 * A claim of PdoStore outside a transaction would commit before the effect
 * it guards, so a crash between the two would leave a key that no result
 * follows. The code that drives the claim is wrong, so the family is
 * Configuration, which an API answers with 500.
 *
 * One final class per failure (KaririCode Specification 4.8.1 §8.4,
 * ADR-004): a kariricode/contract Configuration failure, code IDEM_5521
 * (IdempotencyCode::TransactionRequired). Its private constructor fixes the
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
 *     $store->claim($key, $pending, lockSeconds: 60);   // TransactionRequiredException IDEM_5521
 *
 * References: KaririCode Specification 4.8.1 §8.4; ADR-004, ADR-006.
 *
 * @api
 */
final class TransactionRequiredException extends ConfigurationException implements IdempotencyException
{
    private function __construct(string $message)
    {
        parent::__construct(errorCode: IdempotencyCode::TransactionRequired, message: $message);
    }

    public static function forClaim(): self
    {
        return new self('PdoStore claims a key inside the transaction of the effect: open the transaction, then claim.');
    }
}
