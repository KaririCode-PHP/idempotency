<?php

declare(strict_types=1);

namespace KaririCode\Idempotency\Exception;

use KaririCode\Exception\ConfigurationException;

// ── Exception: InvalidSettingException ───────────────────────────────
// A setting of the package out of its rules (code 5570).
// ─────────────────────────────────────────────────────────────────────

/**
 * A setting the application gave the package that breaks its rules: how
 * long a key lives or stays locked, the lengths of a key format, the
 * methods the middleware guards, the page that documents the keys, or the
 * prefix of the Redis keys. The code that sets the package up is wrong,
 * so the family is Configuration, which an API answers with 500.
 *
 * One final class per failure (KaririCode Specification 4.8.1 §8.4,
 * ADR-004): a kariricode/contract Configuration failure, code IDEM_5570
 * (IdempotencyCode::InvalidSetting). Its private constructor fixes the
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
 * use KaririCode\Idempotency\Exception\IdempotencyCode;
 * use KaririCode\Idempotency\Exception\InvalidSettingException;
 *
 * try {
 *     new Idempotency(new InMemoryStore(), ttlSeconds: 0);
 * } catch (InvalidSettingException $refused) {
 *     assert($refused->errorCode === IdempotencyCode::InvalidSetting);
 * }
 * assert(isset($refused));
 * ```
 *
 * References: KaririCode Specification 4.8.1 §8.4; ADR-002, ADR-003,
 * ADR-004.
 *
 * @api
 */
final class InvalidSettingException extends ConfigurationException implements IdempotencyException
{
    private function __construct(string $message)
    {
        parent::__construct(errorCode: IdempotencyCode::InvalidSetting, message: $message);
    }

    public static function ttlOutOfRange(): self
    {
        return new self('A completed key lives from 1 second to 30 days (2592000 seconds).');
    }

    public static function lockOutOfRange(): self
    {
        return new self('A key in flight stays locked from 1 second to 1 day (86400 seconds), and no longer than a completed key lives.');
    }

    public static function lengthsOutOfRange(): self
    {
        return new self('A key format takes from 1 to 255 characters, the least not above the most.');
    }

    public static function methodsNotTokens(): self
    {
        return new self('The middleware guards a list of one or more HTTP methods, each a token, such as "POST" or "PATCH".');
    }

    public static function documentationNotAbsolute(): self
    {
        return new self('The page that documents the keys is an absolute http or https URI without whitespace, quotes or "<>".');
    }

    public static function prefixOutOfRules(): self
    {
        return new self('The prefix of the Redis keys is 1 to 64 printable ASCII characters without spaces.');
    }

    public static function tableOutOfRules(): self
    {
        return new self('The table of the keys is named with 1 to 63 letters, digits or "_", the first not a digit.');
    }

    public static function driverNotSupported(): self
    {
        return new self('PdoStore keeps its keys in PostgreSQL, MySQL, MariaDB or SQLite.');
    }

    public static function transactionMissing(): self
    {
        return new self('The store keeps a key in the transaction of its request: give the middleware that transaction.');
    }

    public static function transactionWithoutStore(): self
    {
        return new self('A transaction rolls back no key of a store outside its database: give the middleware a store such as PdoStore, or no transaction.');
    }

    public static function formNotReadable(): self
    {
        return new self('The fields of a multipart form that was parsed into an object cannot be told: give the middleware a fingerprint of its own.');
    }

    public static function storeNotRecoverable(): self
    {
        return new self('recover() needs a store that keeps a request that was cut off, such as PdoStore; this one gives its key back.');
    }

    public static function serviceNotBound(): self
    {
        return new self('IdempotencyServiceProvider needs the PSR-17 factories of responses and streams in the container, each bound to its interface.');
    }
}
