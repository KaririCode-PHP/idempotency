<?php

declare(strict_types=1);

namespace KaririCode\Idempotency\Core\Store;

use KaririCode\Idempotency\Contract\IdempotencyStore;
use KaririCode\Idempotency\Core\SystemClock;
use KaririCode\Idempotency\Exception\CorruptRecordException;
use KaririCode\Idempotency\Exception\IdempotencyException;
use KaririCode\Idempotency\Exception\InvalidSettingException;
use KaririCode\Idempotency\Exception\StoreUnavailableException;
use KaririCode\Idempotency\Exception\TransactionRequiredException;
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
 * the result: the entry stays, and says that the request ran. A claim that
 * was committed without a result is an operation whose outcome nobody knows,
 * so its lock gives nothing back either: the application finds out what
 * happened and settles the claim, with complete() or release().
 *
 * Preconditions: claim() runs inside a transaction of $pdo, which is the
 * connection of the effect too; the table is the one createTable() gives.
 *
 * Thread-safety: as safe to share as the connection is.
 *
 * Side effects: reads and writes the table; claim() can wait for another
 * transaction as long as the database lets it.
 *
 * Example:
 *
 *     $pdo->beginTransaction();
 *     $claim = $idempotency->begin($key, $digest, scope: $tenant);   // over a PdoStore($pdo)
 *     if ($claim->outcome === Outcome::Acquired) { $idempotency->complete($claim, $addBook()); }
 *     $pdo->commit();
 *
 * References: ASVS 5.0 V2.3.3, V15.4.2; ADR-006.
 *
 * @api
 */
final readonly class PdoStore implements IdempotencyStore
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

    private string $driver;

    /**
     * @throws IdempotencyException 5570 for a table out of the rules or a database the store does not know
     */
    public function __construct(
        private PDO $pdo,
        private string $table = self::TABLE,
        private ClockInterface $clock = new SystemClock(),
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
            . " payload {$text} NULL, claimed_at BIGINT NOT NULL, completed_at BIGINT NULL, result_until BIGINT NULL){$options}";
    }

    /**
     * Claims the key in the transaction that is open. The lock is not used:
     * until the transaction ends the database holds the key, and after it a
     * claim without a result stays until the application settles it.
     *
     * @throws IdempotencyException 5521 outside a transaction, 5540 for a statement that failed, 5541 for a row that does not read
     */
    #[Override]
    public function claim(string $key, Entry $pending, int $lockSeconds): ?Entry
    {
        if (!$this->pdo->inTransaction()) {
            throw TransactionRequiredException::forClaim();
        }

        $columns = "INTO {$this->table} (key_hash, token, fingerprint, claimed_at) VALUES (?, ?, ?, ?)";
        $claimed = $this->run(
            $this->driver === 'mysql' ? "INSERT IGNORE {$columns}" : "INSERT {$columns} ON CONFLICT (key_hash) DO NOTHING",
            [$key, $pending->token, base64_encode($pending->fingerprint), $this->now()],
        );

        return $claimed->rowCount() === 1 ? null : $this->held($key);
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

    #[Override]
    public function release(string $key, Entry $pending): bool
    {
        return $this->run("DELETE FROM {$this->table} WHERE key_hash = ? AND token = ? AND completed_at IS NULL", [$key, $pending->token])->rowCount() === 1;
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
     * What holds $key. The database compares the time, so no driver decides
     * how a number is read. MySQL reads the row as it is now, and not as it
     * was when the transaction began.
     *
     * @throws IdempotencyException 5540 for a key that is gone, 5541 for a row that does not read
     */
    private function held(string $key): Entry
    {
        $row = $this->run(
            "SELECT token, fingerprint, payload, CASE WHEN completed_at IS NULL THEN 'pending' WHEN result_until > ? THEN 'kept' ELSE 'expired' END"
            . " FROM {$this->table} WHERE key_hash = ?" . ($this->driver === 'mysql' ? ' LOCK IN SHARE MODE' : ''),
            [$this->now(), $key],
        )->fetch(PDO::FETCH_NUM);

        if (!is_array($row)) {
            throw StoreUnavailableException::keyVanished();
        }

        $entry = EntryCodec::ofColumns(token: $row[0] ?? null, fingerprint: $row[1] ?? null, payload: $row[2] ?? null);

        return match ($row[3] ?? null) {
            'pending' => $entry->pending(),
            'expired' => $entry->withoutResult(),
            default => $entry->payload === null ? throw CorruptRecordException::notAnEntry() : $entry,
        };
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
