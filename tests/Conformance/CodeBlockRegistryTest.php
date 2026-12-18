<?php

declare(strict_types=1);

namespace KaririCode\Idempotency\Tests\Conformance;

use KaririCode\Exception\ErrorCodeTable;
use KaririCode\Idempotency\Exception\IdempotencyCode;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * IdempotencyCode against the ecosystem registry of record, CODE-BLOCKS.md
 * of kariricode/exception, read from the installed package (ADR-004).
 */
#[CoversNothing]
final class CodeBlockRegistryTest extends TestCase
{
    private const string REGISTRY = __DIR__ . '/../../vendor/kariricode/exception/CODE-BLOCKS.md';

    #[Test]
    public function idempotencyCodeIsAValidCodeTable(): void
    {
        $table = new ErrorCodeTable(IdempotencyCode::class);

        self::assertSame('IDEM', $table->prefix);
        self::assertSame([5500, 5599], [$table->block->first, $table->block->last]);
    }

    #[Test]
    public function theRegistryGivesThisPackageItsBlockAndPrefix(): void
    {
        $rows = array_values(array_filter(
            file(self::REGISTRY, FILE_IGNORE_NEW_LINES) ?: [],
            static fn(string $line): bool => str_contains($line, '| kariricode/idempotency |'),
        ));

        self::assertCount(1, $rows, 'one block for kariricode/idempotency');
        self::assertMatchesRegularExpression('/\A\| 5500–5599 \| IDEM \| kariricode\/idempotency \| (released|claimed) \|/u', $rows[0]);
    }

    #[Test]
    public function codesFollowTheDocumentedLayout(): void
    {
        $ranges = [
            'a key out of its format' => [5500, 5519],
            'a claim used out of turn' => [5520, 5539],
            'the store' => [5540, 5569],
            'a setting of the package' => [5570, 5599],
        ];

        foreach (IdempotencyCode::cases() as $case) {
            $inRange = array_filter($ranges, static fn(array $range): bool => $case->value >= $range[0] && $case->value <= $range[1]);
            self::assertCount(1, $inRange, $case->name . ' sits in a documented range');
        }

        self::assertCount(5, IdempotencyCode::cases());
    }
}
