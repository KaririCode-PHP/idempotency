<?php

declare(strict_types=1);

namespace KaririCode\Idempotency\Tests\Integration\Core\Store;

use KaririCode\Idempotency\Core\Idempotency;
use KaririCode\Idempotency\Core\Store\EntryCodec;
use KaririCode\Idempotency\Core\Store\PdoStore;
use KaririCode\Idempotency\Core\SystemClock;
use KaririCode\Idempotency\Enum\Outcome;
use KaririCode\Idempotency\Exception\CorruptRecordException;
use KaririCode\Idempotency\Exception\IdempotencyException;
use KaririCode\Idempotency\Exception\InvalidSettingException;
use KaririCode\Idempotency\Exception\StoreUnavailableException;
use KaririCode\Idempotency\Exception\TransactionRequiredException;
use KaririCode\Idempotency\Tests\Support\ManualClock;
use KaririCode\Idempotency\ValueObject\Claim;
use KaririCode\Idempotency\ValueObject\Entry;
use KaririCode\Idempotency\ValueObject\IdempotencyKey;
use KaririCode\Idempotency\ValueObject\KeyFormat;
use Override;
use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

/**
 * SPEC-001 §4: PdoStore in the transaction of an effect, against SQLite in
 * a file, and against the PostgreSQL and the MySQL or MariaDB whose DSNs
 * are in IDEMPOTENCY_PGSQL and IDEMPOTENCY_MYSQL. Without a DSN its cases
 * are skipped; CI gives both.
 */
#[CoversClass(PdoStore::class)]
#[CoversClass(TransactionRequiredException::class)]
#[UsesClass(EntryCodec::class)]
#[UsesClass(SystemClock::class)]
#[UsesClass(Entry::class)]
#[UsesClass(Idempotency::class)]
#[UsesClass(Claim::class)]
#[UsesClass(IdempotencyKey::class)]
#[UsesClass(KeyFormat::class)]
#[UsesClass(CorruptRecordException::class)]
#[UsesClass(InvalidSettingException::class)]
#[UsesClass(StoreUnavailableException::class)]
final class PdoStoreTest extends TestCase
{
    private const string TOKEN = '0123456789abcdef0123456789abcdef';

    private const string OTHER = 'ffffffffffffffffffffffffffffffff';

    private const int SECOND = 1_000_000;

    /** What a request took, so that its second transaction does not wait longer than a test should. */
    private const array SHORT_WAIT = ['pgsql' => "SET lock_timeout = '150ms'", 'mysql' => 'SET innodb_lock_wait_timeout = 1', 'sqlite' => 'PRAGMA busy_timeout = 50'];

    private string $file;

    private string $table;

    /** @var array<string, PDO> */
    private array $connections = [];

    /** @return iterable<string, array{string}> */
    public static function databases(): iterable
    {
        yield 'SQLite' => ['sqlite'];
        yield 'PostgreSQL' => ['pgsql'];
        yield 'MySQL or MariaDB' => ['mysql'];
    }

    #[Override]
    protected function setUp(): void
    {
        $this->file = sys_get_temp_dir() . '/idempotency-' . bin2hex(random_bytes(6)) . '.sqlite';
        $this->table = 'keys_' . bin2hex(random_bytes(6));
    }

    #[Override]
    protected function tearDown(): void
    {
        foreach ($this->connections as $pdo) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
        }

        foreach ($this->connections as $pdo) {
            $pdo->exec('DROP TABLE IF EXISTS ' . $this->table);
            $pdo->exec('DROP TABLE IF EXISTS ' . $this->table . '_books');
        }

        $this->connections = [];
        @unlink($this->file);
    }

    #[Test]
    #[DataProvider('databases')]
    public function aKeyIsClaimedOnceThenCompletedThenNamesItsResult(string $driver): void
    {
        $pdo = $this->database($driver);
        $store = new PdoStore($pdo, $this->table, new ManualClock());
        $pending = new Entry(self::TOKEN, "\x00fingerprint");

        $pdo->beginTransaction();
        self::assertNull($store->claim('k', $pending, lockSeconds: 30));
        self::assertEquals($pending, $store->claim('k', $pending, lockSeconds: 30), 'the key is held, whoever asks');
        self::assertEquals($pending, $store->claim('k', new Entry(self::OTHER, 'other'), lockSeconds: 30));
        self::assertTrue($store->complete('k', $pending->completedWith("\xFFcreated"), ttlSeconds: 60));
        $pdo->commit();

        $pdo->beginTransaction();
        self::assertEquals($pending->completedWith("\xFFcreated"), $store->claim('k', new Entry(self::OTHER, 'other'), lockSeconds: 30));
        self::assertNull($store->claim('another', new Entry(self::OTHER, 'other'), lockSeconds: 30), 'another key is free');
        $pdo->commit();
    }

    #[Test]
    #[DataProvider('databases')]
    public function aClaimOutsideATransactionIsRefusedAndWritesNothing(string $driver): void
    {
        $pdo = $this->database($driver);
        $store = new PdoStore($pdo, $this->table);

        try {
            $store->claim('k', new Entry(self::TOKEN, 'f'), lockSeconds: 30);
            self::fail('a claim that commits before its effect');
        } catch (TransactionRequiredException $refused) {
            self::assertSame(5521, $refused->getCode());
        }

        self::assertSame(0, $this->rows($pdo));
    }

    #[Test]
    #[DataProvider('databases')]
    public function theEffectItsKeyAndItsResultCommitTogetherOrNotAtAll(string $driver): void
    {
        $pdo = $this->database($driver);
        $idempotency = new Idempotency(new PdoStore($pdo, $this->table));

        $pdo->beginTransaction();
        $lost = $this->begin($idempotency, 'order 7');
        self::assertSame(Outcome::Acquired, $lost->outcome);
        $this->addBook($pdo);
        self::assertTrue($idempotency->complete($lost, 'book 1'));
        $pdo->rollBack();

        self::assertSame([0, 0], [$this->rows($pdo), $this->books($pdo)], 'a crash before the commit leaves nothing');

        $pdo->beginTransaction();
        $kept = $this->begin($idempotency, 'order 7');
        self::assertSame(Outcome::Acquired, $kept->outcome, 'so the same request runs for the first time');
        $this->addBook($pdo);
        self::assertTrue($idempotency->complete($kept, 'book 1'));
        $pdo->commit();

        $pdo->beginTransaction();
        $repeated = $this->begin($idempotency, 'order 7');
        $pdo->commit();

        self::assertSame([Outcome::Replayed, 'book 1'], [$repeated->outcome, $repeated->payload]);
        self::assertSame([1, 1], [$this->rows($pdo), $this->books($pdo)]);
    }

    #[Test]
    #[DataProvider('databases')]
    public function timeEndsTheResultAndNeverTheIdentityOfTheOperation(string $driver): void
    {
        $pdo = $this->database($driver);
        $clock = new ManualClock();
        $idempotency = new Idempotency(new PdoStore($pdo, $this->table, $clock), ttlSeconds: 60);

        $pdo->beginTransaction();
        $idempotency->complete($this->begin($idempotency, 'order 7'), 'book 1');
        $clock->advance(60 * self::SECOND - 1);
        self::assertSame(Outcome::Replayed, $this->begin($idempotency, 'order 7')->outcome, 'the last microsecond of its time');

        $clock->advance(1);
        $expired = $this->begin($idempotency, 'order 7');
        self::assertSame([Outcome::Expired, null, null], [$expired->outcome, $expired->payload, $expired->entry]);

        $clock->advance(100 * 365 * 86_400 * self::SECOND);
        self::assertSame(Outcome::Expired, $this->begin($idempotency, 'order 7')->outcome, 'a hundred years do not make it new');
        self::assertSame(Outcome::Mismatched, $this->begin($idempotency, 'order 8')->outcome, 'and its digest still guards it');
        $pdo->commit();
    }

    #[Test]
    #[DataProvider('databases')]
    public function aCommittedClaimWithoutAResultStaysUntilTheApplicationSettlesIt(string $driver): void
    {
        $pdo = $this->database($driver);
        $clock = new ManualClock();
        $store = new PdoStore($pdo, $this->table, $clock);
        $idempotency = new Idempotency($store, lockSeconds: 1);

        $pdo->beginTransaction();
        $cut = $this->begin($idempotency, 'order 7');
        $pdo->commit();
        $clock->advance(365 * 86_400 * self::SECOND);

        $pdo->beginTransaction();
        self::assertSame(Outcome::Outstanding, $this->begin($idempotency, 'order 7')->outcome, 'the end of its lock frees nothing');
        self::assertTrue($idempotency->complete($cut, 'book 1'), 'the application found the book');
        self::assertSame(Outcome::Replayed, $this->begin($idempotency, 'order 7')->outcome);
        $pdo->commit();

        $pdo->beginTransaction();
        $undone = $idempotency->begin(new IdempotencyKey('order-key-0000-0009'), 'order 9');
        $pdo->commit();
        self::assertTrue($idempotency->abandon($undone), 'the application found no book');

        $pdo->beginTransaction();
        self::assertSame(Outcome::Acquired, $idempotency->begin(new IdempotencyKey('order-key-0000-0009'), 'order 9')->outcome);
        $pdo->commit();
    }

    #[Test]
    #[DataProvider('databases')]
    public function onlyThePendingEntryOfTheSameTokenIsCompletedOrReleased(string $driver): void
    {
        $pdo = $this->database($driver);
        $store = new PdoStore($pdo, $this->table, new ManualClock());
        $pending = new Entry(self::TOKEN, 'order 7');
        $other = new Entry(self::OTHER, 'order 7');

        self::assertFalse($store->complete('k', $pending->completedWith('x'), ttlSeconds: 60), 'nothing holds the key');
        self::assertFalse($store->release('k', $pending));

        $pdo->beginTransaction();
        $store->claim('k', $pending, lockSeconds: 30);
        $store->claim('neighbour', $pending, lockSeconds: 30);

        self::assertFalse($store->complete('k', $other->completedWith('x'), ttlSeconds: 60), 'another token');
        self::assertFalse($store->release('k', $other));
        self::assertTrue($store->complete('k', $pending->completedWith('first'), ttlSeconds: 60));
        self::assertFalse($store->complete('k', $pending->completedWith('second'), ttlSeconds: 60), 'a completed key keeps its result');
        self::assertFalse($store->release('k', $pending));
        self::assertEquals($pending->completedWith('first'), $store->claim('k', $other, lockSeconds: 30));
        self::assertEquals($pending, $store->claim('neighbour', $other, lockSeconds: 30), 'the other key did not change');
        self::assertTrue($store->release('neighbour', $pending));
        self::assertNull($store->claim('neighbour', $other, lockSeconds: 30));
        $pdo->commit();
    }

    #[Test]
    #[DataProvider('databases')]
    public function anExpiredResultIsErasedAndItsEntryStays(string $driver): void
    {
        $pdo = $this->database($driver);
        $clock = new ManualClock();
        $store = new PdoStore($pdo, $this->table, $clock);
        $entries = ['old' => 10, 'new' => 20];

        $pdo->beginTransaction();
        foreach ($entries as $key => $ttl) {
            $store->claim($key, new Entry(self::TOKEN, $key), lockSeconds: 5);
            $store->complete($key, new Entry(self::TOKEN, $key, 'personal data'), ttlSeconds: $ttl);
        }
        $store->claim('pending', new Entry(self::TOKEN, 'pending'), lockSeconds: 5);
        $pdo->commit();

        self::assertSame(0, $store->eraseExpiredResults());
        $clock->advance(10 * self::SECOND);
        self::assertSame(1, $store->eraseExpiredResults());
        self::assertSame(0, $store->eraseExpiredResults(), 'once');
        self::assertSame(['new'], $this->keysWithAPayload($pdo));
        self::assertSame(3, $this->rows($pdo));

        $pdo->beginTransaction();
        self::assertEquals(new Entry(self::TOKEN, 'old', resultExpired: true), $store->claim('old', new Entry(self::OTHER, 'old'), lockSeconds: 5));
        self::assertEquals(new Entry(self::TOKEN, 'new', 'personal data'), $store->claim('new', new Entry(self::OTHER, 'new'), lockSeconds: 5));
        $pdo->commit();
    }

    #[Test]
    #[DataProvider('databases')]
    public function aSecondTransactionWaitsForTheFirstAndNeverRunsBesideIt(string $driver): void
    {
        $first = $this->database($driver);
        $second = $this->connect($driver);
        $second->exec(self::SHORT_WAIT[$driver]);
        $one = new Idempotency(new PdoStore($first, $this->table));
        $two = new Idempotency(new PdoStore($second, $this->table));

        $first->beginTransaction();
        $claim = $this->begin($one, 'order 7');

        try {
            $second->beginTransaction();
            $this->begin($two, 'order 7');
            self::fail('both transactions claimed the key');
        } catch (StoreUnavailableException $waited) {
            self::assertSame(5540, $waited->getCode());
            self::assertInstanceOf(PDOException::class, $waited->getPrevious());
        }

        $second->rollBack();
        $one->complete($claim, 'book 1');
        $first->commit();

        $second->beginTransaction();
        self::assertSame(Outcome::Replayed, $this->begin($two, 'order 7')->outcome);
        $second->commit();
    }

    /** SQLite lets no transaction commit while another one that began to read is open. */
    #[Test]
    #[TestWith(['pgsql'])]
    #[TestWith(['mysql'])]
    public function aTransactionThatBeganToReadBeforeTheCommitStillSeesWhatHoldsTheKey(string $driver): void
    {
        $first = $this->database($driver);
        $second = $this->connect($driver);
        $one = new Idempotency(new PdoStore($first, $this->table));
        $two = new Idempotency(new PdoStore($second, $this->table));

        $second->beginTransaction();
        self::assertSame(0, $this->books($second), 'MySQL keeps what this reads for the rest of the transaction');

        $first->beginTransaction();
        $one->complete($this->begin($one, 'order 7'), 'book 1');
        $first->commit();

        self::assertSame(Outcome::Replayed, $this->begin($two, 'order 7')->outcome);
        $second->commit();
    }

    #[Test]
    #[DataProvider('databases')]
    public function aResultLargerThanAnyShortTextComesBackWhole(string $driver): void
    {
        $pdo = $this->database($driver);
        $store = new PdoStore($pdo, $this->table);
        $payload = random_bytes(100_000);

        $pdo->beginTransaction();
        $store->claim('k', new Entry(self::TOKEN, 'f'), lockSeconds: 5);
        $store->complete('k', new Entry(self::TOKEN, 'f', $payload), ttlSeconds: 60);
        self::assertSame(hash('sha256', $payload), hash('sha256', (string) $store->claim('k', new Entry(self::OTHER, 'f'), lockSeconds: 5)?->payload));
        $pdo->commit();
    }

    /** @return iterable<string, array{string}> */
    public static function rowsThatAreNoEntry(): iterable
    {
        yield 'a token that begin() did not draw' => ["token = 'short'"];
        yield 'a fingerprint that is not base64' => ["fingerprint = '***'"];
        yield 'a payload that is not base64' => ["payload = '***'"];
        yield 'a result that is gone before its time' => ['payload = NULL'];
    }

    #[Test]
    #[DataProvider('rowsThatAreNoEntry')]
    public function aRowThatIsNoEntryIsRefused(string $change): void
    {
        $pdo = $this->database('sqlite');
        $store = new PdoStore($pdo, $this->table);
        $pdo->beginTransaction();
        $store->claim('k', new Entry(self::TOKEN, 'f'), lockSeconds: 5);
        $store->complete('k', new Entry(self::TOKEN, 'f', 'x'), ttlSeconds: 60);
        $pdo->exec("UPDATE {$this->table} SET {$change}");

        $this->expectException(CorruptRecordException::class);

        $store->claim('k', new Entry(self::OTHER, 'f'), lockSeconds: 5);
    }

    #[Test]
    public function aKeyThatTheDatabaseNeitherKeepsNorShowsIsNotOurs(): void
    {
        $pdo = $this->database('sqlite');
        $pdo->exec("CREATE TRIGGER refuses BEFORE INSERT ON {$this->table} BEGIN SELECT RAISE(IGNORE); END");
        $pdo->beginTransaction();

        $this->expectExceptionObject(StoreUnavailableException::keyVanished());

        new PdoStore($pdo, $this->table)->claim('k', new Entry(self::TOKEN, 'f'), lockSeconds: 5);
    }

    #[Test]
    public function aStatementThatFailsIsAStoreThatIsUnavailable(): void
    {
        $pdo = $this->connect('sqlite');
        $store = new PdoStore($pdo, 'never_created');

        try {
            $store->eraseExpiredResults();
            self::fail('the table does not exist');
        } catch (StoreUnavailableException $failure) {
            self::assertInstanceOf(PDOException::class, $failure->getPrevious());
        }

        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_SILENT);

        $this->expectExceptionObject(StoreUnavailableException::commandRejected());

        $store->eraseExpiredResults();
    }

    #[Test]
    public function aSilentConnectionThatRefusesTheValuesIsAStoreThatIsUnavailable(): void
    {
        $pdo = $this->database('sqlite');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_SILENT);
        $pdo->exec("CREATE TRIGGER aborts BEFORE INSERT ON {$this->table} BEGIN SELECT RAISE(ABORT, 'no'); END");
        $pdo->beginTransaction();

        $this->expectExceptionObject(StoreUnavailableException::commandRejected());

        new PdoStore($pdo, $this->table)->claim('k', new Entry(self::TOKEN, 'f'), lockSeconds: 5);
    }

    /** @return iterable<string, array{string, bool}> */
    public static function names(): iterable
    {
        yield 'the default' => [PdoStore::TABLE, true];
        yield 'one letter' => ['k', true];
        yield 'an underscore first' => ['_k9', true];
        yield 'the longest that PostgreSQL keeps whole' => [str_repeat('k', 63), true];
        yield 'one more' => [str_repeat('k', 64), false];
        yield 'nothing' => ['', false];
        yield 'a digit first' => ['9k', false];
        yield 'a statement' => ['k; DROP TABLE books', false];
        yield 'a line after the name' => ["k\n", false];
    }

    #[Test]
    #[DataProvider('names')]
    public function aTableIsNamedByTheRules(string $table, bool $accepted): void
    {
        $refusals = [];

        foreach ([static fn() => new PdoStore(new PDO('sqlite::memory:'), $table), static fn(): string => PdoStore::createTable('sqlite', $table)] as $use) {
            try {
                $use();
            } catch (IdempotencyException $refused) {
                $refusals[] = $refused->getMessage();
            }
        }

        self::assertSame($accepted ? [] : array_fill(0, 2, InvalidSettingException::tableOutOfRules()->getMessage()), $refusals);
    }

    #[Test]
    public function aDatabaseThatTheStoreDoesNotKnowIsRefused(): void
    {
        $this->expectExceptionObject(InvalidSettingException::driverNotSupported());

        PdoStore::createTable('oci');
    }

    private function begin(Idempotency $idempotency, string $fingerprint): Claim
    {
        return $idempotency->begin(new IdempotencyKey('order-key-0000-0007'), $fingerprint, scope: 'tenant a');
    }

    /** A connection to a database that has the table of the store and one that an effect changes. */
    private function database(string $driver): PDO
    {
        $pdo = $this->connect($driver);
        $pdo->exec(PdoStore::createTable($driver, $this->table));
        $pdo->exec('CREATE TABLE ' . $this->table . '_books (title VARCHAR(20))' . ($driver === 'mysql' ? ' ENGINE=InnoDB' : ''));

        return $pdo;
    }

    private function connect(string $driver): PDO
    {
        $dsn = $driver === 'sqlite' ? 'sqlite:' . $this->file : (string) getenv('IDEMPOTENCY_' . strtoupper($driver));

        if ($dsn === '') {
            self::markTestSkipped('IDEMPOTENCY_' . strtoupper($driver) . ' names no database');
        }

        $user = getenv('IDEMPOTENCY_' . strtoupper($driver) . '_USER');

        return $this->connections[$driver . count($this->connections)] = new PDO($dsn, $user === false ? null : $user);
    }

    private function addBook(PDO $pdo): void
    {
        $pdo->exec("INSERT INTO {$this->table}_books (title) VALUES ('Iracema')");
    }

    private function books(PDO $pdo): int
    {
        return count(self::column($pdo, "SELECT title FROM {$this->table}_books"));
    }

    private function rows(PDO $pdo): int
    {
        return count(self::column($pdo, "SELECT key_hash FROM {$this->table}"));
    }

    /** @return list<mixed> */
    private function keysWithAPayload(PDO $pdo): array
    {
        return self::column($pdo, "SELECT key_hash FROM {$this->table} WHERE payload IS NOT NULL");
    }

    /** @return list<mixed> */
    private static function column(PDO $pdo, string $sql): array
    {
        $statement = $pdo->query($sql);
        self::assertNotFalse($statement);

        return array_values($statement->fetchAll(PDO::FETCH_COLUMN));
    }
}
