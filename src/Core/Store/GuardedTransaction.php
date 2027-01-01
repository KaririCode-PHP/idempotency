<?php

declare(strict_types=1);

namespace KaririCode\Idempotency\Core\Store;

use Closure;
use KaririCode\Idempotency\Exception\IdempotencyException;
use KaririCode\Idempotency\Exception\StoreUnavailableException;
use PDO;
use PDOException;

// ── Transaction: GuardedTransaction ──────────────────────────────────
// The transaction of a work, and what holds back the writes after its end.
// ─────────────────────────────────────────────────────────────────────

/**
 * Begins and ends the transaction in which PdoStore runs a work. The database
 * or the work can end it before the work returns, and its keys go with it. What
 * the work writes after that must not stay beside what another request writes
 * with the same key, so until the work returned:
 *
 * - MySQL and MariaDB do not commit by themselves: those writes are in another
 *   transaction, which is rolled back;
 * - PostgreSQL only reads outside the transaction of the work, so they fail;
 * - SQLite keeps its lock for writing, so no other connection takes the key. In
 *   WAL mode it gives the lock back, and the next write needs the whole file:
 *   it fails while another connection has it open.
 *
 * PostgreSQL and SQLite stay as they are on a persistent connection, which the
 * next request would get like that if this one died, and PostgreSQL behind a
 * pooler, where another client would.
 *
 * Preconditions: a connection to PostgreSQL, MySQL, MariaDB or SQLite.
 *
 * Thread-safety: one connection, as PDO itself.
 *
 * Side effects: the transaction, and the settings of the connection until
 * close().
 *
 * Example:
 *
 *     $transaction->begin();
 *     try {
 *         $transaction->guard();
 *         $work();
 *         $transaction->commit();
 *     } finally {
 *         $transaction->close();
 *     }
 *
 * References: PostgreSQL 17 SET TRANSACTION; SQLite PRAGMA locking_mode;
 * MySQL 8.4 §17.7.2.2; ADR-006.
 *
 * @internal
 */
final class GuardedTransaction
{
    private bool $guarded = false;

    public function __construct(
        private readonly PDO $pdo,
        private readonly string $driver,
    ) {}

    /**
     * Refused when the application has one open, which is then left as it is.
     *
     * @throws IdempotencyException 5540 for a transaction that did not begin
     */
    public function begin(): void
    {
        self::step($this->pdo->beginTransaction(...));
    }

    /**
     * Before the work. SQLite waits for the first claim, because it keeps only
     * a lock that it has.
     *
     * @throws IdempotencyException 5540 for a connection that refuses
     */
    public function guard(): void
    {
        if ($this->driver !== 'sqlite') {
            $this->hold();
        }
    }

    /**
     * After the work claimed a key.
     *
     * @throws IdempotencyException 5540 for a connection that refuses
     */
    public function claimed(): void
    {
        $this->hold();
    }

    public function isOpen(): bool
    {
        return $this->pdo->inTransaction();
    }

    /**
     * Begins one that may write, after the work ended its own.
     *
     * @throws IdempotencyException 5540 for a transaction that did not begin
     */
    public function beginAgain(): void
    {
        $this->begin();

        if ($this->guarded && $this->driver === 'pgsql') {
            $this->send('SET TRANSACTION READ WRITE');
        }
    }

    /**
     * @throws IdempotencyException 5540 for a transaction that did not commit
     */
    public function commit(): void
    {
        $this->giveTheLockBack();
        self::step($this->pdo->commit(...));
    }

    /**
     * Rolls back what is still open, and then leaves the connection as it was.
     * In this order: turning autocommit on commits what is open.
     *
     * @throws IdempotencyException 5540 for a transaction that did not roll back
     */
    public function close(): void
    {
        // A commit leaves no transaction. PHP keeps the failure in flight as the last cause of what this throws.
        if ($this->isOpen()) {
            $this->giveTheLockBack();
            self::step($this->pdo->rollBack(...));
        }

        if ($this->guarded) {
            $this->guarded = false;
            $this->set(on: false);
        }
    }

    /** SQLite gives it back at the end of the transaction, and only then removes its journal. */
    private function giveTheLockBack(): void
    {
        if ($this->guarded && $this->driver === 'sqlite') {
            $this->guarded = false;
            $this->send('PRAGMA main.locking_mode = NORMAL');
        }
    }

    private function hold(): void
    {
        if (!$this->guarded && $this->canBeGuarded()) {
            $this->guarded = true;
            $this->set(on: true);
        }
    }

    /** Whether the connection is not like that already, and nobody else would find it so. */
    private function canBeGuarded(): bool
    {
        if ($this->driver === 'mysql') {
            return (bool) $this->pdo->getAttribute(PDO::ATTR_AUTOCOMMIT);
        }

        if ($this->pdo->getAttribute(PDO::ATTR_PERSISTENT)) {
            return false;
        }

        return $this->driver === 'sqlite'
            ? $this->answer('PRAGMA main.locking_mode') === 'normal'
            : $this->answer(sprintf("SELECT 'writes' WHERE pg_backend_pid() = %d AND current_setting('transaction_read_only') = 'off'", self::process($this->pdo->getAttribute(PDO::ATTR_SERVER_INFO)))) === 'writes';
    }

    /** The process of the server that PDO connected to. Behind a pooler another one answers. */
    private static function process(mixed $info): int
    {
        return is_string($info) && preg_match('/\APID: (\d+);/', $info, $found) === 1 ? (int) $found[1] : 0;
    }

    private function answer(string $question): mixed
    {
        try {
            $answer = $this->pdo->query($question);
        } catch (PDOException $failure) {
            throw StoreUnavailableException::statementFailed($failure);
        }

        return $answer === false ? throw StoreUnavailableException::commandRejected() : $answer->fetchColumn();
    }

    /**
     * A setting of a PostgreSQL session goes with the transaction that is rolled
     * back, so the one that is open, still empty, is committed with it. The lock
     * of SQLite is free when the connection next reads the file.
     */
    private function set(bool $on): void
    {
        if ($this->driver === 'mysql') {
            self::step(fn(): bool => $this->pdo->setAttribute(PDO::ATTR_AUTOCOMMIT, !$on));

            return;
        }

        $this->send(match ([$this->driver, $on]) {
            ['pgsql', true] => 'SET default_transaction_read_only = on; COMMIT; BEGIN READ WRITE',
            ['pgsql', false] => 'SET default_transaction_read_only = off',
            [$this->driver, true] => 'PRAGMA main.locking_mode = EXCLUSIVE',
            default => 'PRAGMA main.locking_mode = NORMAL; PRAGMA main.user_version',
        });
    }

    private function send(string $command): void
    {
        self::step(fn(): bool => $this->pdo->exec($command) !== false);
    }

    /**
     * @param Closure(): bool $step one that begins or ends a transaction, or sets up the connection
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
}
