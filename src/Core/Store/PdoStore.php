<?php

declare(strict_types=1);

namespace KaririCode\Idempotency\Core\Store;

use Closure;
use KaririCode\Idempotency\Contract\TransactionalStore;
use KaririCode\Idempotency\Core\SystemClock;
use KaririCode\Idempotency\Exception\CorruptRecordException;
use KaririCode\Idempotency\Exception\IdempotencyException;
use KaririCode\Idempotency\Exception\InvalidSettingException;
use KaririCode\Idempotency\Exception\StoreUnavailableException;
use KaririCode\Idempotency\Exception\TransactionBoundaryException;
use KaririCode\Idempotency\ValueObject\Entry;
use Override;
use PDO;
use PDOException;
use PDOStatement;
use Psr\Clock\ClockInterface;

// ── Service: PdoStore ────────────────────────────────────────────────
// The keys in the database of the application, in its transaction.
// ─────────────────────────────────────────────────────────────────────

/**
 * Keeps the keys in a table of the database that the effect changes. The
 * application opens a transaction, claims the key, runs the effect and
 * completes the claim with the result, all on this connection: the three
 * commit together or none of them exists. A second transaction with the
 * same key waits for the first, then reads what it left.
 *
 * Time never makes a used key new. When the time to live ends, what ends is
 * the result: the entry stays, and says that the request ran. When the lock of
 * a claim that was committed ends without a result, nobody knows whether the
 * request ran: the entry stays too, until the application finds out, in any
 * process, and settles it through Idempotency::recover().
 *
 * Preconditions: claim() runs inside a transaction of $pdo, which is the
 * connection of the effect too, and release() outside one, so no effect
 * commits without its key; the table is the one createTable() gives.
 *
 * Thread-safety: as safe to share as the connection is.
 *
 * Side effects: reads and writes the table; claim() can wait for another
 * transaction as long as the database lets it.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Idempotency\Core\Idempotency;
 * use KaririCode\Idempotency\Core\Store\PdoStore;
 * use KaririCode\Idempotency\ValueObject\IdempotencyKey;
 *
 * $pdo = new PDO('sqlite::memory:');
 * $pdo->exec(PdoStore::createTable('sqlite'));
 * $store = new PdoStore($pdo);
 * $idempotency = new Idempotency($store);
 * $key = new IdempotencyKey('order-991-payment-1');
 *
 * $store->transactional(function () use ($idempotency, $key): void {
 *     $claim = $idempotency->begin($key, 'amount=4990');
 *     $idempotency->complete($claim, 'receipt-17');   // commits with the effect, or not at all
 * });
 *
 * $retry = $store->transactional(fn () => $idempotency->begin($key, 'amount=4990'));
 * assert($retry->payload === 'receipt-17');
 * ```
 *
 * References: ASVS 5.0 V2.3.3, V15.4.2; ADR-006.
 *
 * @api
 */
final class PdoStore implements TransactionalStore
{
    /** The table when the application names none. */
    public const string TABLE = 'idempotency_keys';

    /** A name every supported database keeps whole: PostgreSQL cuts one after 63 characters. */
    private const string NAME = '/\A[A-Za-z_][A-Za-z0-9_]{0,62}\z/';

    /** The types of a hash and of a text of any length, and what follows the columns. */
    private const array TYPES = [
        'sqlite' => ['VARCHAR(64)', 'TEXT', ''],
        'pgsql' => ['VARCHAR(64)', 'TEXT', ''],
        'mysql' => ['VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin', 'LONGTEXT', ' ENGINE=InnoDB'],
    ];

    private readonly string $driver;

    /** @var array<string, Entry>|null what the work of transactional() claimed, while it runs */
    private ?array $claimed = null;

    /**
     * @throws IdempotencyException 5570 for a table out of the rules or a database the store does not know
     */
    public function __construct(
        private readonly PDO $pdo,
        private readonly string $table = self::TABLE,
        private readonly ClockInterface $clock = new SystemClock(),
    ) {
        $this->driver = self::driver($pdo->getAttribute(PDO::ATTR_DRIVER_NAME));
        self::types(driver: $this->driver, table: $table);
    }

    /**
     * The statement that creates the table, for a migration.
     *
     * @throws IdempotencyException 5570 for a table out of the rules or a database the store does not know
     */
    public static function createTable(string $driver, string $table = self::TABLE): string
    {
        [$hash, $text, $options] = self::types(driver: $driver, table: $table);

        return "CREATE TABLE {$table} (key_hash {$hash} NOT NULL PRIMARY KEY, token {$hash} NOT NULL, fingerprint {$text} NOT NULL,"
            . " payload {$text} NULL, claimed_at BIGINT NOT NULL, locked_until BIGINT NOT NULL, completed_at BIGINT NULL, result_until BIGINT NULL){$options}";
    }

    /**
     * Runs $work in a transaction of the connection: commits it when $work
     * returns, and rolls it back when $work throws. When it does not roll
     * back, that is what fails, with what $work threw as its first cause: a
     * caller that expected its own failure must not take what was written as
     * undone.
     *
     * The transaction can end while $work runs. A database rolls it back, and
     * MySQL does so on a deadlock, or the work ends it itself. What $work
     * writes after that must not stay without its key. On MySQL it is written
     * in another transaction, because autocommit is off, and is rolled back.
     * On the others it may be committed already, so the keys stay, without a
     * result, and that is what fails. There a key is free until $work returns:
     * a request that takes it before that runs too.
     *
     * @template T
     *
     * @param Closure(): T $work
     *
     * @return T
     *
     * @throws IdempotencyException 5521 for a transaction that $work ended, 5540 for one that did not begin, did not commit or did not roll back
     */
    public function transactional(Closure $work): mixed
    {
        // Refused when the application has one open, which is then left as it is.
        self::step($this->pdo->beginTransaction(...));
        $automatic = $this->driver === 'mysql' && $this->pdo->getAttribute(PDO::ATTR_AUTOCOMMIT);

        try {
            if ($automatic) {
                $this->autocommit(false);
            }

            $result = $this->attempt($work);
            self::step($this->pdo->commit(...));

            return $result;
        } finally {
            // A commit leaves no transaction. PHP keeps the failure in flight as the last cause of what this throws.
            if ($this->pdo->inTransaction()) {
                self::step($this->pdo->rollBack(...));
            }

            if ($automatic) {
                $this->autocommit(true);
            }
        }
    }

    /**
     * @template T
     *
     * @param Closure(): T $work
     *
     * @return T
     *
     * @throws IdempotencyException 5521 for a transaction that $work ended, 5540 for a key that could not be kept then
     */
    private function attempt(Closure $work): mixed
    {
        $this->claimed = [];

        try {
            $result = $work();

            // Refused here, before the commit, and rolled back.
            if ($this->pdo->inTransaction() && !$this->holdsWhatItClaimed()) {
                throw TransactionBoundaryException::keyLost();
            }

            return $result;
        } finally {
            $claimed = $this->endOfTheWork();

            if (!$this->pdo->inTransaction()) {
                $this->keepWithoutAResult($claimed);

                throw TransactionBoundaryException::endedByTheWork();
            }
        }
    }

    /**
     * @throws IdempotencyException 5540 for a statement that failed, as each one does in a transaction that PostgreSQL gave up
     */
    private function holdsWhatItClaimed(): bool
    {
        foreach ($this->claimed ?? [] as $key => $pending) {
            if ($this->held($key)?->token !== $pending->token) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return array<string, Entry> what the work claimed
     */
    private function endOfTheWork(): array
    {
        [$claimed, $this->claimed] = [$this->claimed ?? [], null];

        return $claimed;
    }

    /**
     * Commits the claims again, as those of requests that were cut off. One
     * that is still there, or that another request made since, stays as it is.
     *
     * @param array<string, Entry> $claimed
     *
     * @throws IdempotencyException 5540 for a statement that failed
     */
    private function keepWithoutAResult(array $claimed): void
    {
        self::step($this->pdo->beginTransaction(...));

        foreach ($claimed as $key => $pending) {
            $this->insert(key: $key, pending: $pending, lockSeconds: 0);
        }

        self::step($this->pdo->commit(...));
    }

    /**
     * Turning it on commits what is open, so it is only done when nothing is.
     *
     * @throws IdempotencyException 5540 for a connection that refuses
     */
    private function autocommit(bool $on): void
    {
        self::step(fn(): bool => $this->pdo->setAttribute(PDO::ATTR_AUTOCOMMIT, $on));
    }

    /**
     * Claims the key in the transaction that is open. Until it ends the
     * database holds the key. The lock counts for a claim that is committed
     * before its result: after it the entry is an interrupted one, and still
     * holds the key.
     *
     * @throws IdempotencyException 5521 outside a transaction, 5540 for a statement that failed, 5541 for a row that does not read
     */
    #[Override]
    public function claim(string $key, Entry $pending, int $lockSeconds): ?Entry
    {
        if (!$this->pdo->inTransaction()) {
            throw TransactionBoundaryException::claimOutside();
        }

        if (!$this->insert(key: $key, pending: $pending, lockSeconds: $lockSeconds)) {
            return $this->held($key) ?? throw StoreUnavailableException::keyVanished();
        }

        if ($this->claimed !== null) {
            $this->claimed[$key] = $pending;
        }

        return null;
    }

    /**
     * @return bool whether nothing held the key
     *
     * @throws IdempotencyException 5540 for a statement that failed
     */
    private function insert(string $key, Entry $pending, int $lockSeconds): bool
    {
        $now = $this->now();
        $columns = "INTO {$this->table} (key_hash, token, fingerprint, claimed_at, locked_until) VALUES (?, ?, ?, ?, ?)";

        return $this->run(
            $this->driver === 'mysql' ? "INSERT IGNORE {$columns}" : "INSERT {$columns} ON CONFLICT (key_hash) DO NOTHING",
            [$key, $pending->token, base64_encode($pending->fingerprint), $now, $now + $lockSeconds * 1_000_000],
        )->rowCount() === 1;
    }

    #[Override]
    public function complete(string $key, Entry $completed, int $ttlSeconds): bool
    {
        $now = $this->now();

        return $this->run(
            "UPDATE {$this->table} SET payload = ?, completed_at = ?, result_until = ? WHERE key_hash = ? AND token = ? AND completed_at IS NULL",
            [base64_encode((string) $completed->payload), $now, $now + $ttlSeconds * 1_000_000, $key, $completed->token],
        )->rowCount() === 1;
    }

    /**
     * Gives the key back, in a statement of its own. Inside a transaction it
     * would delete the key and leave what the request wrote to be committed.
     *
     * @throws IdempotencyException 5521 inside a transaction, 5540 for a statement that failed
     */
    #[Override]
    public function release(string $key, Entry $pending): bool
    {
        if ($this->pdo->inTransaction()) {
            throw TransactionBoundaryException::releaseInside();
        }

        return $this->run("DELETE FROM {$this->table} WHERE key_hash = ? AND token = ? AND completed_at IS NULL", [$key, $pending->token])->rowCount() === 1;
    }

    /**
     * What holds $key. The database compares the time, so no driver decides
     * how a number is read. MySQL reads the row as it is now, and not as it
     * was when the transaction began.
     */
    #[Override]
    public function held(string $key): ?Entry
    {
        $now = $this->now();
        $row = $this->run(
            "SELECT token, fingerprint, payload, CASE WHEN completed_at IS NULL AND locked_until > ? THEN 'pending' WHEN completed_at IS NULL THEN 'interrupted' WHEN result_until > ? THEN 'kept' ELSE 'expired' END"
            . " FROM {$this->table} WHERE key_hash = ?" . ($this->driver === 'mysql' ? ' LOCK IN SHARE MODE' : ''),
            [$now, $now, $key],
        )->fetch(PDO::FETCH_NUM);

        if (!is_array($row)) {
            return null;
        }

        $entry = EntryCodec::ofColumns(token: $row[0] ?? null, fingerprint: $row[1] ?? null, payload: $row[2] ?? null);

        return match ($row[3] ?? null) {
            'pending' => $entry->pending(),
            'interrupted' => $entry->interrupted(),
            'expired' => $entry->withoutResult(),
            default => $entry->payload === null ? throw CorruptRecordException::notAnEntry() : $entry,
        };
    }

    /**
     * Erases the results whose time ended, and returns how many. The entries
     * stay, so their requests do not run again.
     *
     * @throws IdempotencyException 5540 for a statement that failed
     */
    public function eraseExpiredResults(): int
    {
        return $this->run("UPDATE {$this->table} SET payload = NULL WHERE payload IS NOT NULL AND result_until <= ?", [$this->now()])->rowCount();
    }

    /**
     * @param list<int|string> $values
     *
     * @throws IdempotencyException 5540 for a statement that failed
     */
    private function run(string $sql, array $values): PDOStatement
    {
        try {
            $statement = $this->pdo->prepare($sql);

            if ($statement === false) {
                throw StoreUnavailableException::commandRejected();
            }

            foreach ($values as $index => $value) {
                $statement->bindValue(param: $index + 1, value: $value, type: is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
            }

            return $statement->execute() ? $statement : throw StoreUnavailableException::commandRejected();
        } catch (PDOException $failure) {
            throw StoreUnavailableException::statementFailed($failure);
        }
    }

    /**
     * @param Closure(): bool $step one that begins, commits or rolls back a transaction
     *
     * @throws IdempotencyException 5540 for a step that failed, on a connection that throws and on one that does not
     */
    private static function step(Closure $step): void
    {
        try {
            $done = $step();
        } catch (PDOException $failure) {
            throw StoreUnavailableException::statementFailed($failure);
        }

        if (!$done) {
            throw StoreUnavailableException::commandRejected();
        }
    }

    /** Microseconds since the epoch, as an integer, so expiry compares exactly. */
    private function now(): int
    {
        return (int) $this->clock->now()->format('Uu');
    }

    private static function driver(mixed $name): string
    {
        return is_string($name) ? $name : '';
    }

    /**
     * @return array{string, string, string}
     *
     * @throws IdempotencyException 5570 for a table out of the rules or a database the store does not know
     */
    private static function types(string $driver, string $table): array
    {
        if (preg_match(self::NAME, $table) !== 1) {
            throw InvalidSettingException::tableOutOfRules();
        }

        return self::TYPES[$driver] ?? throw InvalidSettingException::driverNotSupported();
    }
}
