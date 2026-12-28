<?php

declare(strict_types=1);

namespace KaririCode\Idempotency\Exception;

use KaririCode\Exception\RuntimeException;
use Throwable;

// ── Exception: CorruptRecordException ────────────────────────────────
// A stored record that does not read as one (code 5541).
// ─────────────────────────────────────────────────────────────────────

/**
 * A record of the store that does not read as the package writes it: not
 * the JSON of an entry, or a stored response without a status, headers
 * and a body. Another program or another version wrote the key, so the
 * request is not run on a guess. The family is Runtime, which an API
 * answers with 500.
 *
 * One final class per failure (KaririCode Specification 4.8.1 §8.4,
 * ADR-004): a kariricode/contract Runtime failure, code IDEM_5541
 * (IdempotencyCode::CorruptRecord). Its private constructor fixes the
 * code; each named constructor states one rule. It implements
 * IdempotencyException.
 *
 * Preconditions: built only by its named constructors; a message states
 * the rule and never repeats the record it was given (E-047).
 *
 * Thread-safety: an exception, created per failure.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Idempotency\Core\Store\PdoStore;
 * use KaririCode\Idempotency\Exception\CorruptRecordException;
 * use KaririCode\Idempotency\Exception\IdempotencyCode;
 *
 * $pdo = new PDO('sqlite::memory:');
 * $pdo->exec(PdoStore::createTable('sqlite'));
 * $pdo->exec("INSERT INTO idempotency_keys (key_hash, token, fingerprint, claimed_at, locked_until)
 *     VALUES ('pay-991', 'written-by-another-program', '?', 0, 0)");
 *
 * try {
 *     (new PdoStore($pdo))->held('pay-991');
 * } catch (CorruptRecordException $refused) {
 *     assert($refused->errorCode === IdempotencyCode::CorruptRecord);
 * }
 * assert(isset($refused));
 * ```
 *
 * References: KaririCode Specification 4.8.1 §8.4; ADR-002, ADR-003,
 * ADR-004.
 *
 * @api
 */
final class CorruptRecordException extends RuntimeException implements IdempotencyException
{
    private function __construct(string $message, ?Throwable $previous = null)
    {
        parent::__construct(errorCode: IdempotencyCode::CorruptRecord, message: $message, previous: $previous);
    }

    public static function notAnEntry(?Throwable $previous = null): self
    {
        return new self('A stored record is the JSON of an entry: a version, a token, a fingerprint and a payload or null.', $previous);
    }

    public static function notAResponse(?Throwable $previous = null): self
    {
        return new self('A stored response is the JSON of a status, a reason, headers and a body in base64.', $previous);
    }
}
