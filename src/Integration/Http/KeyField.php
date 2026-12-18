<?php

declare(strict_types=1);

namespace KaririCode\Idempotency\Integration\Http;

// ── Parser: KeyField ─────────────────────────────────────────────────
// The value of Idempotency-Key, an Item Structured Field holding a String.
// ─────────────────────────────────────────────────────────────────────

/**
 * Reads the Idempotency-Key field, an Item Structured Field whose bare
 * item is a String (RFC 9651 §3.3.3): spaces around it, the quoted text
 * with `\"` and `\\` escaped, and parameters after it, which are parsed by
 * their grammar and ignored, as RFC 9651 asks of keys a field does not
 * define. A value that breaks the grammar, another bare item, or several
 * values joined with a comma is no key: parsing fails, and the request is
 * treated as malformed (RFC 9651 §4.2).
 *
 * Preconditions: the field lines joined with ", ", as
 * ServerRequestInterface::getHeaderLine() gives them.
 *
 * Thread-safety: stateless.
 *
 * Side effects: none.
 *
 * Example:
 *
 *     KeyField::parse('"8e03978e-40d5-43e8-bc93-6894a57f9324"');   // '8e03978e-40d5-43e8-bc93-6894a57f9324'
 *     KeyField::parse('8e03978e');                                  // null: a Token, not a String
 *
 * References: RFC 9651 §3.3, §4.2.3; draft-ietf-httpapi-idempotency-key-header-09
 * §2.1; ADR-003.
 *
 * @internal
 */
final readonly class KeyField
{
    /**
     * sf-item with a String bare item: the string in group 1; parameters
     * with any bare item as their value (Integer, Decimal, String, Token,
     * Byte Sequence, Boolean, Date, Display String).
     */
    private const string ITEM = '/\A *"((?:[\x20\x21\x23-\x5B\x5D-\x7E]|\\\\["\\\\])*)"'
        . '(?:; *[a-z*][a-z0-9_\-.*]*(?:=(?:-?[0-9]{1,12}\.[0-9]{1,3}|-?[0-9]{1,15}|"(?:[\x20\x21\x23-\x5B\x5D-\x7E]|\\\\["\\\\])*"'
        . '|[A-Za-z*][!#$%&\'*+\-.^_`|~0-9A-Za-z:\/]*|:[A-Za-z0-9+\/=]*:|\?[01]|@-?[0-9]{1,15}|%"(?:[\x20\x21\x23\x24\x26-\x5B\x5D-\x7E]|%[0-9a-f]{2})*"))?)* *\z/';

    /** An escape of a String: a backslash and the quote or backslash it stands for. */
    private const string ESCAPE = '/\\\\(["\\\\])/';

    /** The String the field holds, unescaped; null for anything else. */
    public static function parse(string $field): ?string
    {
        return preg_match(self::ITEM, $field, $match) === 1 ? (string) preg_replace(self::ESCAPE, '$1', $match[1]) : null;
    }
}
