<?php

declare(strict_types=1);

namespace KaririCode\Idempotency\Tests\Unit\Core\Store;

use KaririCode\Idempotency\Core\Store\EntryCodec;
use KaririCode\Idempotency\Exception\CorruptRecordException;
use KaririCode\Idempotency\Exception\IdempotencyCode;
use KaririCode\Idempotency\ValueObject\Entry;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(EntryCodec::class)]
#[CoversClass(CorruptRecordException::class)]
#[UsesClass(Entry::class)]
final class EntryCodecTest extends TestCase
{
    private const string TOKEN = 'abababababababababababababababab';

    #[Test]
    public function theColumnsOfATableAreAnEntry(): void
    {
        self::assertEquals(new Entry(self::TOKEN, "\x00f", "\xFFp"), EntryCodec::ofColumns(token: self::TOKEN, fingerprint: base64_encode("\x00f"), payload: base64_encode("\xFFp")));
        self::assertEquals(new Entry(self::TOKEN, 'f'), EntryCodec::ofColumns(token: self::TOKEN, fingerprint: base64_encode('f'), payload: null));
    }

    #[Test]
    public function anEntryReadsBackAsItWasWrittenWhateverItsBytes(): void
    {
        $pending = new Entry(self::TOKEN, "\xFF\x00 fingerprint");
        $done = $pending->completedWith("\x00\xC3( payload \n");

        self::assertEquals($pending, EntryCodec::decode(EntryCodec::encode($pending)));
        self::assertEquals($done, EntryCodec::decode(EntryCodec::encode($done)));
        self::assertSame(EntryCodec::encode($done->pending()), EntryCodec::encode($pending), 'the same entry gives the same text');
        self::assertSame('{"v":1,"token":"' . self::TOKEN . '","fingerprint":"' . base64_encode("\xFF\x00 fingerprint") . '","payload":null}', EntryCodec::encode($pending));
        self::assertEquals(new Entry(self::TOKEN, ''), EntryCodec::decode(EntryCodec::encode(new Entry(self::TOKEN, ''))));
    }

    /** @return iterable<string, array{string}> */
    public static function notEntries(): iterable
    {
        $fingerprint = base64_encode('f');

        yield 'not JSON' => ['garbage'];
        yield 'a list' => ['[1]'];
        yield 'nested deeper than an entry' => ['{"v":1,"token":"' . self::TOKEN . '","fingerprint":["f"],"payload":null}'];
        yield 'no version' => ['{"token":"' . self::TOKEN . '","fingerprint":"' . $fingerprint . '","payload":null}'];
        yield 'another version' => ['{"v":2,"token":"' . self::TOKEN . '","fingerprint":"' . $fingerprint . '","payload":null}'];
        yield 'a version as text' => ['{"v":"1","token":"' . self::TOKEN . '","fingerprint":"' . $fingerprint . '","payload":null}'];
        yield 'no token' => ['{"v":1,"fingerprint":"' . $fingerprint . '","payload":null}'];
        yield 'a token in capitals' => ['{"v":1,"token":"' . strtoupper(self::TOKEN) . '","fingerprint":"' . $fingerprint . '","payload":null}'];
        yield 'a token with a line feed' => ['{"v":1,"token":"' . self::TOKEN . '\n","fingerprint":"' . $fingerprint . '","payload":null}'];
        yield 'a token as a number' => ['{"v":1,"token":7,"fingerprint":"' . $fingerprint . '","payload":null}'];
        yield 'no fingerprint' => ['{"v":1,"token":"' . self::TOKEN . '","payload":null}'];
        yield 'a fingerprint not in base64' => ['{"v":1,"token":"' . self::TOKEN . '","fingerprint":"%%","payload":null}'];
        yield 'a payload not in base64' => ['{"v":1,"token":"' . self::TOKEN . '","fingerprint":"' . $fingerprint . '","payload":"%%"}'];
        yield 'a payload as a number' => ['{"v":1,"token":"' . self::TOKEN . '","fingerprint":"' . $fingerprint . '","payload":7}'];
    }

    #[Test]
    #[Group('fail-closed')]
    #[DataProvider('notEntries')]
    public function textThatIsNoEntryIsCorrupt(string $record): void
    {
        try {
            EntryCodec::decode($record);
            self::fail('a record that is no entry is refused');
        } catch (CorruptRecordException $error) {
            self::assertSame(IdempotencyCode::CorruptRecord, $error->errorCode);
            self::assertSame(CorruptRecordException::notAnEntry()->getMessage(), $error->getMessage());
        }
    }

    /** @return iterable<string, array{string}> */
    public static function notJson(): iterable
    {
        yield 'cut short' => ['{'];
        yield 'nested deeper than an entry, refused by the parser' => ['{"v":1,"token":"' . self::TOKEN . '","fingerprint":["f"],"payload":null}'];
    }

    #[Test]
    #[Group('fail-closed')]
    #[DataProvider('notJson')]
    public function aRecordTheParserRefusesKeepsItsFailure(string $record): void
    {
        try {
            EntryCodec::decode($record);
            self::fail('a record that is no JSON of an entry is refused');
        } catch (CorruptRecordException $error) {
            self::assertInstanceOf(\JsonException::class, $error->getPrevious());
        }
    }
}
