<?php

declare(strict_types=1);

namespace KaririCode\Idempotency\Tests\Integration\Core\Store;

use Closure;
use DomainException;
use KaririCode\Idempotency\Core\Idempotency;
use KaririCode\Idempotency\Core\Store\EntryCodec;
use KaririCode\Idempotency\Core\Store\GuardedTransaction;
use KaririCode\Idempotency\Core\Store\PdoStore;
use KaririCode\Idempotency\Core\SystemClock;
use KaririCode\Idempotency\Enum\Outcome;
use KaririCode\Idempotency\Exception\ClaimNotAcquiredException;
use KaririCode\Idempotency\Exception\CorruptRecordException;
use KaririCode\Idempotency\Exception\IdempotencyException;
use KaririCode\Idempotency\Exception\InvalidSettingException;
use KaririCode\Idempotency\Exception\StoreUnavailableException;
use KaririCode\Idempotency\Exception\TransactionBoundaryException;
use KaririCode\Idempotency\Tests\Support\LostConnection;
use KaririCode\Idempotency\Tests\Support\ManualClock;
use KaririCode\Idempotency\Tests\Support\PooledConnection;
use KaririCode\Idempotency\Tests\Support\SilentConnection;
use KaririCode\Idempotency\Tests\Support\UsesDatabases;
use KaririCode\Idempotency\ValueObject\Claim;
use KaririCode\Idempotency\ValueObject\Entry;
use KaririCode\Idempotency\ValueObject\IdempotencyKey;
use KaririCode\Idempotency\ValueObject\KeyFormat;
use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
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
#[CoversClass(GuardedTransaction::class)]
#[CoversClass(TransactionBoundaryException::class)]
#[UsesClass(EntryCodec::class)]
#[UsesClass(SystemClock::class)]
#[UsesClass(Entry::class)]
#[UsesClass(Idempotency::class)]
#[UsesClass(Claim::class)]
#[UsesClass(IdempotencyKey::class)]
#[UsesClass(KeyFormat::class)]
#[UsesClass(ClaimNotAcquiredException::class)]
#[UsesClass(CorruptRecordException::class)]
#[UsesClass(InvalidSettingException::class)]
#[UsesClass(StoreUnavailableException::class)]
final class PdoStoreTest extends TestCase
{
    use UsesDatabases;

    private const string TOKEN = 'abababababababababababababababab';

    private const string OTHER = 'ffffffffffffffffffffffffffffffff';

    private const int SECOND = 1_000_000;

    /** What a request took, so that its second transaction does not wait longer than a test should. */
    private const array SHORT_WAIT = ['pgsql' => "SET lock_timeout = '150ms'", 'mysql' => 'SET innodb_lock_wait_timeout = 1', 'sqlite' => 'PRAGMA busy_timeout = 50'];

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
    #[Group('fail-closed')]
    #[DataProvider('databases')]
    public function aClaimOutsideATransactionIsRefusedAndWritesNothing(string $driver): void
    {
        $pdo = $this->database($driver);
        $store = new PdoStore($pdo, $this->table);

        try {
            $store->claim('k', new Entry(self::TOKEN, 'f'), lockSeconds: 30);
            self::fail('a claim that commits before its effect');
        } catch (TransactionBoundaryException $refused) {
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
    public function aRequestKilledInAnotherProcessIsSettledByThisOneAndNeverByTime(string $driver): void
    {
        $pdo = $this->database($driver);
        $clock = new ManualClock('now');
        $store = new PdoStore($pdo, $this->table, $clock);
        $idempotency = new Idempotency($store, lockSeconds: 60);
        $this->killAfterItsClaim($driver, 'order-key-0000-0007', 'order 7');
        $this->killAfterItsClaim($driver, 'order-key-0000-0009', 'order 9');

        $seven = fn(): Claim => $store->transactional(fn(): Claim => $this->begin($idempotency, 'order 7'));
        $nine = static fn(): Claim => $store->transactional(static fn(): Claim => $idempotency->begin(new IdempotencyKey('order-key-0000-0009'), 'order 9', scope: 'tenant a'));

        self::assertSame(Outcome::Outstanding, $seven()->outcome, 'its lock did not end: it may still be running');
        self::assertSame([Outcome::Outstanding, null], [$this->recover($idempotency, 'order 7')?->outcome, $this->recover($idempotency, 'order 7')?->entry], 'so nobody may settle it');

        $clock->advance(365 * 86_400 * self::SECOND);
        $cut = $seven();
        self::assertSame([Outcome::Interrupted, null], [$cut->outcome, $cut->entry], 'a year later nobody knows, and time gave nothing back');

        try {
            $idempotency->abandon($cut);
            self::fail('a repeated request settled the first one');
        } catch (ClaimNotAcquiredException) {
            self::assertSame(2, $this->rows($pdo));
        }

        $recovered = $this->recover($idempotency, 'order 7');
        self::assertNotNull($recovered);
        self::assertSame(Outcome::Interrupted, $recovered->outcome);
        self::assertTrue($idempotency->complete($recovered, 'book 1'), 'the application found the book');
        self::assertSame([Outcome::Replayed, 'book 1'], [$seven()->outcome, $seven()->payload]);

        $undone = $idempotency->recover(new IdempotencyKey('order-key-0000-0009'), 'order 9', scope: 'tenant a');
        self::assertNotNull($undone);
        self::assertTrue($idempotency->abandon($undone), 'the application found that nothing ran');
        self::assertSame(Outcome::Acquired, $nine()->outcome, 'so the same request runs for the first time');
    }

    #[Test]
    #[DataProvider('databases')]
    public function recoveringReadsWhatHoldsAKeyAndClaimsNothing(string $driver): void
    {
        $pdo = $this->database($driver);
        $clock = new ManualClock();
        $store = new PdoStore($pdo, $this->table, $clock);
        $idempotency = new Idempotency($store, ttlSeconds: 60, lockSeconds: 1);

        self::assertNull($this->recover($idempotency, 'order 7'), 'nothing holds the key');
        self::assertSame(0, $this->rows($pdo));

        $claim = $store->transactional(fn(): Claim => $this->begin($idempotency, 'order 7'));
        $clock->advance(self::SECOND - 1);
        self::assertSame(Outcome::Outstanding, $this->recover($idempotency, 'order 7')?->outcome, 'the last microsecond of its lock');
        $clock->advance(1);
        self::assertSame(Outcome::Interrupted, $this->recover($idempotency, 'order 7')?->outcome);
        self::assertSame(Outcome::Mismatched, $this->recover($idempotency, 'order 8')?->outcome, 'another request settles nothing');

        $first = $this->recover($idempotency, 'order 7');
        $second = $this->recover($idempotency, 'order 7');
        self::assertNotNull($first);
        self::assertNotNull($second);
        self::assertTrue($idempotency->complete($first, 'book 1'));
        self::assertFalse($idempotency->abandon($second), 'of two that settle it, the first one does');
        self::assertFalse($idempotency->complete($claim, 'late'), 'and the request that was slow comes too late');
        self::assertSame([Outcome::Replayed, 'book 1', null], [$this->recover($idempotency, 'order 7')?->outcome, $this->recover($idempotency, 'order 7')?->payload, $this->recover($idempotency, 'order 7')?->entry]);

        $clock->advance(60 * self::SECOND);
        self::assertSame(Outcome::Expired, $this->recover($idempotency, 'order 7')?->outcome);
        self::assertSame(1, $this->rows($pdo));
    }

    #[Test]
    #[Group('fail-closed')]
    #[DataProvider('databases')]
    public function aKeyIsNotGivenBackWhereWhatItsRequestWroteCouldCommitWithoutIt(string $driver): void
    {
        $pdo = $this->database($driver);
        $idempotency = new Idempotency(new PdoStore($pdo, $this->table));

        $pdo->beginTransaction();
        $claim = $this->begin($idempotency, 'order 7');
        $this->addBook($pdo);

        try {
            $idempotency->abandon($claim);
            self::fail('the book could commit without its key');
        } catch (TransactionBoundaryException $refused) {
            self::assertSame([5521, TransactionBoundaryException::releaseInside()->getMessage()], [$refused->getCode(), $refused->getMessage()]);
        }

        $pdo->commit();
        self::assertSame([1, 1], [$this->rows($pdo), $this->books($pdo)], 'whoever commits anyway commits the key too');
    }

    #[Test]
    #[DataProvider('databases')]
    public function transactionalCommitsWhatReturnsAndRollsBackWhatThrows(string $driver): void
    {
        $pdo = $this->database($driver);
        $store = new PdoStore($pdo, $this->table);

        self::assertSame('done', $store->transactional(function () use ($pdo): string {
            $this->addBook($pdo);

            return 'done';
        }));
        self::assertSame([1, false], [$this->books($pdo), $pdo->inTransaction()]);

        try {
            $store->transactional(function () use ($pdo): never {
                $this->addBook($pdo);

                throw new DomainException('a rule');
            });
        } catch (DomainException $rule) {
            self::assertSame('a rule', $rule->getMessage());
        }

        self::assertSame([1, false], [$this->books($pdo), $pdo->inTransaction()]);

        try {
            $store->transactional(static function () use ($pdo): never {
                $pdo->rollBack();

                throw new DomainException('ended by itself');
            });
        } catch (TransactionBoundaryException $over) {
            self::assertStringContainsString('ended the transaction', $over->getMessage(), 'nobody knows what a work like that left');
            self::assertSame('ended by itself', $over->getPrevious()?->getMessage());
        }

        self::assertSame([1, 0, false], [$this->books($pdo), $this->rows($pdo), $pdo->inTransaction()]);
    }

    /**
     * The transaction ends and its work goes on, as when a database rolls back
     * a deadlock and the work takes it for a passing failure. MySQL writes the
     * rest in another transaction, which is rolled back. PostgreSQL refuses it,
     * and SQLite commits each statement by itself. There the key stays, without a
     * result.
     */
    #[Test]
    #[Group('fail-closed')]
    #[DataProvider('databases')]
    public function aWorkThatOutlivesItsTransactionNeverRunsTwice(string $driver): void
    {
        $pdo = $this->database($driver);
        $store = new PdoStore($pdo, $this->table);
        $idempotency = new Idempotency($store);
        $runs = 0;
        $order = function () use ($pdo, $idempotency, &$runs): Claim {
            $claim = $this->begin($idempotency, 'order 7');

            if ($claim->outcome === Outcome::Acquired) {
                ++$runs === 1 && $pdo->exec('ROLLBACK');
                $this->addBook($pdo);

                return $idempotency->complete($claim, 'book 1') ? $claim : throw new DomainException('the key is gone');
            }

            return $claim;
        };

        try {
            $store->transactional($order);
            self::fail('the key was not kept with its book');
        } catch (DomainException|TransactionBoundaryException $failure) {
            self::assertSame($driver === 'mysql' ? DomainException::class : TransactionBoundaryException::class, $failure::class);
        }

        $other = $this->connect($driver);
        $left = ['mysql' => [0, 0], 'pgsql' => [0, 1], 'sqlite' => [1, 1]][$driver] ?? [];
        self::assertSame($left, [$this->books($other), $this->rows($other)]);

        self::assertSame($driver === 'mysql' ? Outcome::Acquired : Outcome::Interrupted, $store->transactional($order)->outcome);
        self::assertSame([$driver === 'pgsql' ? 0 : 1, 1], [$this->books($other), $this->rows($other)], 'never two books, whatever the first one left');
    }

    /** @return iterable<string, array{string, string}> */
    public static function endsOfATransaction(): iterable
    {
        yield 'SQLite, a journal' => ['sqlite', 'PRAGMA journal_mode = DELETE'];
        yield 'SQLite, WAL' => ['sqlite', 'PRAGMA journal_mode = WAL'];
        yield 'PostgreSQL' => ['pgsql', 'SELECT 1'];
        yield 'MySQL or MariaDB' => ['mysql', 'SELECT 1'];
    }

    /** The transaction ends under a work that goes on, and the same request comes before it returns. */
    #[Test]
    #[Group('fail-closed')]
    #[DataProvider('endsOfATransaction')]
    public function aRequestThatComesBeforeTheWorkReturnsNeverRunsBesideIt(string $driver, string $mode): void
    {
        $pdo = $this->database($driver);
        $pdo->query($mode);
        $rival = $this->connect($driver);

        foreach ([$pdo, $rival] as $connection) {
            $connection->exec(self::SHORT_WAIT[$driver]);
            $this->books($connection);
        }

        $order = function (PDO $connection, ?Closure $during = null): void {
            $store = new PdoStore($connection, $this->table);
            $store->transactional(function () use ($connection, $store, $during): void {
                $idempotency = new Idempotency($store);
                $claim = $this->begin($idempotency, 'order 7');

                if ($claim->outcome === Outcome::Acquired) {
                    $during?->__invoke();
                    $this->addBook($connection);
                    $idempotency->complete($claim, 'the book');
                }
            });
        };

        try {
            $order($pdo, static function () use ($pdo, $rival, $order): void {
                $pdo->exec('ROLLBACK');

                try {
                    $order($rival);
                } catch (StoreUnavailableException) {
                    // SQLite: the lock is still held, so the request waits and can be sent again.
                }
            });
        } catch (IdempotencyException) {
            // What failed differs. What may not is how many books there are.
        }

        try {
            $order($rival);
        } catch (StoreUnavailableException $failure) {
            self::fail('the connection was not left as it was: ' . $failure->getPrevious()?->getMessage());
        }

        self::assertSame([1, 1], [$this->books($pdo), $this->rows($pdo)], 'one book and its key');
    }

    /** What holds back the writes after the end does not stay on the connection, whatever the work did. */
    #[Test]
    #[DataProvider('endsOfATransaction')]
    public function theConnectionWritesAndSharesAsItDidBefore(string $driver, string $mode): void
    {
        $pdo = $this->database($driver);
        $pdo->query($mode);
        $other = $this->connect($driver);
        $other->exec(self::SHORT_WAIT[$driver]);
        $store = new PdoStore($pdo, $this->table);
        $end = ['returns' => static fn(): bool => true, 'throws' => static fn(): never => throw new DomainException('a rule'), 'ends it' => static fn(): int|false => $pdo->exec('ROLLBACK')];
        $books = 0;

        foreach ($end as $how => $last) {
            try {
                $store->transactional(static function () use ($store, $how, $last): void {
                    new Idempotency($store)->begin(new IdempotencyKey('order-key-0000-000' . strlen($how)), 'order 7', scope: 'tenant a');
                    $last();
                });
            } catch (DomainException|TransactionBoundaryException) {
                // Each one ends the transaction in its own way.
            }

            self::assertFalse($pdo->inTransaction(), $how);
            self::assertFileDoesNotExist($this->file . '-journal', $how);
            $this->addBook($pdo);
            $this->addBook($other);
            self::assertSame($books += 2, $this->books($other), $how);
        }
    }

    /** A setting that the application made itself, or that somebody else would find, is not touched. */
    #[Test]
    #[TestWith(['pgsql', 'SET default_transaction_read_only = on', 'SHOW default_transaction_read_only', 'on', false])]
    #[TestWith(['sqlite', 'PRAGMA locking_mode = EXCLUSIVE', 'PRAGMA locking_mode', 'exclusive', false])]
    #[TestWith(['pgsql', 'SELECT 1', 'SHOW default_transaction_read_only', 'off', true])]
    #[TestWith(['sqlite', 'SELECT 1', 'PRAGMA locking_mode', 'normal', true])]
    public function aSettingOfTheApplicationAndAPersistentConnectionStayAsTheyAre(string $driver, string $before, string $asks, string $setting, bool $persistent): void
    {
        $this->database($driver);
        $pdo = new PDO($this->dsn($driver), $this->user($driver), options: [PDO::ATTR_PERSISTENT => $persistent]);
        $pdo->exec($before);
        $store = new PdoStore($pdo, $this->table);
        $during = null;

        try {
            $store->transactional(function () use ($pdo, $store, $asks, &$during): void {
                $during = self::column($pdo, $asks);
                $this->begin(new Idempotency($store), 'order 7');
                $during = self::column($pdo, $asks);
            });
            self::assertSame('sqlite', $setting === 'on' ? 'a session that only reads' : 'sqlite');
        } catch (StoreUnavailableException) {
            self::assertSame('on', $setting, 'only the session that reads refuses the claim');
        }

        self::assertSame([[$setting], [$setting]], [$during, self::column($pdo, $asks)]);
        $pdo->exec($driver === 'sqlite' ? 'PRAGMA locking_mode = NORMAL; PRAGMA user_version' : 'SET default_transaction_read_only = off');
    }

    /** Another client of the pooler would get the session that only reads. */
    #[Test]
    public function aSessionBehindAPoolerStaysAsItIs(): void
    {
        $this->database('pgsql');
        $pooled = new PooledConnection($this->dsn('pgsql'), $this->user('pgsql'));
        $during = null;

        new PdoStore($pooled, $this->table)->transactional(static function () use ($pooled, &$during): void {
            $during = self::column($pooled, 'SHOW default_transaction_read_only');
        });

        self::assertSame(['off'], $during);
    }

    #[Test]
    #[TestWith([PDO::ERRMODE_EXCEPTION])]
    #[TestWith([PDO::ERRMODE_SILENT])]
    public function aSessionThatTheServerEndedIsAStoreThatIsUnavailable(int $mode): void
    {
        $other = $this->database('pgsql');
        $pdo = $this->connect('pgsql');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, $mode);
        $store = new PdoStore($pdo, $this->table);
        $idempotency = new Idempotency($store);
        $claim = $store->transactional(fn(): Claim => $this->begin($idempotency, 'order 7'));
        $process = self::column($pdo, 'SELECT pg_backend_pid()')[0] ?? null;
        self::assertIsInt($process);
        $other->exec("SELECT pg_terminate_backend({$process})");

        foreach ([static fn(): mixed => $store->transactional(static fn(): bool => true), static fn(): bool => $idempotency->abandon($claim)] as $step) {
            try {
                $step();
                self::fail('there is no session');
            } catch (StoreUnavailableException $failure) {
                self::assertSame($mode === PDO::ERRMODE_EXCEPTION, $failure->getPrevious() instanceof PDOException);
            }
        }

        $this->connections = ['pgsql0' => $other];
        self::assertSame(1, $this->rows($other), 'the key is still there');
    }

    /** PostgreSQL answers nothing but 25P02 in a transaction that it gave up, and it is one. */
    #[Test]
    #[Group('fail-closed')]
    #[TestWith([PDO::ERRMODE_EXCEPTION])]
    #[TestWith([PDO::ERRMODE_SILENT])]
    public function aKeyIsNotGivenBackInATransactionThatPostgresGaveUp(int $mode): void
    {
        $pdo = $this->database('pgsql');
        $idempotency = new Idempotency(new PdoStore($pdo, $this->table));
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_SILENT);
        $pdo->beginTransaction();
        $claim = $this->begin($idempotency, 'order 7');
        $pdo->exec('INSERT INTO a_table_that_is_not_there VALUES (1)');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, $mode);

        $this->expectExceptionObject(TransactionBoundaryException::releaseInside());

        $idempotency->abandon($claim);
    }

    #[Test]
    public function everyKeyOfAWorkThatEndedItsTransactionStays(): void
    {
        $pdo = $this->database('sqlite');
        $store = new PdoStore($pdo, $this->table);
        $keys = [new IdempotencyKey('order-key-0000-0007'), new IdempotencyKey('order-key-0000-0008')];

        try {
            $store->transactional(static function () use ($pdo, $store, $keys): void {
                foreach ($keys as $key) {
                    new Idempotency($store)->begin($key, 'order 7', scope: 'tenant a');
                }

                $pdo->rollBack();
            });
            self::fail('its keys were taken for kept');
        } catch (TransactionBoundaryException) {
            self::assertSame([0, 0], self::column($pdo, "SELECT locked_until - claimed_at FROM {$this->table}"), 'and nobody waits for a lock');
        }

        foreach ($keys as $key) {
            self::assertSame(Outcome::Interrupted, new Idempotency($store)->recover($key, 'order 7', scope: 'tenant a')?->outcome);
        }
    }

    /** The work swallows a failure that cost it its key, and returns as if nothing had happened. */
    #[Test]
    #[Group('fail-closed')]
    #[TestWith(['mysql', 'ROLLBACK', TransactionBoundaryException::class])]
    #[TestWith(['pgsql', 'INSERT INTO a_table_that_is_not_there VALUES (1)', StoreUnavailableException::class])]
    public function nothingCommitsWithoutTheKeysThatItsWorkClaimed(string $driver, string $statement, string $failure): void
    {
        $pdo = $this->database($driver);
        $store = new PdoStore($pdo, $this->table);

        try {
            $store->transactional(function () use ($pdo, $store, $statement): void {
                $this->begin(new Idempotency($store), 'order 7');

                try {
                    $pdo->exec($statement);
                    $this->addBook($pdo);
                } catch (PDOException) {
                    // As a work that takes the failure for one of the statement alone.
                }
            });
            self::fail('it was taken for a success');
        } catch (IdempotencyException $refused) {
            self::assertSame($failure, $refused::class);
        }

        self::assertSame([0, 0, false], [$this->books($pdo), $this->rows($pdo), $pdo->inTransaction()]);
    }

    /** The one that waits for the key gets it at the deadlock, while the first one still writes. */
    #[Test]
    #[Group('fail-closed')]
    public function aDeadlockThatTheWorkIgnoresLeavesTheEffectToTheRequestThatWaited(): void
    {
        $pdo = $this->database('mysql');
        $stock = $this->table . '_stock';
        $pdo->exec("CREATE TABLE {$stock} (id INTEGER PRIMARY KEY, taken INTEGER NOT NULL) ENGINE=InnoDB");
        $pdo->exec("INSERT INTO {$stock} VALUES " . implode(',', array_map(static fn(int $id): string => "({$id}, 0)", range(1, 50))));
        $idempotency = new Idempotency($store = new PdoStore($pdo, $this->table));
        $rival = proc_open([PHP_BINARY, dirname(__DIR__, 3) . '/Support/rival.php', $this->dsn('mysql'), $this->user('mysql') ?? '', $this->table, 'order-key-0000-0007', 'order 7', 'tenant a'], [['pipe', 'r'], ['pipe', 'w'], STDERR], $pipes);
        self::assertIsResource($rival);
        self::assertSame("holds\n", fgets($pipes[1]));

        try {
            $store->transactional(function () use ($pdo, $idempotency, $stock, $pipes): Claim {
                $claim = $this->begin($idempotency, 'order 7');
                fwrite($pipes[0], "go\n");
                $this->waitForTheRival();

                try {
                    $pdo->exec("UPDATE {$stock} SET taken = taken + 1 WHERE id = 2");
                } catch (PDOException $deadlock) {
                    self::assertSame(1213, $deadlock->errorInfo[1] ?? null);
                }

                $this->addBook($pdo);

                return $idempotency->complete($claim, 'the book of the first') ? $claim : throw new DomainException('the key is gone');
            });
            self::fail('the key was of the other one');
        } catch (DomainException $gone) {
            self::assertSame('the key is gone', $gone->getMessage());
        }

        self::assertSame('Acquired', stream_get_contents($pipes[1]));
        self::assertSame(0, proc_close($rival));
        self::assertSame([1, 1], [$this->books($pdo), $this->rows($pdo)]);
        self::assertSame('the book of the rival', $store->transactional(fn(): Claim => $this->begin($idempotency, 'order 7'))->payload);
    }

    #[Test]
    #[DataProvider('databases')]
    public function aTransactionThatWasOpenBeforeIsLeftAsItIs(string $driver): void
    {
        $pdo = $this->database($driver);
        $pdo->beginTransaction();
        $this->addBook($pdo);

        try {
            new PdoStore($pdo, $this->table)->transactional(static fn(): never => throw new DomainException('it ran'));
        } catch (StoreUnavailableException $open) {
            self::assertStringContainsString('failed a statement', $open->getMessage());
        }

        $other = $this->connect($driver);
        self::assertSame([true, 0], [$pdo->inTransaction(), $this->books($other)]);
        $pdo->commit();
        self::assertSame(1, $this->books($other));
    }

    /** Turning autocommit on commits what is open, so it stays off after a rollback that failed. */
    #[Test]
    #[Group('fail-closed')]
    #[TestWith([LostConnection::class])]
    #[TestWith([SilentConnection::class])]
    public function whatWasNotRolledBackIsNotCommittedByTheStore(string $connection): void
    {
        $pdo = $this->database('mysql');
        $stuck = $connection === LostConnection::class ? new LostConnection($this->dsn('mysql'), $this->user('mysql')) : new SilentConnection($this->dsn('mysql'), $this->user('mysql'));

        try {
            new PdoStore($stuck, $this->table)->transactional(function () use ($stuck): never {
                $this->addBook($stuck);

                throw new DomainException('a rule');
            });
        } catch (StoreUnavailableException) {
            self::assertTrue($stuck->inTransaction());
        }

        self::assertSame(0, $this->books($pdo));
    }

    #[Test]
    #[TestWith([true])]
    #[TestWith([false])]
    public function theConnectionCommitsAsItDidBefore(bool $automatic): void
    {
        $pdo = $this->database('mysql');
        $pdo->setAttribute(PDO::ATTR_AUTOCOMMIT, $automatic);
        $during = null;

        new PdoStore($pdo, $this->table)->transactional(static function () use ($pdo, &$during): void {
            $during = $pdo->getAttribute(PDO::ATTR_AUTOCOMMIT);
        });

        self::assertSame([false, $automatic], [(bool) $during, (bool) $pdo->getAttribute(PDO::ATTR_AUTOCOMMIT)]);
        $this->addBook($pdo);
        self::assertSame($automatic ? 1 : 0, $this->books($this->connect('mysql')));
    }

    /** @param class-string<PDO> $connection */
    #[Test]
    #[Group('fail-closed')]
    #[TestWith([LostConnection::class, 'failed a statement', 2])]
    #[TestWith([SilentConnection::class, 'refused a command', 1])]
    public function aRollbackThatFailsIsWhatFailsAndKeepsItsFirstCause(string $connection, string $reason, int $causes): void
    {
        $lost = new $connection('sqlite::memory:');
        $rule = new DomainException('a rule');

        try {
            new PdoStore($lost, $this->table)->transactional(self::failing($rule));
            self::fail('what was written may still be there');
        } catch (StoreUnavailableException $failure) {
            self::assertStringContainsString($reason, $failure->getMessage());
            $chain = [];

            for ($cause = $failure->getPrevious(); $cause !== null; $cause = $cause->getPrevious()) {
                $chain[] = $cause;
            }

            self::assertCount($causes, $chain);
            self::assertSame($rule, end($chain));
        }

        self::assertTrue($lost->inTransaction());
    }

    /** SQLite refuses to commit while another connection reads. */
    #[Test]
    #[Group('fail-closed')]
    #[TestWith([PDO::ERRMODE_EXCEPTION, 'failed a statement'])]
    #[TestWith([PDO::ERRMODE_SILENT, 'refused a command'])]
    public function aTransactionThatDoesNotCommitIsNotASuccess(int $mode, string $reason): void
    {
        $pdo = $this->database('sqlite');
        $pdo->exec('PRAGMA busy_timeout = 0');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, $mode);
        $reader = $this->connect('sqlite');
        $reader->beginTransaction();
        self::assertSame(0, $this->books($reader));

        try {
            new PdoStore($pdo, $this->table)->transactional(fn() => $this->addBook($pdo));
            self::fail('the book did not commit');
        } catch (StoreUnavailableException $refused) {
            self::assertStringContainsString($reason, $refused->getMessage());
        }

        $reader->commit();
        self::assertSame([false, 0], [$pdo->inTransaction(), $this->books($pdo)]);
    }

    #[Test]
    #[Group('fail-closed')]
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
        $pdo->commit();

        self::assertFalse($store->complete('k', $other->completedWith('x'), ttlSeconds: 60), 'another token');
        self::assertFalse($store->release('k', $other));
        self::assertTrue($store->complete('k', $pending->completedWith('first'), ttlSeconds: 60));
        self::assertFalse($store->complete('k', $pending->completedWith('second'), ttlSeconds: 60), 'a completed key keeps its result');
        self::assertFalse($store->release('k', $pending));
        self::assertEquals($pending->completedWith('first'), $store->held('k'));
        self::assertEquals($pending, $store->held('neighbour'), 'the other key did not change');
        self::assertTrue($store->release('neighbour', $pending));
        self::assertNull($store->held('neighbour'));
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
    #[Group('fail-closed')]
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

        if (self::refusesAnOldSnapshot($second)) {
            $second->exec('SET SESSION innodb_snapshot_isolation = OFF');
        }

        $second->beginTransaction();
        self::assertSame(0, $this->books($second), 'MySQL keeps what this reads for the rest of the transaction');

        $first->beginTransaction();
        $one->complete($this->begin($one, 'order 7'), 'book 1');
        $first->commit();

        self::assertSame(Outcome::Replayed, $this->begin($two, 'order 7')->outcome);
        $second->commit();
    }

    /**
     * MariaDB 11.6.2 and later lock no row that changed after the first read of the transaction. They roll all of it
     * back with the error 1020, and the client of PDO hears nothing of that.
     */
    #[Test]
    #[Group('fail-closed')]
    public function aTransactionThatMariaDbGaveUpForAnOldSnapshotLeavesNothingAndRunsAgain(): void
    {
        $first = $this->database('mysql');
        $second = $this->connect('mysql');

        if (!self::refusesAnOldSnapshot($second)) {
            self::markTestSkipped('This server locks a row that changed after the first read.');
        }

        $store = new PdoStore($second, $this->table);
        $two = new Idempotency($store);
        $insert = 'INSERT INTO ' . $this->table . "_books (title) VALUES ('Sertao')";
        $order = fn(): string => $store->transactional(function () use ($first, $second, $two, $insert): string {
            $this->books($second);
            $first->exec('INSERT INTO ' . $this->table . "_books (title) VALUES ('Cais')");
            $claim = $this->begin($two, 'order 7');
            $second->exec($insert);

            try {
                $second->exec('UPDATE ' . $this->table . "_books SET title = 'Vidas' WHERE title = 'Cais'");
            } catch (PDOException $changed) {
                self::assertSame(1020, $changed->errorInfo[1] ?? null);
                $second->exec($insert); // a handler that goes on
            }

            $two->complete($claim, 'book 1');

            return 'done';
        });

        try {
            $order();
            self::fail('MariaDB gave the transaction up.');
        } catch (TransactionBoundaryException $refused) {
            self::assertSame(TransactionBoundaryException::keyLost()->getMessage(), $refused->getMessage());
        }

        self::assertSame(1, $this->books($first), 'only the one of the other connection');
        $second->beginTransaction();
        self::assertSame(Outcome::Acquired, $this->begin($two, 'order 7')->outcome, 'the key is free');
        $second->rollBack();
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
    #[Group('fail-closed')]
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
    #[Group('fail-closed')]
    public function aKeyThatTheDatabaseNeitherKeepsNorShowsIsNotOurs(): void
    {
        $pdo = $this->database('sqlite');
        $pdo->exec("CREATE TRIGGER refuses BEFORE INSERT ON {$this->table} BEGIN SELECT RAISE(IGNORE); END");
        $pdo->beginTransaction();

        $this->expectExceptionObject(StoreUnavailableException::keyVanished());

        new PdoStore($pdo, $this->table)->claim('k', new Entry(self::TOKEN, 'f'), lockSeconds: 5);
    }

    #[Test]
    #[Group('fail-closed')]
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
    #[Group('fail-closed')]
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

    private function killAfterItsClaim(string $driver, string $key, string $fingerprint): void
    {
        $process = proc_open([PHP_BINARY, dirname(__DIR__, 3) . '/Support/cut-off.php', $this->dsn($driver), $this->user($driver) ?? '', $this->table, $key, $fingerprint, 'tenant a'], [1 => ['pipe', 'w'], 2 => STDERR], $pipes);
        self::assertIsResource($process);
        self::assertSame('Acquired', stream_get_contents($pipes[1]));

        do {
            $status = proc_get_status($process);
        } while ($status['running']);

        self::assertSame([true, 9], [$status['signaled'], $status['termsig']], 'the process was killed');
    }

    /** Returns when the rival asks for the key, which it has to wait for. */
    private function waitForTheRival(): void
    {
        $watch = $this->connect('mysql');
        $asks = function () use ($watch): bool {
            $running = $watch->query('SHOW FULL PROCESSLIST');
            self::assertNotFalse($running);

            return array_any($running->fetchAll(PDO::FETCH_COLUMN, 7), fn(mixed $statement): bool => is_string($statement) && str_starts_with($statement, "INSERT IGNORE INTO {$this->table} "));
        };

        for ($tries = 0; $tries < 100 && !$asks(); ++$tries) {
            usleep(20_000);
        }

        usleep(100_000);
    }

    private static function refusesAnOldSnapshot(PDO $pdo): bool
    {
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql') {
            return false;
        }

        $setting = $pdo->query("SHOW VARIABLES LIKE 'innodb_snapshot_isolation'");
        self::assertNotFalse($setting);

        return $setting->fetchColumn(1) === 'ON';
    }

    /** @phpstan-impure */
    private function recover(Idempotency $idempotency, string $fingerprint): ?Claim
    {
        return $idempotency->recover(new IdempotencyKey('order-key-0000-0007'), $fingerprint, scope: 'tenant a');
    }

    private function begin(Idempotency $idempotency, string $fingerprint): Claim
    {
        return $idempotency->begin(new IdempotencyKey('order-key-0000-0007'), $fingerprint, scope: 'tenant a');
    }

    /** @return Closure(): string */
    private static function failing(DomainException $rule): Closure
    {
        return static fn(): string => throw $rule;
    }
}
