<?php

declare(strict_types=1);

namespace KaririCode\Idempotency\Tests\Conformance;

use DirectoryIterator;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The project structure of the KaririCode Specification (§31), measured
 * over the folders rather than asserted in prose: src/ holds only the
 * roles of the structure, and tests/ only the three suites and what they
 * share. A folder outside the lists fails here.
 */
#[CoversNothing]
final class ProjectStructureTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../..';

    /** §31: the roles of src/, plus Enum and Attribute for the enums and the attributes. */
    private const array SOURCE = ['Attribute', 'Configuration', 'Contract', 'Core', 'Enum', 'Event', 'Exception', 'Integration', 'Provider', 'ValueObject'];

    /** §31: the three suites; Documentation holds the prelude kcode runs the examples with, Fixture and Support what the suites share. */
    private const array TESTS = ['Conformance', 'Documentation', 'Fixture', 'Integration', 'Support', 'Unit'];

    #[Test]
    public function sourceHoldsOnlyTheRolesOfTheStructure(): void
    {
        self::assertSame([], array_values(array_diff(self::folders('src'), self::SOURCE)));
    }

    #[Test]
    public function theTestDirectoryHoldsOnlyTheSuitesAndWhatTheyShare(): void
    {
        self::assertSame([], array_values(array_diff(self::folders('tests'), self::TESTS)));
    }

    /**
     * @return list<string> the folders directly under the directory, sorted
     */
    private static function folders(string $directory): array
    {
        $folders = [];

        foreach (new DirectoryIterator(self::ROOT . '/' . $directory) as $entry) {
            if ($entry->isDir() && !$entry->isDot()) {
                $folders[] = $entry->getFilename();
            }
        }

        sort($folders);

        return $folders;
    }
}
