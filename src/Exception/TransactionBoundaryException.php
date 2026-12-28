<?php

declare(strict_types=1);

namespace KaririCode\Idempotency\Exception;

use KaririCode\Exception\ConfigurationException;

// ── Exception: TransactionBoundaryException ──────────────────────────
// A key on the other side of a transaction from its effect (code 5521).
// ─────────────────────────────────────────────────────────────────────

/**
 * A step of PdoStore that would let a key and its effect end apart: a claim
 * outside a transaction commits before the effect, and a key given back inside
 * one lets the effect commit without it. The code that drives the claim is
 * wrong, so the family is Configuration, which an API answers with 500. The
 * middleware also throws it, to itself, to roll back a response that is not
 * kept.
 *
 * One final class per failure (KaririCode Specification 4.8.1 §8.4,
 * ADR-004): a kariricode/contract Configuration failure, code IDEM_5521
 * (IdempotencyCode::TransactionBoundary). Its private constructor fixes the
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
 * use KaririCode\Idempotency\Core\Store\PdoStore;
 * use KaririCode\Idempotency\Exception\IdempotencyCode;
 * use KaririCode\Idempotency\Exception\TransactionBoundaryException;
 * use KaririCode\Idempotency\ValueObject\Entry;
 *
 * $pdo = new PDO('sqlite::memory:');
 * $pdo->exec(PdoStore::createTable('sqlite'));
 * $pending = new Entry(token: str_repeat('a1', 16), fingerprint: 'order-991');
 *
 * try {
 *     (new PdoStore($pdo))->claim('pay-991', $pending, lockSeconds: 60);   // no transaction
 * } catch (TransactionBoundaryException $refused) {
 *     assert($refused->errorCode === IdempotencyCode::TransactionBoundary);
 * }
 * assert(isset($refused));
 * ```
 *
 * References: KaririCode Specification 4.8.1 §8.4; ADR-004, ADR-006.
 *
 * @api
 */
final class TransactionBoundaryException extends ConfigurationException implements IdempotencyException
{
    private function __construct(string $message)
    {
        parent::__construct(errorCode: IdempotencyCode::TransactionBoundary, message: $message);
    }

    public static function claimOutside(): self
    {
        return new self('PdoStore claims a key inside the transaction of the effect: open the transaction, then claim.');
    }

    public static function releaseInside(): self
    {
        return new self('A key is not given back inside a transaction, where what its request wrote could commit without it: roll the transaction back.');
    }

    public static function endedByTheWork(): self
    {
        return new self('The work ended the transaction of its keys, or the database did and the work went on. What it wrote after that may be committed, so the keys stay without a result.');
    }

    public static function keyLost(): self
    {
        return new self('The request ended the transaction of its key, so its response cannot be kept with what it wrote.');
    }

    public static function responseNotKept(): self
    {
        return new self('A response that asks to try again is not kept: its transaction is rolled back.');
    }

    public static function notRun(): self
    {
        return new self('The transaction given to the middleware did not run the request.');
    }
}
