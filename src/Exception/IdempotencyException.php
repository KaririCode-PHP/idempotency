<?php

declare(strict_types=1);

namespace KaririCode\Idempotency\Exception;

use KaririCode\Exception\ErrorCode;
use Throwable;

// ── Exception: IdempotencyException ──────────────────────────────────
// The marker every exception of the package implements.
// ─────────────────────────────────────────────────────────────────────

/**
 * Catches every failure of the package in one place, whichever family of
 * kariricode/exception it belongs to, with its `IdempotencyCode`.
 *
 * Preconditions: none.
 *
 * Thread-safety: an interface.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Idempotency\Exception\IdempotencyCode;
 * use KaririCode\Idempotency\Exception\IdempotencyException;
 * use KaririCode\Idempotency\ValueObject\IdempotencyKey;
 *
 * try {
 *     new IdempotencyKey('short');
 * } catch (IdempotencyException $refused) {   // any failure of the package
 *     assert($refused->errorCode === IdempotencyCode::InvalidKey);
 * }
 * assert(isset($refused));
 * ```
 *
 * References: ADR-004.
 *
 * @api
 */
interface IdempotencyException extends Throwable
{
    public ErrorCode $errorCode { get; }
}
