<?php

declare(strict_types=1);

namespace KaririCode\Idempotency\Provider;

use Closure;
use KaririCode\Contract\DI\BindableContainer;
use KaririCode\Contract\DI\ServiceProvider;
use KaririCode\Idempotency\Contract\IdempotencyStore;
use KaririCode\Idempotency\Core\Idempotency;
use KaririCode\Idempotency\Exception\IdempotencyException;
use KaririCode\Idempotency\Exception\InvalidSettingException;
use KaririCode\Idempotency\Integration\Http\IdempotencyMiddleware;
use KaririCode\Idempotency\ValueObject\KeyFormat;
use Override;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamFactoryInterface;

// ── Provider: IdempotencyServiceProvider ─────────────────────────────
// The keys of an application, and who commits them, said once.
// ─────────────────────────────────────────────────────────────────────

/**
 * Gives a container of kariricode/contract the IdempotencyMiddleware that a
 * route names, the Idempotency that a command or a consumer asks for, and the
 * store under both. The application says three things: whose keys they are,
 * where they are kept, and, for a store in the database of the effect, who
 * owns the transaction.
 *
 * There is one owner, and the store uses its connection. With kariricode/orm
 * the session is the owner: the store takes the PDO of its Connection, and
 * the transaction is Session::transactional(). PDO has one transaction for
 * each connection, so the ORM cannot write inside the one of PdoStore, and a
 * key on another connection is refused with 5521.
 *
 * A store in a transaction is built again for each piece of work, with the
 * connection that is open then. Any other one is built once, because it may
 * hold the keys itself, as InMemoryStore does.
 *
 * Preconditions: the closures get the container. The container has the PSR-17
 * factories of responses and of streams when the middleware is first asked for.
 *
 * Thread-safety: immutable; register() runs once, while the application boots.
 *
 * Side effects: register() binds the services and resolves none of them, so a
 * database that is away stops only the requests that need it.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Contract\DI\BindableContainer;
 * use KaririCode\Http\Core\Factory\HttpFactory;
 * use KaririCode\Idempotency\Core\Store\InMemoryStore;
 * use KaririCode\Idempotency\Integration\Http\IdempotencyMiddleware;
 * use KaririCode\Idempotency\Provider\IdempotencyServiceProvider;
 * use Psr\Http\Message\ResponseFactoryInterface;
 * use Psr\Http\Message\ServerRequestInterface;
 * use Psr\Http\Message\StreamFactoryInterface;
 *
 * $container = new class implements BindableContainer {
 *     private array $factories = [];
 *     private array $services = [];
 *     public function get(string $id): mixed
 *     {
 *         return $this->services[$id] ?? ($this->factories[$id])();
 *     }
 *     public function has(string $id): bool
 *     {
 *         return isset($this->factories[$id]) || isset($this->services[$id]);
 *     }
 *     public function bind(
 *         string $abstract,
 *         callable|string|null $concrete,
 *         bool $singleton = false,
 *     ): void
 *     {
 *         $this->factories[$abstract] = $concrete;
 *     }
 *     public function instance(string $abstract, mixed $value): void
 *     {
 *         $this->services[$abstract] = $value;
 *     }
 * };
 * $container->instance(ResponseFactoryInterface::class, new HttpFactory());
 * $container->instance(StreamFactoryInterface::class, new HttpFactory());
 *
 * (new IdempotencyServiceProvider(
 *     scope: static fn (ServerRequestInterface $request): string => 'customer-7',
 *     store: static fn (): InMemoryStore => new InMemoryStore(),
 * ))->register($container);
 *
 * assert($container->get(IdempotencyMiddleware::class) instanceof IdempotencyMiddleware);
 * ```
 *
 * References: ADR-006, ADR-007; kariricode/contract DI\ServiceProvider; PSR-17.
 *
 * @api
 */
final readonly class IdempotencyServiceProvider implements ServiceProvider
{
    /**
     * @param Closure(ServerRequestInterface, BindableContainer): string                        $scope       the space of the keys, such as the authenticated principal
     * @param Closure(BindableContainer): IdempotencyStore                                      $store       where the keys are kept
     * @param (Closure(BindableContainer): (Closure(Closure(): ResponseInterface): mixed))|null $transaction what runs a request in the transaction of its key, for a store that is in one
     * @param list<string>                                                                      $methods     the methods the middleware guards
     * @param (Closure(ServerRequestInterface, string): string)|null                            $fingerprint the fingerprint of a request and its body
     */
    public function __construct(
        private Closure $scope,
        private Closure $store,
        private ?Closure $transaction = null,
        private KeyFormat $format = new KeyFormat(),
        private array $methods = ['POST', 'PATCH'],
        private bool $required = true,
        private ?string $documentation = null,
        private ?Closure $fingerprint = null,
        private int $ttlSeconds = 86_400,
        private int $lockSeconds = 60,
    ) {}

    #[Override]
    public function register(BindableContainer $container): void
    {
        $once = $this->transaction === null;

        $container->bind(abstract: IdempotencyStore::class, concrete: fn(): IdempotencyStore => ($this->store)($container), singleton: $once);
        $container->bind(abstract: Idempotency::class, concrete: fn(): Idempotency => new Idempotency(
            store: self::service($container, IdempotencyStore::class),
            ttlSeconds: $this->ttlSeconds,
            lockSeconds: $this->lockSeconds,
        ), singleton: $once);
        $container->bind(abstract: IdempotencyMiddleware::class, concrete: fn(): IdempotencyMiddleware => new IdempotencyMiddleware(
            idempotency: self::service($container, Idempotency::class),
            scope: fn(ServerRequestInterface $request): string => ($this->scope)($request, $container),
            responses: self::service($container, ResponseFactoryInterface::class),
            streams: self::service($container, StreamFactoryInterface::class),
            format: $this->format,
            methods: $this->methods,
            required: $this->required,
            documentation: $this->documentation,
            fingerprint: $this->fingerprint,
            transaction: $this->transaction === null ? null : ($this->transaction)($container),
        ), singleton: $once);
    }

    #[Override]
    public function boot(): void {}

    /**
     * @template T of object
     *
     * @param class-string<T> $type
     *
     * @return T
     *
     * @throws IdempotencyException 5570 when the container has nothing of that type under its name
     */
    private static function service(BindableContainer $container, string $type): object
    {
        /** @var mixed $service Psalm reports MixedAssignment for any mixed value, even one narrowed next (E-077) */
        $service = $container->has($type) ? $container->get($type) : null;

        return $service instanceof $type ? $service : throw InvalidSettingException::serviceNotBound();
    }
}
