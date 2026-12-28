<?php

declare(strict_types=1);

namespace KaririCode\Idempotency\ValueObject;

use KaririCode\Idempotency\Exception\IdempotencyException;
use KaririCode\Idempotency\Exception\InvalidSettingException;

// ── Value: KeyFormat ─────────────────────────────────────────────────
// The format of the keys an API publishes and checks.
// ─────────────────────────────────────────────────────────────────────

/**
 * The format an API publishes for its idempotency keys and checks before
 * it uses one: from minLength to maxLength characters of the unreserved
 * set of RFC 3986 (letters, digits, "-", ".", "_", "~"), or a UUID in its
 * text form. The draft leaves the format to the API and asks it to publish
 * one and check every key against it, since a key that is short or guessed
 * lets one client reach the stored response of another. The default, 16 to
 * 255 characters, takes UUIDs and the random strings clients send.
 *
 * Preconditions: 1 <= minLength <= maxLength <= 255.
 *
 * Thread-safety: immutable.
 *
 * Side effects: none.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Idempotency\ValueObject\KeyFormat;
 *
 * $format = new KeyFormat(minLength: 16, maxLength: 64);
 *
 * assert($format->accepts('order-991-payment-1'));
 * assert(!$format->accepts('order-991'));                          // too short to be safe
 * assert(!KeyFormat::uuid()->accepts('order-991-payment-1'));
 * ```
 *
 * References: draft-ietf-httpapi-idempotency-key-header-09 §2.2, §5;
 * RFC 3986 §2.3; RFC 9562 §4; ADR-001.
 *
 * @api
 */
final readonly class KeyFormat
{
    /** The longest key a format takes. */
    public const int LONGEST = 255;

    /** The unreserved characters of RFC 3986 §2.3. */
    private const string UNRESERVED = '/\A[A-Za-z0-9\-._~]+\z/';

    /** A UUID in its text form (RFC 9562 §4), in either letter case. */
    private const string UUID = '/\A[0-9A-Fa-f]{8}-[0-9A-Fa-f]{4}-[0-9A-Fa-f]{4}-[0-9A-Fa-f]{4}-[0-9A-Fa-f]{12}\z/';

    /**
     * @throws IdempotencyException 5570 for lengths out of 1 to 255, or the least above the most
     */
    public function __construct(
        public int $minLength = 16,
        public int $maxLength = self::LONGEST,
        public bool $uuid = false,
    ) {
        if ($minLength < 1 || $maxLength > self::LONGEST || $minLength > $maxLength) {
            throw InvalidSettingException::lengthsOutOfRange();
        }
    }

    /** The format that takes a UUID and nothing else. */
    public static function uuid(): self
    {
        return new self(minLength: 36, maxLength: 36, uuid: true);
    }

    public function accepts(string $key): bool
    {
        if ($this->uuid) {
            return preg_match(self::UUID, $key) === 1;
        }

        $length = strlen($key);

        return $length >= $this->minLength && $length <= $this->maxLength && preg_match(self::UNRESERVED, $key) === 1;
    }
}
