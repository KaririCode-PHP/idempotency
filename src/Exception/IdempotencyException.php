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
 *     try { $claim = $idempotency->begin($key, $fingerprint); } catch (IdempotencyException $e) { $log->error($e->getMessage()); }
 *
 * References: ADR-004.
 *
 * @api
 */
interface IdempotencyException extends Throwable
{
    public ErrorCode $errorCode { get; }
}
