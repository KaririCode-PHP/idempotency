<?php

declare(strict_types=1);

namespace KaririCode\Idempotency\Exception;

use KaririCode\Exception\RuntimeException;
use Throwable;

// ── Exception: StoreUnavailableException ─────────────────────────────
// A store that did not answer, or answered wrong (code 5540).
// ─────────────────────────────────────────────────────────────────────

/**
 * The store of the keys could not claim, complete or release one: the
 * connection failed, the server refused the command, or the reply had a
 * shape no script of the package returns. Nothing tells whether the key is
 * in use, so the request is not run: idempotency fails closed. The family
 * is Runtime, which an API answers with 500.
 *
 * One final class per failure (KaririCode Specification 4.8.1 §8.4,
 * ADR-004): a kariricode/contract Runtime failure, code IDEM_5540
 * (IdempotencyCode::StoreUnavailable). Its private constructor fixes the
 * code; each named constructor states one rule. It implements
 * IdempotencyException.
 *
 * Preconditions: built only by its named constructors; a message states
 * the rule and never repeats what the server said (E-047): the cause is
 * the previous exception.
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
 * use KaririCode\Idempotency\Exception\StoreUnavailableException;
 *
 * $store = new PdoStore(new PDO('sqlite::memory:'));   // the table was never created
 *
 * try {
 *     $store->held('pay-991');
 * } catch (StoreUnavailableException $refused) {
 *     assert($refused->errorCode === IdempotencyCode::StoreUnavailable);
 * }
 * assert(isset($refused));   // fail closed: do not run the request
 * ```
 *
 * References: KaririCode Specification 4.8.1 §8.4; ADR-002, ADR-004.
 *
 * @api
 */
final class StoreUnavailableException extends RuntimeException implements IdempotencyException
{
    private function __construct(string $message, ?Throwable $previous = null)
    {
        parent::__construct(errorCode: IdempotencyCode::StoreUnavailable, message: $message, previous: $previous);
    }

    public static function unreachable(Throwable $previous): self
    {
        return new self('The store of idempotency keys could not be reached.', $previous);
    }

    public static function statementFailed(Throwable $previous): self
    {
        return new self('The database of the idempotency keys failed a statement.', $previous);
    }

    public static function keyVanished(): self
    {
        return new self('The database neither kept a key nor showed what holds it: send the request again.');
    }

    public static function commandRejected(): self
    {
        return new self('The store of idempotency keys refused a command.');
    }

    public static function malformedReply(): self
    {
        return new self('The store of idempotency keys answered with a reply no script of the package returns.');
    }
}
