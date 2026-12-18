<?php

declare(strict_types=1);

namespace KaririCode\Idempotency\Tests\Support;

use Closure;
use Override;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * A handler that counts the requests it runs and answers with what the
 * test gives it, so a test sees whether a request ran or was replayed.
 */
final class CountingHandler implements RequestHandlerInterface
{
    public int $calls = 0;

    /** @var list<string> the bodies of the requests it ran */
    public array $bodies = [];

    /** @param Closure(ServerRequestInterface, int): ResponseInterface $answer */
    public function __construct(private readonly Closure $answer) {}

    #[Override]
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        ++$this->calls;
        $this->bodies[] = (string) $request->getBody();

        return ($this->answer)($request, $this->calls);
    }
}
