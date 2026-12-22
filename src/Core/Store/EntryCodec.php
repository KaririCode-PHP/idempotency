<?php

declare(strict_types=1);

namespace KaririCode\Idempotency\Core\Store;

use JsonException;
use KaririCode\Idempotency\Exception\CorruptRecordException;
use KaririCode\Idempotency\Exception\IdempotencyException;
use KaririCode\Idempotency\ValueObject\Entry;

// ── Codec: EntryCodec ────────────────────────────────────────────────
// An entry as the text a shared store keeps, and back.
// ─────────────────────────────────────────────────────────────────────

/**
 * Writes an entry as the text RedisStore keeps, and reads it back: JSON of
 * a version, the token, and the fingerprint and payload in base64, so any
 * bytes survive. The same entry always gives the same text, which lets a
 * script compare what a key holds with the pending entry of a claim
 * without reading JSON.
 *
 * Preconditions: none.
 *
 * Thread-safety: stateless.
 *
 * Side effects: none.
 *
 * Example:
 *
 *     EntryCodec::decode(EntryCodec::encode($entry)) == $entry;   // true
 *
 * References: RFC 8259; RFC 4648 §4; ADR-002.
 *
 * @internal
 */
final readonly class EntryCodec
{
    private const int VERSION = 1;

    /** A token: what Idempotency::begin() draws, 32 hexadecimal digits. */
    private const string TOKEN = '/\A[0-9a-f]{32}\z/';

    public static function encode(Entry $entry): string
    {
        return json_encode([
            'v' => self::VERSION,
            'token' => $entry->token,
            'fingerprint' => base64_encode($entry->fingerprint),
            'payload' => $entry->payload === null ? null : base64_encode($entry->payload),
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }

    /**
     * @throws IdempotencyException 5541 for text that is not an entry this codec wrote
     */
    public static function decode(string $record): Entry
    {
        try {
            return self::entry(json_decode($record, true, 2, JSON_THROW_ON_ERROR));
        } catch (JsonException $error) {
            throw CorruptRecordException::notAnEntry($error);
        }
    }

    /**
     * The entry of the columns a table keeps: the token, and the
     * fingerprint and the payload in base64.
     *
     * @throws IdempotencyException 5541 for columns that are not those of an entry
     */
    public static function ofColumns(mixed $token, mixed $fingerprint, mixed $payload): Entry
    {
        return new Entry(
            token: self::token($token),
            fingerprint: self::bytes($fingerprint) ?? throw CorruptRecordException::notAnEntry(),
            payload: self::bytes($payload),
        );
    }

    /** @throws IdempotencyException 5541 for something else than the members of an entry */
    private static function entry(mixed $data): Entry
    {
        if (!is_array($data) || ($data['v'] ?? null) !== self::VERSION) {
            throw CorruptRecordException::notAnEntry();
        }

        return self::ofColumns(token: $data['token'] ?? null, fingerprint: $data['fingerprint'] ?? null, payload: $data['payload'] ?? null);
    }

    /** @throws IdempotencyException 5541 for something else than 32 hexadecimal digits */
    private static function token(mixed $value): string
    {
        return is_string($value) && preg_match(self::TOKEN, $value) === 1 ? $value : throw CorruptRecordException::notAnEntry();
    }

    /** @throws IdempotencyException 5541 for a value that is neither null nor base64 */
    private static function bytes(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $bytes = is_string($value) ? base64_decode($value, true) : false;

        return $bytes === false ? throw CorruptRecordException::notAnEntry() : $bytes;
    }
}
