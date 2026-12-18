<?php

declare(strict_types=1);

namespace KaririCode\Idempotency\Integration\Http;

use JsonException;
use KaririCode\Idempotency\Exception\CorruptRecordException;
use KaririCode\Idempotency\Exception\IdempotencyException;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamFactoryInterface;

// ── Codec: ResponseRecord ────────────────────────────────────────────
// A response as the payload a key keeps, and the response it replays.
// ─────────────────────────────────────────────────────────────────────

/**
 * Writes the response of a request as the payload its key keeps, and
 * builds the response a repeated request gets from it: the status, the
 * reason phrase, the header fields and the body, byte for byte. The
 * hop-by-hop fields (RFC 9110 §7.6.1), Set-Cookie and Date are left out:
 * the first belong to one connection, a cookie to one session, and the
 * date to the moment a response is sent. Texts are kept in base64, so any
 * byte a field or a body holds survives the JSON.
 *
 * Preconditions: the body given is the whole body of the response.
 *
 * Thread-safety: stateless.
 *
 * Side effects: none.
 *
 * Example:
 *
 *     $payload = ResponseRecord::payload($response, (string) $response->getBody());
 *     $again = ResponseRecord::response($payload, $responses, $streams);
 *
 * References: RFC 9110 §7.6.1, §15; RFC 6265 §4.1; ADR-003.
 *
 * @internal
 */
final readonly class ResponseRecord
{
    /** A field name: a token (RFC 9110 §5.1). */
    private const string NAME = '/\A[!#$%&\'*+\-.^_`|~0-9A-Za-z]+\z/';

    /** The fields a replay does not repeat, in lower case. */
    private const array LEFT_OUT = ['connection', 'date', 'keep-alive', 'proxy-connection', 'set-cookie', 'te', 'trailer', 'transfer-encoding', 'upgrade'];

    public static function payload(ResponseInterface $response, string $body): string
    {
        $fields = [];

        foreach ($response->getHeaders() as $name => $values) {
            if (!in_array(needle: strtolower((string) $name), haystack: self::LEFT_OUT, strict: true)) {
                $fields[] = [(string) $name, array_map(base64_encode(...), $values)];
            }
        }

        return json_encode([
            'status' => $response->getStatusCode(),
            'reason' => base64_encode($response->getReasonPhrase()),
            'headers' => $fields,
            'body' => base64_encode($body),
        ], JSON_THROW_ON_ERROR);
    }

    /**
     * @throws IdempotencyException 5541 for a payload this codec did not write
     */
    public static function response(string $payload, ResponseFactoryInterface $responses, StreamFactoryInterface $streams): ResponseInterface
    {
        try {
            return self::build(data: json_decode($payload, true, 5, JSON_THROW_ON_ERROR), responses: $responses, streams: $streams);
        } catch (JsonException $error) {
            throw CorruptRecordException::notAResponse($error);
        }
    }

    /** @throws IdempotencyException 5541 for something else than a status, a reason, fields and a body */
    private static function build(mixed $data, ResponseFactoryInterface $responses, StreamFactoryInterface $streams): ResponseInterface
    {
        if (!is_array($data)) {
            throw CorruptRecordException::notAResponse();
        }

        $fields = self::items($data['headers'] ?? null);
        $response = $responses->createResponse(self::status($data['status'] ?? null), self::bytes($data['reason'] ?? null))
            ->withBody($streams->createStream(self::bytes($data['body'] ?? null)));

        foreach (array_keys($fields) as $index) {
            [$name, $values] = self::field($fields[$index]);
            $response = $response->withHeader($name, $values);
        }

        return $response;
    }

    /** @throws IdempotencyException 5541 for something else than a status of 100 to 599 */
    private static function status(mixed $value): int
    {
        return is_int($value) && $value >= 100 && $value <= 599 ? $value : throw CorruptRecordException::notAResponse();
    }

    /**
     * @return list<mixed>
     *
     * @throws IdempotencyException 5541 for something else than a list
     */
    private static function items(mixed $value): array
    {
        return is_array($value) && array_is_list($value) ? $value : throw CorruptRecordException::notAResponse();
    }

    /**
     * @return array{string, list<string>}
     *
     * @throws IdempotencyException 5541 for something else than a name and its values in base64
     */
    private static function field(mixed $field): array
    {
        $pair = self::items($field);

        return [self::name($pair[0] ?? null), array_map(self::bytes(...), self::items($pair[1] ?? null))];
    }

    /** @throws IdempotencyException 5541 for a name that is no token */
    private static function name(mixed $value): string
    {
        return is_string($value) && preg_match(self::NAME, $value) === 1 ? $value : throw CorruptRecordException::notAResponse();
    }

    /** @throws IdempotencyException 5541 for a value that is not base64 */
    private static function bytes(mixed $value): string
    {
        $bytes = is_string($value) ? base64_decode($value, true) : false;

        return $bytes === false ? throw CorruptRecordException::notAResponse() : $bytes;
    }
}
