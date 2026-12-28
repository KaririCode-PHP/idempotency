<?php

declare(strict_types=1);

namespace KaririCode\Idempotency\Exception;

use KaririCode\Exception\CodeBlock;
use KaririCode\Exception\ErrorCode;
use Override;

// ── Exception: IdempotencyCode ───────────────────────────────────────
// The codes of block IDEM 5500–5599 in kariricode/exception's registry.
// ─────────────────────────────────────────────────────────────────────

/**
 * Every code the package throws. 5500–5519 are a key out of its format;
 * 5520–5539 a claim used out of turn; 5540–5569 the store; 5570–5599 a
 * setting of the package. A code is stable: a case is never renumbered or
 * reused (registry rule 4). Each code has its own final class (ADR-004).
 *
 * Preconditions: none.
 *
 * Thread-safety: an enum.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Idempotency\Exception\IdempotencyCode;
 *
 * $code = IdempotencyCode::StoreUnavailable;
 *
 * assert($code->value === 5540 && IdempotencyCode::prefix() === 'IDEM');
 * assert(IdempotencyCode::from(5500) === IdempotencyCode::InvalidKey);
 * ```
 *
 * References: ADR-004; kariricode/exception, CODE-BLOCKS.md.
 *
 * @api
 */
enum IdempotencyCode: int implements ErrorCode
{
    case InvalidKey = 5500;
    case ClaimNotAcquired = 5520;
    case TransactionBoundary = 5521;
    case StoreUnavailable = 5540;
    case CorruptRecord = 5541;
    case InvalidSetting = 5570;

    #[Override]
    public static function prefix(): string
    {
        return 'IDEM';
    }

    #[Override]
    public static function block(): CodeBlock
    {
        return new CodeBlock(5500, 5599);
    }
}
