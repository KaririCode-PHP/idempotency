<?php

declare(strict_types=1);

namespace KaririCode\Idempotency\Tests\Unit\Provider;

use Closure;
use DomainException;
use KaririCode\Contract\DI\BindableContainer;
use KaririCode\Http\Core\Factory\HttpFactory;
use KaririCode\Idempotency\Contract\IdempotencyStore;
use KaririCode\Idempotency\Core\Idempotency;
use KaririCode\Idempotency\Core\Store\EntryCodec;
use KaririCode\Idempotency\Core\Store\GuardedTransaction;
use KaririCode\Idempotency\Core\Store\InMemoryStore;
use KaririCode\Idempotency\Core\Store\PdoStore;
use KaririCode\Idempotency\Core\SystemClock;
use KaririCode\Idempotency\Exception\InvalidSettingException;
use KaririCode\Idempotency\Integration\Http\IdempotencyMiddleware;
use KaririCode\Idempotency\Integration\Http\KeyField;
use KaririCode\Idempotency\Integration\Http\ResponseRecord;
use KaririCode\Idempotency\Provider\IdempotencyServiceProvider;
use KaririCode\Idempotency\Tests\Support\ArrayContainer;
use KaririCode\Idempotency\Tests\Support\CountingHandler;
use KaririCode\Idempotency\Tests\Support\ManualClock;
use KaririCode\Idempotency\ValueObject\Claim;
use KaririCode\Idempotency\ValueObject\Entry;
use KaririCode\Idempotency\ValueObject\IdempotencyKey;
use KaririCode\Idempotency\ValueObject\KeyFormat;
use Override;
use PDO;
use PDOStatement;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Throwable;

#[CoversClass(IdempotencyServiceProvider::class)]
#[UsesClass(Claim::class)]
#[UsesClass(Entry::class)]
#[UsesClass(EntryCodec::class)]
#[UsesClass(GuardedTransaction::class)]
#[UsesClass(Idempotency::class)]
#[UsesClass(IdempotencyKey::class)]
#[UsesClass(IdempotencyMiddleware::class)]
#[UsesClass(InMemoryStore::class)]
#[UsesClass(InvalidSettingException::class)]
#[UsesClass(KeyField::class)]
#[UsesClass(KeyFormat::class)]
#[UsesClass(PdoStore::class)]
#[UsesClass(ResponseRecord::class)]
#[UsesClass(SystemClock::class)]
final class IdempotencyServiceProviderTest extends TestCase
{
    private const string KEY = '8e03978e-40d5-43e8-bc93-6894a57f9324';

    private HttpFactory $http;

    private ArrayContainer $container;

    #[Override]
    protected function setUp(): void
    {
        $this->http = new HttpFactory();
        $this->container = new ArrayContainer();
        $this->container->instance(ResponseFactoryInterface::class, $this->http);
        $this->container->instance(StreamFactoryInterface::class, $this->http);
    }

    /** A store that holds the keys itself would forget them if it were built for each request. */
    #[Test]
    public function aStoreOutsideATransactionIsBuiltOnce(): void
    {
        $built = 0;
        new IdempotencyServiceProvider(scope: self::shop(...), store: static function () use (&$built): InMemoryStore {
            ++$built;

            return new InMemoryStore();
        })->register($this->container);
        $handler = $this->handler();

        $first = $this->middleware()->process($this->post('{"copies":1}'), $handler);
        $retry = $this->middleware()->process($this->post('{"copies":1}'), $handler);

        self::assertSame([1, 1], [$handler->calls, $built]);
        self::assertSame((string) $first->getBody(), (string) $retry->getBody());
        self::assertSame($this->middleware(), $this->middleware());
        self::assertSame($this->container->get(Idempotency::class), $this->container->get(Idempotency::class));
        self::assertInstanceOf(InMemoryStore::class, $this->container->get(IdempotencyStore::class));
    }

    /** A connection that was opened again is another PDO, and the store has to follow it. */
    #[Test]
    public function aStoreInATransactionIsBuiltWithTheConnectionOfTheMoment(): void
    {
        $this->container->instance(PDO::class, $this->database());
        $this->registerInDatabase();
        $handler = $this->handler();
        $this->middleware()->process($this->post('{"copies":1}'), $handler);

        $this->container->instance(PDO::class, $second = $this->database());
        $this->middleware()->process($this->post('{"copies":1}'), $handler);

        self::assertSame(2, $handler->calls, 'the second database has no key yet');
        self::assertSame(1, self::rows($second, PdoStore::TABLE));
        self::assertNotSame($this->container->get(Idempotency::class), $this->container->get(Idempotency::class));
    }

    #[Test]
    #[Group('fail-closed')]
    public function theOwnerOfTheTransactionCommitsTheKeyWithTheEffectOrNeither(): void
    {
        $this->container->instance(PDO::class, $database = $this->database());
        $this->registerInDatabase();
        $order = static function (bool $fails) use ($database): CountingHandler {
            return new CountingHandler(static function () use ($database, $fails): ResponseInterface {
                $database->exec('INSERT INTO orders (copies) VALUES (1)');

                return $fails ? throw new DomainException('The shop closed.') : new HttpFactory()->createResponse(201);
            });
        };

        try {
            $this->middleware()->process($this->post('{"copies":1}'), $order(true));
            self::fail('The handler failed.');
        } catch (DomainException) {
            self::assertSame([0, 0], [self::rows($database, 'orders'), self::rows($database, PdoStore::TABLE)]);
        }

        self::assertSame(201, $this->middleware()->process($this->post('{"copies":1}'), $order(false))->getStatusCode());
        self::assertSame(201, $this->middleware()->process($this->post('{"copies":1}'), $order(true))->getStatusCode(), 'replayed, and the handler did not run');
        self::assertSame([1, 1], [self::rows($database, 'orders'), self::rows($database, PdoStore::TABLE)]);
    }

    #[Test]
    #[Group('fail-closed')]
    public function aStoreInATransactionNeedsItsOwner(): void
    {
        $this->container->instance(PDO::class, $this->database());
        new IdempotencyServiceProvider(scope: self::shop(...), store: self::inDatabase(...))->register($this->container);

        $this->expectExceptionObject(InvalidSettingException::transactionMissing());
        $this->container->get(IdempotencyMiddleware::class);
    }

    /** Two shops chose the same key, and each gets its own answer. */
    #[Test]
    #[Group('fail-closed')]
    public function theScopeIsAskedOfTheRequestAndTheContainer(): void
    {
        new IdempotencyServiceProvider(store: self::memory(...), scope: static function (ServerRequestInterface $request, BindableContainer $services): string {
            $shop = $services->get('shop');

            return (is_string($shop) ? $shop : '') . $request->getHeaderLine('X-Counter');
        })->register($this->container);
        $handler = $this->handler();

        foreach ([['sertao', '1'], ['sertao', '1'], ['sertao', '2'], ['cais', '1']] as [$shop, $counter]) {
            $this->container->instance('shop', $shop);
            $this->middleware()->process($this->post('{"copies":1}')->withHeader('X-Counter', $counter), $handler);
        }

        self::assertSame(3, $handler->calls);
    }

    #[Test]
    public function itsSettingsReachTheMiddleware(): void
    {
        new IdempotencyServiceProvider(
            scope: self::shop(...),
            store: self::memory(...),
            format: KeyFormat::uuid(),
            methods: ['PUT'],
            documentation: 'https://developer.example.com/keys',
            fingerprint: static fn(ServerRequestInterface $request, string $body): string => $request->getMethod() . strlen($body),
        )->register($this->container);
        $handler = $this->handler();
        $put = fn(string $body, string $key): ResponseInterface => $this->middleware()->process($this->request('PUT', $body, $key), $handler);

        $this->middleware()->process($this->http->createServerRequest('POST', '/orders'), $handler);
        self::assertSame(1, $handler->calls, 'POST is not guarded');

        self::assertSame(200, $put('{"copies":1}', self::KEY)->getStatusCode());
        self::assertSame(200, $put('{"copies":2}', self::KEY)->getStatusCode(), 'the same by the fingerprint of the application');
        self::assertSame(422, $put('{"copies":10}', self::KEY)->getStatusCode());
        self::assertSame(2, $handler->calls);

        $refused = $put('{"copies":1}', 'a-key-that-is-not-a-uuid');
        self::assertSame(400, $refused->getStatusCode());
        self::assertSame('<https://developer.example.com/keys>; rel="describedby"', $refused->getHeaderLine('Link'));
    }

    #[Test]
    public function aKeyIsRequiredUnlessTheApplicationSaysOtherwise(): void
    {
        $handler = $this->handler();

        new IdempotencyServiceProvider(scope: self::shop(...), store: self::memory(...))->register($this->container);
        self::assertSame(400, $this->middleware()->process($this->http->createServerRequest('POST', '/orders'), $handler)->getStatusCode());
        self::assertSame(400, $this->middleware()->process($this->http->createServerRequest('PATCH', '/orders/1'), $handler)->getStatusCode());

        $this->setUp();
        new IdempotencyServiceProvider(scope: self::shop(...), store: self::memory(...), required: false)->register($this->container);
        self::assertSame(200, $this->middleware()->process($this->http->createServerRequest('POST', '/orders'), $handler)->getStatusCode());
        self::assertSame(1, $handler->calls);
    }

    #[Test]
    public function itsTimesReachTheKeys(): void
    {
        $clock = new ManualClock();
        new IdempotencyServiceProvider(scope: self::shop(...), store: static fn(): InMemoryStore => new InMemoryStore($clock), ttlSeconds: 20, lockSeconds: 10)->register($this->container);
        $idempotency = $this->container->get(Idempotency::class);
        self::assertInstanceOf(Idempotency::class, $idempotency);
        $begin = static fn(): string => $idempotency->begin(new IdempotencyKey(self::KEY), 'order')->outcome->name;

        self::assertSame('Acquired', $begin());
        $clock->advance(9_999_999);
        self::assertSame('Outstanding', $begin());
        $clock->advance(1);
        $claim = $idempotency->begin(new IdempotencyKey(self::KEY), 'order');
        self::assertSame('Acquired', $claim->outcome->name, 'the lock ended');

        $idempotency->complete($claim, 'order 1');
        $clock->advance(19_999_999);
        self::assertSame('Replayed', $begin());
        $clock->advance(1);
        self::assertSame('Acquired', $begin(), 'the time to live ended');
    }

    #[Test]
    public function aCompletedKeyLivesForADayAndAKeyInFlightForAMinute(): void
    {
        $clock = new ManualClock();
        new IdempotencyServiceProvider(scope: self::shop(...), store: static fn(): InMemoryStore => new InMemoryStore($clock))->register($this->container);
        $idempotency = $this->container->get(Idempotency::class);
        self::assertInstanceOf(Idempotency::class, $idempotency);
        $begin = static fn(): Claim => $idempotency->begin(new IdempotencyKey(self::KEY), 'order');

        $begin();
        $clock->advance(59_999_999);
        self::assertSame('Outstanding', $begin()->outcome->name);
        $clock->advance(1);
        $claim = $begin();
        self::assertSame('Acquired', $claim->outcome->name);

        $idempotency->complete($claim, 'order 1');
        $clock->advance(86_399_999_999);
        self::assertSame('Replayed', $begin()->outcome->name);
        $clock->advance(1);
        self::assertSame('Acquired', $begin()->outcome->name);
    }

    #[Test]
    #[Group('fail-closed')]
    public function withoutThePsr17FactoriesThereIsNoMiddleware(): void
    {
        foreach ([ResponseFactoryInterface::class, StreamFactoryInterface::class] as $missing) {
            $this->setUp();
            new IdempotencyServiceProvider(scope: self::shop(...), store: self::memory(...))->register($this->container);
            $this->container->instance($missing, 'not a factory');

            self::assertSame(InvalidSettingException::serviceNotBound()->getMessage(), $this->refusal(), $missing);
        }

        $this->container = new ArrayContainer();
        new IdempotencyServiceProvider(scope: self::shop(...), store: self::memory(...))->register($this->container);
        self::assertSame(InvalidSettingException::serviceNotBound()->getMessage(), $this->refusal());
    }

    #[Test]
    public function registeringOpensNothing(): void
    {
        $opened = static fn(): never => throw new DomainException('The database is away.');
        $provider = new IdempotencyServiceProvider(scope: $opened, store: $opened, transaction: $opened);

        $provider->register($this->container);
        $provider->boot();

        self::assertTrue($this->container->has(IdempotencyStore::class));
        $this->expectExceptionObject(new DomainException('The database is away.'));
        $this->container->get(IdempotencyMiddleware::class);
    }

    // ── Helpers ──────────────────────────────────────────────────────────

    private static function shop(): string
    {
        return 'sertao';
    }

    private static function memory(): InMemoryStore
    {
        return new InMemoryStore();
    }

    private static function inDatabase(BindableContainer $services): PdoStore
    {
        return new PdoStore(self::databaseOf($services));
    }

    /** The keys in the database of the container, and an owner of its transaction that knows nothing of them. */
    private function registerInDatabase(): void
    {
        new IdempotencyServiceProvider(scope: self::shop(...), store: self::inDatabase(...), transaction: static fn(BindableContainer $services): Closure => static function (Closure $work) use ($services): mixed {
            $database = self::databaseOf($services);
            $database->beginTransaction();

            try {
                $response = $work();
                $database->commit();

                return $response;
            } catch (Throwable $failure) {
                $database->rollBack();

                throw $failure;
            }
        })->register($this->container);
    }

    private static function databaseOf(BindableContainer $services): PDO
    {
        $database = $services->get(PDO::class);
        self::assertInstanceOf(PDO::class, $database);

        return $database;
    }

    private function database(): PDO
    {
        $database = new PDO('sqlite::memory:');
        $database->exec(PdoStore::createTable('sqlite'));
        $database->exec('CREATE TABLE orders (copies INTEGER NOT NULL)');

        return $database;
    }

    private static function rows(PDO $database, string $table): int
    {
        $answer = $database->query("SELECT COUNT(*) FROM {$table}");
        self::assertInstanceOf(PDOStatement::class, $answer);

        return (int) $answer->fetchColumn();
    }

    private function refusal(): string
    {
        try {
            $this->middleware();
        } catch (Throwable $refused) {
            return $refused->getMessage();
        }

        return 'The container gave the middleware.';
    }

    private function middleware(): IdempotencyMiddleware
    {
        $middleware = $this->container->get(IdempotencyMiddleware::class);
        self::assertInstanceOf(IdempotencyMiddleware::class, $middleware);

        return $middleware;
    }

    private function handler(): CountingHandler
    {
        return new CountingHandler(fn(ServerRequestInterface $request, int $call): ResponseInterface => $this->http->createResponse()->withBody($this->http->createStream('order ' . $call)));
    }

    private function post(string $body): ServerRequestInterface
    {
        return $this->request('POST', $body, self::KEY);
    }

    private function request(string $method, string $body, string $key): ServerRequestInterface
    {
        return $this->http->createServerRequest($method, '/orders')->withHeader('Idempotency-Key', '"' . $key . '"')->withBody($this->http->createStream($body));
    }
}
