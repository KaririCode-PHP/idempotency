<?php

declare(strict_types=1);

namespace KaririCode\Idempotency\Tests\Unit\ValueObject;

use KaririCode\Idempotency\Exception\IdempotencyCode;
use KaririCode\Idempotency\Exception\InvalidKeyException;
use KaririCode\Idempotency\Exception\InvalidSettingException;
use KaririCode\Idempotency\ValueObject\IdempotencyKey;
use KaririCode\Idempotency\ValueObject\KeyFormat;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(KeyFormat::class)]
#[CoversClass(IdempotencyKey::class)]
#[CoversClass(InvalidKeyException::class)]
#[CoversClass(InvalidSettingException::class)]
final class KeyFormatTest extends TestCase
{
    /** @return iterable<string, array{string, bool}> */
    public static function defaultKeys(): iterable
    {
        yield 'a UUID' => ['8e03978e-40d5-43e8-bc93-6894a57f9324', true];
        yield 'the random string of the draft' => ['clkyoesmbgybucifusbbtdsbohtyuuwz', true];
        yield '16 characters, the least' => [str_repeat('a', 16), true];
        yield '255 characters, the most' => [str_repeat('a', 255), true];
        yield 'every unreserved character' => ['AZaz09-._~AZaz09-._~', true];
        yield '15 characters' => [str_repeat('a', 15), false];
        yield '256 characters' => [str_repeat('a', 256), false];
        yield 'a space' => ['abcdefghij klmnop', false];
        yield 'a slash' => ['abcdefghij/klmnop', false];
        yield 'a quote' => ['abcdefghij"klmnop', false];
        yield 'a character beyond ASCII' => ['abcdefghijélmnop', false];
        yield 'a line feed at the end' => ["abcdefghijklmnop\n", false];
        yield 'empty' => ['', false];
    }

    #[Test]
    #[DataProvider('defaultKeys')]
    public function theDefaultFormatTakesSixteenToTwoHundredFiftyFiveUnreservedCharacters(string $key, bool $accepted): void
    {
        self::assertSame($accepted, (new KeyFormat())->accepts($key));
    }

    /** @return iterable<string, array{string, bool}> */
    public static function uuids(): iterable
    {
        yield 'lower case' => ['8e03978e-40d5-43e8-bc93-6894a57f9324', true];
        yield 'upper case' => ['8E03978E-40D5-43E8-BC93-6894A57F9324', true];
        yield 'without hyphens' => ['8e03978e40d543e8bc936894a57f9324', false];
        yield 'in braces' => ['{8e03978e-40d5-43e8-bc93-6894a57f9324}', false];
        yield 'a letter beyond f' => ['8e03978g-40d5-43e8-bc93-6894a57f9324', false];
        yield 'a line feed at the end' => ["8e03978e-40d5-43e8-bc93-6894a57f9324\n", false];
        yield 'a random string of 36 characters' => [str_repeat('a', 36), false];
    }

    #[Test]
    #[DataProvider('uuids')]
    public function theUuidFormatTakesAUuidInItsTextForm(string $key, bool $accepted): void
    {
        $format = KeyFormat::uuid();

        self::assertSame([36, 36, true], [$format->minLength, $format->maxLength, $format->uuid]);
        self::assertSame($accepted, $format->accepts($key));
    }

    #[Test]
    public function lengthsMayBeNarrowed(): void
    {
        $format = new KeyFormat(minLength: 1, maxLength: 4);

        self::assertTrue($format->accepts('a'));
        self::assertTrue($format->accepts('abcd'));
        self::assertFalse($format->accepts('abcde'));
        self::assertFalse((new KeyFormat())->uuid);
    }

    /** @return iterable<string, array{int, int}> */
    public static function badLengths(): iterable
    {
        yield 'no character' => [0, 10];
        yield 'beyond 255' => [16, 256];
        yield 'the least above the most' => [20, 19];
    }

    #[Test]
    #[DataProvider('badLengths')]
    public function lengthsOutOfRangeAreRefused(int $least, int $most): void
    {
        $this->expectExceptionObject(InvalidSettingException::lengthsOutOfRange());

        new KeyFormat(minLength: $least, maxLength: $most);
    }

    #[Test]
    public function aKeyHoldsTheValueItsFormatAccepts(): void
    {
        self::assertSame('clkyoesmbgybucifusbbtdsbohtyuuwz', (new IdempotencyKey('clkyoesmbgybucifusbbtdsbohtyuuwz'))->value);
        self::assertSame('a', (new IdempotencyKey('a', new KeyFormat(minLength: 1)))->value);
    }

    #[Test]
    #[Group('fail-closed')]
    public function aKeyOutOfItsFormatIsRefused(): void
    {
        try {
            new IdempotencyKey('short');
            self::fail('a short key is refused');
        } catch (InvalidKeyException $error) {
            self::assertSame(IdempotencyCode::InvalidKey, $error->errorCode);
            self::assertSame(InvalidKeyException::outOfFormat()->getMessage(), $error->getMessage());
        }

        $this->expectExceptionObject(InvalidKeyException::notAUuid());

        new IdempotencyKey('clkyoesmbgybucifusbbtdsbohtyuuwzabcd', KeyFormat::uuid());
    }
}
