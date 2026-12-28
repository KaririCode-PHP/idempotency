<?php

declare(strict_types=1);

namespace KaririCode\Idempotency\Tests\Unit\Integration\Http;

use KaririCode\Http\Core\Factory\HttpFactory;
use KaririCode\Idempotency\Exception\CorruptRecordException;
use KaririCode\Idempotency\Exception\IdempotencyCode;
use KaririCode\Idempotency\Integration\Http\ResponseRecord;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(ResponseRecord::class)]
#[CoversClass(CorruptRecordException::class)]
final class ResponseRecordTest extends TestCase
{
    #[Test]
    public function aResponseIsReplayedByteForByte(): void
    {
        $factory = new HttpFactory();
        $body = "\x00\xC3( binary \n body";
        $response = $factory->createResponse(201, 'Created Here')
            ->withHeader('Location', '/orders/7')
            ->withHeader('Content-Type', 'application/json')
            ->withAddedHeader('X-Values', 'a')
            ->withAddedHeader('X-Values', "b\xE9");

        $again = ResponseRecord::response(ResponseRecord::payload($response, $body), $factory, $factory);

        self::assertSame(201, $again->getStatusCode());
        self::assertSame('Created Here', $again->getReasonPhrase());
        self::assertSame(['Location' => ['/orders/7'], 'Content-Type' => ['application/json'], 'X-Values' => ['a', "b\xE9"]], $again->getHeaders());
        self::assertSame($body, (string) $again->getBody());
    }

    #[Test]
    #[Group('fail-closed')]
    public function fieldsOfOneConnectionOrSessionAreNotReplayed(): void
    {
        $factory = new HttpFactory();
        $response = $factory->createResponse(200)
            ->withHeader('Connection', 'close')
            ->withHeader('Date', 'Fri, 18 Dec 2026 12:00:00 GMT')
            ->withHeader('Keep-Alive', 'timeout=5')
            ->withHeader('Proxy-Connection', 'keep-alive')
            ->withHeader('set-cookie', 'session=abc')
            ->withHeader('TE', 'trailers')
            ->withHeader('Trailer', 'Expires')
            ->withHeader('Transfer-Encoding', 'chunked')
            ->withHeader('Upgrade', 'websocket')
            ->withHeader('ETag', '"7"');

        $again = ResponseRecord::response(ResponseRecord::payload($response, ''), $factory, $factory);

        self::assertSame(['ETag' => ['"7"']], $again->getHeaders());
        self::assertSame('', (string) $again->getBody());
    }

    /** @return iterable<string, array{string}> */
    public static function notResponses(): iterable
    {
        $body = base64_encode('x');
        $reason = base64_encode('OK');

        yield 'not JSON' => ['garbage'];
        yield 'a list' => ['[200]'];
        yield 'no status' => ['{"reason":"' . $reason . '","headers":[],"body":"' . $body . '"}'];
        yield 'a status as text' => ['{"status":"200","reason":"' . $reason . '","headers":[],"body":"' . $body . '"}'];
        yield 'a status below 100' => ['{"status":99,"reason":"' . $reason . '","headers":[],"body":"' . $body . '"}'];
        yield 'a status above 599' => ['{"status":600,"reason":"' . $reason . '","headers":[],"body":"' . $body . '"}'];
        yield 'no headers' => ['{"status":200,"reason":"' . $reason . '","body":"' . $body . '"}'];
        yield 'headers as a map' => ['{"status":200,"reason":"' . $reason . '","headers":{"a":["' . $body . '"]},"body":"' . $body . '"}'];
        yield 'a field that is no pair' => ['{"status":200,"reason":"' . $reason . '","headers":["Location"],"body":"' . $body . '"}'];
        yield 'a field name that is no token' => ['{"status":200,"reason":"' . $reason . '","headers":[["Bad Name",["' . $body . '"]]],"body":"' . $body . '"}'];
        yield 'an empty field name' => ['{"status":200,"reason":"' . $reason . '","headers":[["",["' . $body . '"]]],"body":"' . $body . '"}'];
        yield 'field values as a map' => ['{"status":200,"reason":"' . $reason . '","headers":[["X",{"a":"' . $body . '"}]],"body":"' . $body . '"}'];
        yield 'a field value not in base64' => ['{"status":200,"reason":"' . $reason . '","headers":[["X",["%%"]]],"body":"' . $body . '"}'];
        yield 'no reason' => ['{"status":200,"headers":[],"body":"' . $body . '"}'];
        yield 'a body not in base64' => ['{"status":200,"reason":"' . $reason . '","headers":[],"body":"%%"}'];
        yield 'nested deeper than a response' => ['{"status":200,"reason":"' . $reason . '","headers":[["X",[["' . $body . '"]]]],"body":"' . $body . '"}'];
    }

    #[Test]
    #[Group('fail-closed')]
    #[DataProvider('notResponses')]
    public function aPayloadThisCodecDidNotWriteIsCorrupt(string $payload): void
    {
        $factory = new HttpFactory();

        try {
            ResponseRecord::response($payload, $factory, $factory);
            self::fail('a payload that is no response is refused');
        } catch (CorruptRecordException $error) {
            self::assertSame(IdempotencyCode::CorruptRecord, $error->errorCode);
            self::assertSame(CorruptRecordException::notAResponse()->getMessage(), $error->getMessage());
        }
    }

    /** @return iterable<string, array{string}> */
    public static function notJson(): iterable
    {
        yield 'cut short' => ['{'];
        yield 'nested deeper than a response, refused by the parser' => ['{"status":200,"reason":"","headers":[["X",[["eA=="]]]],"body":""}'];
    }

    #[Test]
    #[Group('fail-closed')]
    #[DataProvider('notJson')]
    public function aPayloadTheParserRefusesKeepsItsFailure(string $payload): void
    {
        $factory = new HttpFactory();

        try {
            ResponseRecord::response($payload, $factory, $factory);
            self::fail('a payload that is no JSON of a response is refused');
        } catch (CorruptRecordException $error) {
            self::assertInstanceOf(\JsonException::class, $error->getPrevious());
        }
    }

    #[Test]
    public function aFieldNamedByDigitsAndTheEdgeStatusesAreReplayed(): void
    {
        $factory = new HttpFactory();

        foreach ([100, 599] as $status) {
            $response = $factory->createResponse($status)->withHeader('123', 'digits');
            $again = ResponseRecord::response(ResponseRecord::payload($response, ''), $factory, $factory);

            self::assertSame([$status, ['123' => ['digits']]], [$again->getStatusCode(), $again->getHeaders()]);
        }
    }
}
