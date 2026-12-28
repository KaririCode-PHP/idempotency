<?php

declare(strict_types=1);

namespace KaririCode\Idempotency\Tests\Unit\Integration\Http;

use KaririCode\Idempotency\Integration\Http\KeyField;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(KeyField::class)]
final class KeyFieldTest extends TestCase
{
    /** @return iterable<string, array{string, string}> */
    public static function strings(): iterable
    {
        yield 'the UUID of the draft' => ['"8e03978e-40d5-43e8-bc93-6894a57f9324"', '8e03978e-40d5-43e8-bc93-6894a57f9324'];
        yield 'spaces around' => ['  "abc"  ', 'abc'];
        yield 'empty' => ['""', ''];
        yield 'an escaped quote and backslash' => ['"a\"b\\\\c"', 'a"b\c'];
        yield 'an escaped backslash before an escaped quote' => ['"\\\\\""', '\"'];
        yield 'every printable ASCII character' => ['" !#$%&\'()*+,-./0123456789:;<=>?@AZ[]^_`az{|}~"', ' !#$%&\'()*+,-./0123456789:;<=>?@AZ[]^_`az{|}~'];
        yield 'a parameter without a value' => ['"abc";a', 'abc'];
        yield 'parameters of every bare item' => ['"abc";i=-12;d=1.5;s="x\"y";t=*tok/en:x;b=:aGk=:;f=?0;n=@-1;u=%"%c3%a9 x"', 'abc'];
        yield 'spaces after a semicolon' => ['"abc";  a=1; b', 'abc'];
        yield 'the longest integer and decimal' => ['"abc";i=999999999999999;d=-999999999999.999', 'abc'];
    }

    #[Test]
    #[DataProvider('strings')]
    public function aStringItemGivesItsTextUnescaped(string $field, string $text): void
    {
        self::assertSame($text, KeyField::parse($field));
    }

    /** @return iterable<string, array{string}> */
    public static function notStrings(): iterable
    {
        yield 'nothing' => [''];
        yield 'a token' => ['8e03978e-40d5-43e8-bc93-6894a57f9324'];
        yield 'an integer' => ['7'];
        yield 'a byte sequence' => [':aGk=:'];
        yield 'two values joined' => ['"a", "b"'];
        yield 'an unclosed string' => ['"abc'];
        yield 'a quote inside' => ['"a"b"'];
        yield 'an escape of another character' => ['"a\nb"'];
        yield 'a backslash at the end' => ['"abc\"'];
        yield 'a tab inside' => ["\"a\tb\""];
        yield 'a character beyond ASCII' => ['"é"'];
        yield 'a line feed after it' => ["\"abc\"\n"];
        yield 'a tab before it' => ["\t\"abc\""];
        yield 'a space before a parameter' => ['"abc" ;a=1'];
        yield 'a parameter key in capitals' => ['"abc";A=1'];
        yield 'a parameter key that starts with a digit' => ['"abc";1a=1'];
        yield 'an empty parameter value' => ['"abc";a='];
        yield 'a decimal with four fractional digits' => ['"abc";d=1.1234'];
        yield 'an integer of sixteen digits' => ['"abc";i=1234567890123456'];
        yield 'a decimal of thirteen integer digits' => ['"abc";d=1234567890123.5'];
        yield 'a boolean other than 0 or 1' => ['"abc";b=?2'];
        yield 'a display string in capitals' => ['"abc";u=%"%C3%A9"'];
        yield 'a trailing semicolon' => ['"abc";'];
        yield 'an inner list' => ['("a" "b")'];
    }

    #[Test]
    #[Group('fail-closed')]
    #[DataProvider('notStrings')]
    public function anythingElseIsNoKey(string $field): void
    {
        self::assertNull(KeyField::parse($field));
    }
}
