<?php

declare(strict_types=1);

namespace KaririCode\Idempotency\Tests\Support;

use KaririCode\Idempotency\Core\Store\PdoStore;
use Override;
use PDO;

/**
 * The databases that the integration tests of PdoStore use: SQLite in a file,
 * and the PostgreSQL and the MySQL or MariaDB whose DSNs are in
 * IDEMPOTENCY_PGSQL and IDEMPOTENCY_MYSQL. Without a DSN the test is skipped.
 */
trait UsesDatabases
{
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
            $pdo->exec('DROP TABLE IF EXISTS ' . $this->table . '_stock');
        }

        $this->connections = [];
        @unlink($this->file);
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
        return $this->connections[$driver . count($this->connections)] = new PDO($this->dsn($driver), $this->user($driver));
    }

    private function dsn(string $driver): string
    {
        $dsn = $driver === 'sqlite' ? 'sqlite:' . $this->file : (string) getenv('IDEMPOTENCY_' . strtoupper($driver));

        if ($dsn === '') {
            self::markTestSkipped('IDEMPOTENCY_' . strtoupper($driver) . ' names no database');
        }

        return $dsn;
    }

    private function user(string $driver): ?string
    {
        $user = getenv('IDEMPOTENCY_' . strtoupper($driver) . '_USER');

        return $user === false ? null : $user;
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
