<?php

declare(strict_types=1);

namespace KaririCode\Idempotency\Tests\Integration\Integration\Http;

use Closure;
use DomainException;
use KaririCode\Http\Core\Factory\HttpFactory;
use KaririCode\Idempotency\Core\Idempotency;
use KaririCode\Idempotency\Core\Store\EntryCodec;
use KaririCode\Idempotency\Core\Store\PdoStore;
use KaririCode\Idempotency\Core\SystemClock;
use KaririCode\Idempotency\Exception\InvalidSettingException;
use KaririCode\Idempotency\Exception\StoreUnavailableException;
use KaririCode\Idempotency\Exception\TransactionBoundaryException;
use KaririCode\Idempotency\Integration\Http\IdempotencyMiddleware;
use KaririCode\Idempotency\Integration\Http\KeyField;
use KaririCode\Idempotency\Integration\Http\ResponseRecord;
use KaririCode\Idempotency\Tests\Support\CountingHandler;
use KaririCode\Idempotency\Tests\Support\LostConnection;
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
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Throwable;

/**
 * SPEC-001 §5: what a handler wrote commits with its key and its response, or
 * is rolled back with them, with the keys in the database of the effect.
 */
#[CoversClass(IdempotencyMiddleware::class)]
#[CoversClass(TransactionBoundaryException::class)]
#[UsesClass(InvalidSettingException::class)]
#[UsesClass(StoreUnavailableException::class)]
#[UsesClass(PdoStore::class)]
#[UsesClass(EntryCodec::class)]
#[UsesClass(SystemClock::class)]
#[UsesClass(Idempotency::class)]
#[UsesClass(Claim::class)]
#[UsesClass(Entry::class)]
#[UsesClass(IdempotencyKey::class)]
#[UsesClass(KeyFormat::class)]
#[UsesClass(KeyField::class)]
#[UsesClass(ResponseRecord::class)]
final class IdempotencyMiddlewareTest extends TestCase
{
    use UsesDatabases;

    /** @return iterable<string, array{string, int}> */
    public static function answersThatAreNotKept(): iterable
    {
        foreach (self::databases() as $name => [$driver]) {
            foreach ([408, 409, 425, 429, 500, 503] as $status) {
                yield "{$status} on {$name}" => [$driver, $status];
            }
        }
    }

    #[Test]
    #[DataProvider('answersThatAreNotKept')]
    public function whatWasWrittenBeforeAnAnswerThatIsNotKeptIsRolledBackWithItsKey(string $driver, int $status): void
    {
        $pdo = $this->database($driver);
        $store = new PdoStore($pdo, $this->table);
        $middleware = $this->middleware($store, $store->transactional(...));

        $response = $middleware->process($this->post(), $this->writing($pdo, $status));

        self::assertSame([$status, 'the answer'], [$response->getStatusCode(), (string) $response->getBody()], 'the client gets the answer of the handler');
        self::assertSame([0, 0, false], [$this->books($pdo), $this->rows($pdo), $pdo->inTransaction()], 'and nothing of its request stays');

        self::assertSame(201, $middleware->process($this->post(), $this->writing($pdo, 201))->getStatusCode(), 'so the same request runs again');
        self::assertSame([1, 1], [$this->books($pdo), $this->rows($pdo)]);
    }

    #[Test]
    #[DataProvider('databases')]
    public function whatWasWrittenBeforeAFailureIsRolledBackWithItsKey(string $driver): void
    {
        $pdo = $this->database($driver);
        $store = new PdoStore($pdo, $this->table);
        $failure = new DomainException('a rule');

        try {
            $this->middleware($store, $store->transactional(...))->process($this->post(), new CountingHandler(function () use ($pdo, $failure): never {
                $this->addBook($pdo);

                throw $failure;
            }));
            self::fail('the failure of the handler goes on');
        } catch (DomainException $thrown) {
            self::assertSame($failure, $thrown);
        }

        self::assertSame([0, 0, false], [$this->books($pdo), $this->rows($pdo), $pdo->inTransaction()]);
    }

    /** @return iterable<string, array{string, int, int, int}> the database, the first answer, how many books there are after it, and the second answer */
    public static function transactionsThatEndUnderTheHandler(): iterable
    {
        foreach ([201, 409] as $status) {
            yield "{$status} on SQLite" => ['sqlite', $status, 1, 409];
            yield "{$status} on PostgreSQL" => ['pgsql', $status, 0, 409];
            yield "{$status} on MySQL or MariaDB" => ['mysql', $status, 0, 201];
        }
    }

    /** The handler goes on after its transaction is over, as one that takes a deadlock for a passing failure. */
    #[Test]
    #[Group('fail-closed')]
    #[DataProvider('transactionsThatEndUnderTheHandler')]
    public function whatIsWrittenAfterTheTransactionEndedIsNotWrittenTwice(string $driver, int $status, int $books, int $second): void
    {
        $pdo = $this->database($driver);
        $store = new PdoStore($pdo, $this->table);
        $middleware = $this->middleware($store, $store->transactional(...));
        $handler = new CountingHandler(function (ServerRequestInterface $request, int $calls) use ($pdo, $status): ResponseInterface {
            $calls === 1 && $pdo->exec('ROLLBACK');
            $this->addBook($pdo);

            return new HttpFactory()->createResponse($calls === 1 ? $status : 201);
        });

        try {
            self::assertSame([409, 0], [$middleware->process($this->post(), $handler)->getStatusCode(), $books], 'an answer that says "try again" leaves only when nothing stays');
        } catch (TransactionBoundaryException) {
            self::assertSame($books, $this->books($pdo));
        }

        $again = $middleware->process($this->post(), $handler);

        self::assertSame($second, $again->getStatusCode());
        self::assertSame([$second === 201 ? 1 : $books, 1], [$this->books($pdo), $this->rows($pdo)]);
    }

    #[Test]
    #[DataProvider('databases')]
    public function whatWasWrittenBeforeAnAnswerThatIsKeptCommitsWithItsKeyOnce(string $driver): void
    {
        $pdo = $this->database($driver);
        $store = new PdoStore($pdo, $this->table);
        $middleware = $this->middleware($store, $store->transactional(...));
        $handler = $this->writing($pdo, 201);

        $first = $middleware->process($this->post(), $handler);
        $again = $middleware->process($this->post(), $handler);

        self::assertSame([[201, 'the answer'], [201, 'the answer']], [[$first->getStatusCode(), (string) $first->getBody()], [$again->getStatusCode(), (string) $again->getBody()]]);
        self::assertSame([1, 1, 1], [$handler->calls, $this->books($pdo), $this->rows($pdo)]);
    }

    #[Test]
    #[Group('fail-closed')]
    #[DataProvider('databases')]
    public function aCommitThatFailsIsNotAnsweredAsASuccess(string $driver): void
    {
        $pdo = $this->database($driver);
        $failure = new PDOException('the connection was lost while it committed');
        $transaction = static function (Closure $work) use ($pdo, $failure): never {
            $pdo->beginTransaction();
            $work();
            $pdo->rollBack();

            throw $failure;
        };

        try {
            $this->middleware(new PdoStore($pdo, $this->table), $transaction)->process($this->post(), $this->writing($pdo, 201));
            self::fail('the 201 left without its book');
        } catch (PDOException $thrown) {
            self::assertSame($failure, $thrown);
        }

        self::assertSame([0, 0], [$this->books($pdo), $this->rows($pdo)]);
    }

    /**
     * The handler wrote and answered 409, and the write was not undone: the
     * client must not read "try again" as "nothing happened".
     *
     * @param class-string<PDO> $connection
     */
    #[Test]
    #[Group('fail-closed')]
    #[TestWith([LostConnection::class])]
    #[TestWith([SilentConnection::class])]
    public function anAnswerThatIsNotKeptDoesNotLeaveWhenItsTransactionDidNotRollBack(string $connection): void
    {
        $pdo = new $connection('sqlite::memory:');
        $pdo->exec(PdoStore::createTable('sqlite', $this->table));
        $pdo->exec("CREATE TABLE {$this->table}_books (title VARCHAR(20))");
        $store = new PdoStore($pdo, $this->table);
        $handler = $this->writing($pdo, 409);

        try {
            $this->middleware($store, $store->transactional(...))->process($this->post(), $handler);
            self::fail('the client read 409, and the book is still there');
        } catch (StoreUnavailableException $failure) {
            self::assertSame(5540, $failure->getCode());
        }

        self::assertSame([1, 1, 1], [$handler->calls, $this->books($pdo), $this->rows($pdo)], 'and whoever commits it commits its key');
    }

    /** Over the transaction of the store, and over one that knows nothing of keys. */
    #[Test]
    #[Group('fail-closed')]
    #[DataProvider('databases')]
    public function aHandlerThatEndsTheTransactionOfItsKeyIsNotAnsweredAsASuccess(string $driver): void
    {
        $pdo = $this->database($driver);
        $store = new PdoStore($pdo, $this->table);
        $handler = new CountingHandler(function () use ($pdo): ResponseInterface {
            $pdo->rollBack();
            $pdo->beginTransaction();
            $this->addBook($pdo);

            return new HttpFactory()->createResponse(201);
        });
        $plain = static function (Closure $work) use ($pdo): ResponseInterface {
            $pdo->beginTransaction();

            try {
                $response = $work();
                self::assertInstanceOf(ResponseInterface::class, $response);
                $pdo->commit();

                return $response;
            } catch (Throwable $failure) {
                $pdo->rollBack();

                throw $failure;
            }
        };

        foreach ([$store->transactional(...), $plain] as $transaction) {
            try {
                $this->middleware($store, $transaction)->process($this->post(), $handler);
                self::fail('the book could commit without its key');
            } catch (TransactionBoundaryException $refused) {
                self::assertSame(TransactionBoundaryException::keyLost()->getMessage(), $refused->getMessage());
            } catch (PDOException $refused) {
                self::assertSame('25006', $refused->getCode(), 'PostgreSQL took no book after the end of the transaction');
            }

            self::assertSame([0, 0], [$this->books($pdo), $this->rows($pdo)]);
        }
    }

    #[Test]
    #[Group('fail-closed')]
    public function aTransactionThatDoesNotRunTheRequestIsRefused(): void
    {
        $pdo = $this->database('sqlite');

        $this->expectExceptionObject(TransactionBoundaryException::notRun());

        $this->middleware(new PdoStore($pdo, $this->table), static fn(): null => null)->process($this->post(), $this->writing($pdo, 201));
    }

    /** An application that opens the transaction itself, and commits whatever came back. */
    #[Test]
    #[DataProvider('answersThatAreNotKept')]
    public function aWriteThatTheApplicationCommitsAnywayCommitsWithItsKey(string $driver, int $status): void
    {
        $pdo = $this->database($driver);
        $middleware = $this->middleware(new PdoStore($pdo, $this->table), static fn(Closure $work): mixed => $work());
        $handler = $this->writing($pdo, $status);

        foreach ([$status, 409] as $answer) {
            $pdo->beginTransaction();
            self::assertSame($answer, $middleware->process($this->post(), $handler)->getStatusCode());
            $pdo->commit();
            self::assertSame([1, 1, 1], [$handler->calls, $this->books($pdo), $this->rows($pdo)], 'the book is there with its key, so the same request does not write again');
        }
    }

    #[Test]
    #[Group('fail-closed')]
    public function aStoreInATransactionAndAMiddlewareWithoutOneAreRefusedTogether(): void
    {
        $factory = new HttpFactory();

        $this->expectExceptionObject(InvalidSettingException::transactionMissing());

        new IdempotencyMiddleware(idempotency: new Idempotency(new PdoStore($this->database('sqlite'), $this->table)), scope: static fn(): string => 'ana', responses: $factory, streams: $factory);
    }

    /** @param Closure(Closure(): ResponseInterface): mixed $transaction */
    private function middleware(PdoStore $store, Closure $transaction): IdempotencyMiddleware
    {
        $factory = new HttpFactory();

        return new IdempotencyMiddleware(idempotency: new Idempotency($store), scope: static fn(): string => 'ana', responses: $factory, streams: $factory, transaction: $transaction);
    }

    private function writing(PDO $pdo, int $status): CountingHandler
    {
        return new CountingHandler(function () use ($pdo, $status): ResponseInterface {
            $this->addBook($pdo);
            $factory = new HttpFactory();

            return $factory->createResponse($status)->withBody($factory->createStream('the answer'));
        });
    }

    private function post(): ServerRequestInterface
    {
        $factory = new HttpFactory();

        return $factory->createServerRequest('POST', 'https://api.example.com/books')
            ->withHeader('Idempotency-Key', '"create-the-book-iracema"')
            ->withBody($factory->createStream('{"title":"Iracema"}'));
    }
}
