<?php

declare(strict_types=1);

namespace KaririCode\Idempotency\Tests\Conformance;

use JsonException;
use KaririCode\Exception\ConfigurationException;
use KaririCode\Exception\ProtocolException;
use KaririCode\Exception\RuntimeException;
use KaririCode\Idempotency\Exception\IdempotencyException;
use PhpToken;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionEnum;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionType;
use ReflectionUnionType;

/**
 * KaririCode Specification 4.6.0 and ARFA 1.3 conformance of src/
 * (§29.2): every rule runs over every type, so conformance is measured
 * rather than asserted in prose. The accepted deviations are listed here,
 * each with its decision record, and the rules fail when the list and the
 * code drift apart.
 */
#[CoversNothing]
final class SpecConformanceTest extends TestCase
{
    private const string SOURCE = __DIR__ . '/../../src';

    private const string ROOT = __DIR__ . '/../..';

    private const string NAMESPACE = 'KaririCode\Idempotency';

    /** The families of kariricode/exception the failures of this package belong to (ADR-004). */
    private const array FAMILIES = [ConfigurationException::class, ProtocolException::class, RuntimeException::class];

    /** The types only the package itself uses: the codecs of the stored records, the transaction of a work, the parser of the field and the default clock (ADR-002, ADR-003). */
    private const array INTERNAL = ['Core/Store/EntryCodec.php', 'Core/Store/GuardedTransaction.php', 'Core/SystemClock.php', 'Integration/Http/KeyField.php', 'Integration/Http/ResponseRecord.php'];

    /** ARFA 1.3 E-003: the enums whose values an outside contract reads, the error codes. */
    private const array BACKED_ENUMS = ['Exception/IdempotencyCode.php'];

    /**
     * The classes that hold mutable state, each with its decision record:
     * the memory store keeps the keys of one process, which is what it is
     * for (ADR-002), and the store in a transaction knows what the work that
     * it runs claimed, and how its connection was before (ADR-006).
     */
    private const array MUTABLE = ['Core/Store/GuardedTransaction.php', 'Core/Store/InMemoryStore.php', 'Core/Store/PdoStore.php'];

    /**
     * Where each namespace from outside the package may be imported (§31):
     * kariricode/exception in the exceptions, kariricode/contract in the
     * provider, PSR-20 in the core that reads the time, PSR-7, PSR-15 and
     * PSR-17 at the HTTP edge and in the provider that wires it, and nothing
     * else: the claims and the stores need no HTTP (ARFA 1.3 P4, ADR-001).
     */
    private const array IMPORTS = [
        'KaririCode\\Contract' => ['Provider/'],
        'KaririCode\\Exception' => ['Exception/'],
        'Psr\\Clock' => ['Core/'],
        'Psr\\Http' => ['Integration/Http/', 'Provider/'],
    ];

    private const array ADR_SECTIONS = ['Context', 'Decision', 'Consequences', 'Alternatives Considered', 'References'];

    /** Comment criteria C2–C5 of §17; C1 is the summary that opens the docblock. */
    private const array COMMENT_MARKERS = ['Preconditions:', 'Thread-safety:', 'Side effects:', 'Example', 'References:'];

    /** The gates of §29.1, each a composer script. */
    private const array QUALITY_GATES = ['test', 'test-conformance', 'phpstan', 'psalm', 'cs-check', 'complexity', 'perf-audit', 'mutation', 'security', 'sbom', 'check'];

    private const int MARKER_WIDTH = 72;

    // ── Files ────────────────────────────────────────────────────────────

    #[Test]
    public function eachFileDeclaresStrictTypesItsNamespaceAndOneTypeNamedAfterIt(): void
    {
        $found = [];

        foreach (self::files() as $relative => $file) {
            $source = (string) file_get_contents($file);
            $namespace = self::NAMESPACE . (dirname($relative) === '.' ? '' : '\\' . str_replace('/', '\\', dirname($relative)));
            $declared = preg_match_all('/^(?:final |abstract |readonly )*(?:class|interface|trait|enum) (\w+)/m', $source, $names);

            if (!str_starts_with($source, "<?php\n\ndeclare(strict_types=1);\n\nnamespace {$namespace};\n")) {
                $found[] = $relative . ': strict types and namespace ' . $namespace;
            }

            if ($declared !== 1 || $names[1][0] !== basename($file, '.php')) {
                $found[] = $relative . ': one type named after the file';
            }
        }

        self::assertSame([], $found);
        self::assertCount(26, self::types(), 'src/ holds the 26 types of SPEC-001 §2');
    }

    #[Test]
    public function sectionMarkersAreSeventyTwoColumnsWide(): void
    {
        $found = [];
        $markers = 0;

        foreach ([...self::files(), ...self::files(self::ROOT . '/tests')] as $relative => $file) {
            foreach (explode("\n", (string) file_get_contents($file)) as $number => $line) {
                if (str_starts_with(ltrim($line), '// ─')) {
                    ++$markers;

                    if (mb_strlen(ltrim($line)) !== self::MARKER_WIDTH) {
                        $found[] = $relative . ':' . ($number + 1);
                    }
                }
            }
        }

        self::assertGreaterThan(0, $markers);
        self::assertSame([], $found);
    }

    #[Test]
    public function everyDirectoryIsANamespaceSegment(): void
    {
        foreach (['src', 'tests'] as $root) {
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator(self::ROOT . '/' . $root, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::SELF_FIRST,
            );

            foreach ($iterator as $entry) {
                if ($entry instanceof \SplFileInfo && $entry->isDir()) {
                    self::assertMatchesRegularExpression('/\A[A-Z][A-Za-z0-9]*\z/', $entry->getFilename(), $entry->getPathname());
                }
            }
        }
    }

    // ── The compatibility promise ────────────────────────────────────────

    #[Test]
    public function everyTypeCarriesOneTierAndOnlyTheCodecsTheParserAndTheClockAreInternal(): void
    {
        $found = [];
        $internal = [];

        foreach (self::types() as $relative => $type) {
            $docblock = (string) $type->getDocComment();
            $tiers = preg_match_all('/^\s*\*\s*@(api|experimental|internal)\b/m', $docblock);

            if ($tiers !== 1) {
                $found[] = $relative . ': ' . $tiers . ' tiers (§32.3)';
            }

            if (str_contains($docblock, '@internal')) {
                $internal[] = $relative;
            }
        }

        self::assertSame([], $found);
        self::assertSame(self::INTERNAL, $internal, 'SPEC-001 §2: every other type is @api');
    }

    #[Test]
    public function anApiSignatureExposesOnlyApiTypes(): void
    {
        $internal = array_map(static fn(string $relative): string => self::className($relative), self::INTERNAL);
        $found = [];

        foreach (self::types() as $relative => $type) {
            if (in_array(needle: $relative, haystack: self::INTERNAL, strict: true)) {
                continue;
            }

            foreach (self::ownMethods($type) as $method) {
                if (!$method->isPublic()) {
                    continue;
                }

                $types = [$method->getReturnType(), ...array_map(static fn(\ReflectionParameter $parameter): ?ReflectionType => $parameter->getType(), $method->getParameters())];

                foreach (array_intersect(self::names($types), $internal) as $name) {
                    $found[] = $type->getShortName() . '::' . $method->getName() . ' exposes ' . $name;
                }
            }
        }

        self::assertSame([], $found, '§32.3: an @api signature exposes only @api types');
    }

    // ── Types ────────────────────────────────────────────────────────────

    #[Test]
    public function everyClassIsFinalAndEveryClassButTheExceptionsAndTheMemoryStoreIsReadonly(): void
    {
        $found = [];
        $mutable = [];

        foreach (self::types() as $relative => $type) {
            if ($type->isInterface() || $type->isEnum()) {
                continue;
            }

            if (!$type->isFinal()) {
                $found[] = $relative . ': final';
            }

            if (!$type->isReadOnly() && !$type->isSubclassOf(\Throwable::class)) {
                $mutable[] = $relative;
            }
        }

        self::assertSame([], $found);
        self::assertSame(self::MUTABLE, $mutable, 'readonly (§12, no shared mutable state), but the listed deviations');
    }

    #[Test]
    public function readonlyClassesDeclareNoHooksAndDoNotRepeatTheModifier(): void
    {
        foreach (self::types() as $relative => $type) {
            if (!$type->isReadOnly()) {
                continue;
            }

            foreach ($type->getProperties() as $property) {
                self::assertFalse($property->hasHooks(), $relative . '::$' . $property->getName() . ' (E-040)');
            }

            $readonly = array_filter(PhpToken::tokenize((string) file_get_contents(self::SOURCE . '/' . $relative)), static fn(PhpToken $token): bool => $token->is(T_READONLY));
            self::assertCount(1, $readonly, $relative . ': readonly repeated inside a readonly class');
        }
    }

    #[Test]
    public function stateIsNeverStaticAndConstantsAreTyped(): void
    {
        $found = [];

        foreach (self::types() as $relative => $type) {
            foreach ($type->getProperties() as $property) {
                if ($property->isStatic()) {
                    $found[] = $relative . '::$' . $property->getName() . ': static state (§18)';
                }
            }

            foreach ($type->getReflectionConstants() as $constant) {
                if ($constant->getDeclaringClass()->getName() === $type->getName() && !$constant->isEnumCase() && !$constant->hasType()) {
                    $found[] = $relative . '::' . $constant->getName() . ': untyped constant';
                }
            }

            if (preg_match('/^\s*static \$/m', (string) file_get_contents(self::SOURCE . '/' . $relative)) === 1) {
                $found[] = $relative . ': static variable';
            }
        }

        self::assertSame([], $found);
    }

    #[Test]
    public function namesAndMethodsAvoidTheForbiddenPatterns(): void
    {
        $found = [];

        foreach (self::types() as $relative => $type) {
            if (preg_match('/(?:Interface|Manager|Helper|Utils?)\z/', $type->getShortName()) === 1) {
                $found[] = $relative . ': forbidden suffix (§16.3, §18)';
            }

            foreach (self::ownMethods($type) as $method) {
                array_push($found, ...self::methodNameViolations($relative, $method));
            }
        }

        self::assertSame([], $found);
    }

    /** @return list<string> */
    private static function methodNameViolations(string $relative, ReflectionMethod $method): array
    {
        $found = [];
        $name = $method->getName();

        if (preg_match('/\Aget(?:[A-Z_]|\z)/', $name) === 1 && $method->getNumberOfParameters() === 0) {
            $found[] = $relative . '::' . $name . ': zero-argument getter (§18)';
        }

        if (preg_match('/\Aset[A-Z]/', $name) === 1) {
            $found[] = $relative . '::' . $name . ': setter (§18)';
        }

        if (in_array(needle: strtolower($name), haystack: ['toarray', 'fromarray', 'jsonserialize', 'tojson'], strict: true)) {
            $found[] = $relative . '::' . $name . ': serializes itself (§18)';
        }

        if (str_starts_with($name, '__') && $name !== '__construct') {
            $found[] = $relative . '::' . $name . ': magic method (§29.2)';
        }

        return $found;
    }

    /** §30: no method takes an `object`; a parameter names the type it needs. */
    #[Test]
    public function noMethodTakesAnObject(): void
    {
        $found = [];

        foreach (self::types() as $relative => $type) {
            foreach (self::ownMethods($type) as $method) {
                foreach ($method->getParameters() as $parameter) {
                    if ((string) $parameter->getType() === 'object') {
                        $found[] = $relative . '::' . $method->getName() . '($' . $parameter->getName() . ')';
                    }
                }
            }
        }

        self::assertSame([], $found);
    }

    /** ARFA 1.3 E-003: an enum is pure unless an outside contract reads its values, and says which. */
    #[Test]
    public function enumsArePureUnlessAnOutsideContractReadsTheirValues(): void
    {
        $enums = 0;

        foreach (self::types() as $relative => $type) {
            $name = $type->getName();

            if (!enum_exists($name)) {
                continue;
            }

            ++$enums;
            $backed = in_array(needle: $relative, haystack: self::BACKED_ENUMS, strict: true);
            self::assertSame($backed, (new ReflectionEnum($name))->isBacked(), $relative . ': E-003');

            if ($backed && $relative !== 'Exception/IdempotencyCode.php') {
                self::assertStringContainsString('E-003', (string) $type->getDocComment(), $relative . ': the reason is written down');
            }
        }

        self::assertSame(2, $enums);
    }

    /** A pattern anchors its end with `\z`: `$` also matches before a trailing newline. */
    #[Test]
    public function patternsAnchorTheEndWithBackslashZ(): void
    {
        $patterns = 0;

        foreach (self::files() as $relative => $file) {
            foreach (PhpToken::tokenize((string) file_get_contents($file)) as $token) {
                if ($token->is(T_CONSTANT_ENCAPSED_STRING) && preg_match("#\\A'/.*/[a-z]*'\\z#s", $token->text) === 1) {
                    ++$patterns;
                    self::assertDoesNotMatchRegularExpression("#\\$/[a-z]*'\\z#", $token->text, $relative);
                }
            }
        }

        self::assertGreaterThan(0, $patterns);
    }

    #[Test]
    public function sourceAvoidsSuppressionDuckTypingAndDebugConstructs(): void
    {
        $found = [];

        foreach (self::files() as $relative => $file) {
            foreach (PhpToken::tokenize((string) file_get_contents($file)) as $token) {
                if ($token->text === '@' || $token->is([T_EVAL, T_PRINT, T_EXIT, T_GLOBAL])) {
                    $found[] = $relative . ': ' . $token->text;
                }

                $calls = ['var_dump', 'print_r', 'var_export', 'debug_zval_refcount', 'error_log', 'method_exists', 'property_exists', 'call_user_func', 'call_user_func_array', 'extract', 'unserialize'];

                if ($token->is(T_STRING) && in_array(needle: strtolower($token->text), haystack: $calls, strict: true)) {
                    $found[] = $relative . ': ' . $token->text;
                }
            }
        }

        self::assertSame([], $found);
    }

    // ── Errors ───────────────────────────────────────────────────────────

    #[Test]
    public function onlyTheExceptionsExtendAClassAndTheyExtendAFamilyBase(): void
    {
        $exceptions = [];

        foreach (self::types() as $relative => $type) {
            $parent = $type->getParentClass();

            if ($parent === false) {
                continue;
            }

            self::assertContains($parent->getName(), self::FAMILIES, $relative . ': composition, not inheritance (§18); an exception extends its family base (ADR-005)');
            self::assertTrue($type->implementsInterface(IdempotencyException::class), $relative . ' carries the marker');
            $exceptions[] = $type->getShortName();
        }

        sort($exceptions);
        self::assertSame([
            'ClaimNotAcquiredException', 'CorruptRecordException', 'InvalidKeyException', 'InvalidSettingException', 'StoreUnavailableException', 'TransactionBoundaryException',
        ], $exceptions, 'one final class per code (ADR-004)');
    }

    #[Test]
    public function exceptionsAreBuiltOnlyByTheirNamedConstructors(): void
    {
        $found = [];

        foreach (self::files() as $relative => $file) {
            preg_match_all('/\bnew\s+\\\\?(\w+(?:Exception|Error))\s*\(/', (string) file_get_contents($file), $creations);

            foreach ($creations[1] as $class) {
                if (!str_starts_with($relative, 'Exception/' . $class . '.php')) {
                    $found[] = $relative . ': ' . $class;
                }
            }

            foreach (self::ownMethods(self::types()[$relative]) as $method) {
                if ($method->isConstructor() && self::types()[$relative]->isSubclassOf(\Throwable::class) && !$method->isPrivate()) {
                    $found[] = $relative . ': a public constructor';
                }
            }
        }

        self::assertSame([], $found, 'a failure is thrown through the named constructors of its exception, whose constructors are private');
    }

    #[Test]
    public function importsStayWhereTheyBelong(): void
    {
        $found = [];
        $imports = 0;

        foreach (self::files() as $relative => $file) {
            preg_match_all('/^use ([A-Za-z]+(?:\\\\[A-Za-z]+)*)\\\\[A-Za-z]+(?: as [A-Za-z]+)?;/m', (string) file_get_contents($file), $matches);

            foreach ($matches[1] as $namespace) {
                if (!str_contains($namespace, '\\') || str_starts_with($namespace . '\\', self::NAMESPACE . '\\')) {
                    continue;
                }

                ++$imports;
                $prefixes = array_values(array_filter(array_keys(self::IMPORTS), static fn(string $prefix): bool => $namespace === $prefix || str_starts_with($namespace, $prefix . '\\')));
                $places = $prefixes === [] ? [] : self::IMPORTS[$prefixes[0]];

                if (array_filter($places, static fn(string $place): bool => str_starts_with($relative, $place)) === []) {
                    $found[] = $relative . ': ' . $namespace;
                }
            }
        }

        self::assertGreaterThan(0, $imports);
        self::assertSame([], $found, 'the claims and the stores depend on no HTTP library (§31, ADR-001)');
    }

    // ── Docblocks and records ────────────────────────────────────────────

    #[Test]
    public function docblocksMeetTheFiveCriteria(): void
    {
        $missing = [];

        foreach (self::types() as $relative => $type) {
            $docblock = (string) $type->getDocComment();
            $summary = trim((string) preg_replace('#^/\*\*\s*\*\s*#', '', $docblock));

            if ($docblock === '' || preg_match('/\A(?:Represents|This (?:class|interface|enum)|Class|Interface)\b/', $summary) === 1) {
                $missing[] = $relative . ': C1 states the domain role';
            }

            foreach (self::COMMENT_MARKERS as $marker) {
                if (!str_contains($docblock, $marker)) {
                    $missing[] = $relative . ': ' . $marker;
                }
            }

            if (preg_match('/@(?:package|author|license|copyright|version)\b/', $docblock) === 1) {
                $missing[] = $relative . ': authorship tag';
            }
        }

        self::assertSame([], $missing);
    }

    #[Test]
    public function adrAndSpecReferencesResolve(): void
    {
        $missing = [];
        $adrs = array_map(static fn(string $file): string => substr(basename($file), 0, 7), self::glob('/docs/adr/ADR-*.md'));
        $spec = (string) file_get_contents(self::ROOT . '/docs/spec/SPEC-001-idempotency.md');

        foreach (self::files() as $relative => $file) {
            $source = (string) file_get_contents($file);
            preg_match_all('/(?<!Specification )\b(ADR-\d{3})\b/', $source, $references);

            foreach (array_unique($references[1]) as $adr) {
                if (!in_array(needle: $adr, haystack: $adrs, strict: true)) {
                    $missing[] = $relative . ': ' . $adr;
                }
            }

            preg_match_all('/SPEC-001 §(\d+(?:\.\d+)?)/', $source, $sections);

            foreach (array_unique($sections[1]) as $section) {
                if (preg_match('/^#{2,3} ' . preg_quote($section, '/') . '\. /m', $spec) !== 1) {
                    $missing[] = $relative . ': SPEC-001 §' . $section;
                }
            }
        }

        self::assertSame([], $missing, 'all ADR/SPEC references intact (§29.2)');
    }

    #[Test]
    public function adrsFollowTheCanonicalSections(): void
    {
        $adrs = self::glob('/docs/adr/ADR-[0-9][0-9][0-9]-*.md');
        self::assertCount(7, $adrs);

        foreach ($adrs as $adr) {
            preg_match_all('/^## (.+)$/m', (string) file_get_contents($adr), $sections);
            $order = array_values(array_intersect($sections[1], self::ADR_SECTIONS));

            self::assertSame(self::ADR_SECTIONS, $order, basename($adr));
        }
    }

    // ── Package metadata and supply chain ────────────────────────────────

    #[Test]
    public function theRuntimeDependsOnTheContractTheExceptionsAndThePsrInterfacesAlone(): void
    {
        $composer = self::composer();

        self::assertSame(
            ['php' => '^8.4', 'kariricode/contract' => '^3.0', 'kariricode/exception' => '^3.0', 'psr/clock' => '^1.0', 'psr/http-factory' => '^1.1', 'psr/http-message' => '^2.0', 'psr/http-server-handler' => '^1.0', 'psr/http-server-middleware' => '^1.0'],
            self::at($composer, 'require'),
            'Spec §31: the families of kariricode/exception, the container of kariricode/contract and the interfaces of PSR-7, PSR-15, PSR-17 and PSR-20 (ADR-001, ADR-004, ADR-007)',
        );
        // The KaririCode implementation used to test the PSR edge, never a QA tool:
        // the toolchain comes from devkit.php.
        self::assertSame(['kariricode/http' => '^6.1.0'], self::at($composer, 'require-dev'));
        self::assertSame(['ext-pdo', 'ext-redis'], array_keys((array) self::at($composer, 'suggest')));
        self::assertSame(
            ['arfa' => ['version' => '1.3', 'level' => 1], 'asvs' => ['version' => '5.0', 'level' => 1], 'spec' => '4.11.0', 'error-code-range' => 'IDEM 5500–5599'],
            self::at($composer, 'extra', 'kariricode'),
            '§29.3 G4 and E-044',
        );

        $scripts = self::at($composer, 'scripts');
        self::assertIsArray($scripts);

        foreach (self::QUALITY_GATES as $gate) {
            self::assertArrayHasKey($gate, $scripts, 'composer ' . $gate);
        }
    }

    #[Test]
    public function supplyChainIsPinned(): void
    {
        self::assertDoesNotMatchRegularExpression('#^/?composer\.lock$#m', (string) file_get_contents(self::ROOT . '/.gitignore'), 'composer.lock is committed (§32)');
        $workflows = self::glob('/.github/workflows/*.yml');
        self::assertNotEmpty($workflows);
        $actions = 0;

        foreach ($workflows as $workflow) {
            foreach (file($workflow) ?: [] as $number => $line) {
                $where = basename($workflow) . ':' . ($number + 1);

                if (preg_match('/^\s*(?:-\s*)?uses:\s*(\S+)/', $line, $match) === 1) {
                    ++$actions;
                    self::assertMatchesRegularExpression('/@[0-9a-f]{40}\z/', $match[1], $where . ': action pinned by commit SHA');
                }

                if (preg_match('/^\s*image:\s*(\S+)/', $line, $match) === 1) {
                    self::assertMatchesRegularExpression('/@sha256:[0-9a-f]{64}\z/', $match[1], $where . ': image pinned by digest');
                }
            }
        }

        self::assertGreaterThan(0, $actions);
    }

    // ── Helpers ──────────────────────────────────────────────────────────

    /**
     * @param list<ReflectionType|null> $types
     *
     * @return list<string> the class names the types name
     */
    private static function names(array $types): array
    {
        $names = [];

        foreach ($types as $type) {
            foreach ($type instanceof ReflectionUnionType ? $type->getTypes() : [$type] as $member) {
                if ($member instanceof ReflectionNamedType && !$member->isBuiltin()) {
                    $names[] = $member->getName();
                }
            }
        }

        return $names;
    }

    /**
     * @return array<string, string> path relative to the root given => absolute path
     */
    private static function files(string $root = self::SOURCE): array
    {
        $files = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));

        foreach ($iterator as $file) {
            if ($file instanceof \SplFileInfo && $file->getExtension() === 'php') {
                $files[str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1))] = $file->getPathname();
            }
        }

        ksort($files);

        return $files;
    }

    private static function className(string $relative): string
    {
        return self::NAMESPACE . '\\' . str_replace('/', '\\', substr($relative, 0, -4));
    }

    /**
     * @return array<string, ReflectionClass<object>> by path relative to src/
     */
    private static function types(): array
    {
        $types = [];

        foreach (array_keys(self::files()) as $relative) {
            $name = self::className($relative);

            if (class_exists($name) || interface_exists($name) || enum_exists($name)) {
                $types[$relative] = new ReflectionClass($name);
            }
        }

        return $types;
    }

    /**
     * @param ReflectionClass<object> $type
     *
     * @return list<ReflectionMethod> the methods $type declares itself
     */
    private static function ownMethods(ReflectionClass $type): array
    {
        return array_values(array_filter(
            $type->getMethods(),
            static fn(ReflectionMethod $method): bool => $method->getDeclaringClass()->getName() === $type->getName(),
        ));
    }

    /** @return list<string> */
    private static function glob(string $pattern): array
    {
        $paths = glob(self::ROOT . $pattern);

        return $paths === false ? [] : $paths;
    }

    /** @return array<mixed> */
    private static function composer(): array
    {
        try {
            $composer = json_decode((string) file_get_contents(self::ROOT . '/composer.json'), true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException $error) {
            self::fail('composer.json is not valid JSON: ' . $error->getMessage());
        }

        self::assertIsArray($composer);

        return $composer;
    }

    private static function at(mixed $data, string ...$keys): mixed
    {
        foreach ($keys as $key) {
            if (!is_array($data) || !array_key_exists($key, $data)) {
                return null;
            }

            $data = $data[$key];
        }

        return $data;
    }
}
