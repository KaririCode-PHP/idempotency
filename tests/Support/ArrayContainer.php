<?php

declare(strict_types=1);

namespace KaririCode\Idempotency\Tests\Support;

use KaririCode\Contract\DI\BindableContainer;
use OutOfBoundsException;
use Override;

/**
 * The smallest container of kariricode/contract: a factory runs each time its
 * service is asked for, or once when it was bound as a singleton.
 */
final class ArrayContainer implements BindableContainer
{
    /** @var array<string, array{callable|string|null, bool}> */
    private array $bindings = [];

    /** @var array<string, mixed> */
    private array $services = [];

    #[Override]
    public function get(string $id): mixed
    {
        if (array_key_exists($id, $this->services)) {
            return $this->services[$id];
        }

        [$factory, $singleton] = $this->bindings[$id] ?? throw new OutOfBoundsException("Nothing is bound to {$id}.");
        $service = is_callable($factory) ? $factory($this) : $factory;

        if ($singleton) {
            $this->services[$id] = $service;
        }

        return $service;
    }

    #[Override]
    public function has(string $id): bool
    {
        return isset($this->bindings[$id]) || array_key_exists($id, $this->services);
    }

    #[Override]
    public function bind(string $abstract, callable|string|null $concrete, bool $singleton = false): void
    {
        $this->bindings[$abstract] = [$concrete, $singleton];
    }

    #[Override]
    public function instance(string $abstract, mixed $value): void
    {
        $this->services[$abstract] = $value;
    }
}
