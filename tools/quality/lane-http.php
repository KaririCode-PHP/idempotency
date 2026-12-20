<?php

declare(strict_types=1);

/*
 * The workload of the lane idempotency-http, for kcode perf:cachegrind
 * (Specification 4.8.1 §13.4, E-078; ADR-005): an API whose POST requests
 * carry an Idempotency-Key. Devkit passes the number of passes in $argv[1]
 * and counts the instructions of one steady pass. A pass serves 100 requests
 * through IdempotencyMiddleware over an InMemoryStore: 50 with a new key,
 * which run the handler and keep a 201 with a JSON body of about 200 bytes,
 * and 50 that repeat one of them and get it replayed. Each request parses
 * the field, checks the key, fingerprints a body of about 120 bytes and
 * claims the key. A run whose totals differ from the expected ones fails.
 */

namespace KaririCode\Idempotency\Tools\Quality;

use KaririCode\Http\Core\Factory\HttpFactory;
use KaririCode\Idempotency\Core\Idempotency;
use KaririCode\Idempotency\Core\Store\InMemoryStore;
use KaririCode\Idempotency\Integration\Http\IdempotencyMiddleware;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

// The cycle collector runs when its root buffer fills, at sizes unrelated to
// the requests, and would move a count from one run to the next (§13.4).
gc_disable();

const LANE_REQUESTS = 100;

$factory = new HttpFactory();
$handler = new class ($factory) implements RequestHandlerInterface {
    public int $calls = 0;

    public function __construct(private readonly HttpFactory $factory) {}

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        ++$this->calls;
        $order = json_decode((string) $request->getBody(), true, 8, JSON_THROW_ON_ERROR);

        return $this->factory->createResponse(201)
            ->withHeader('Content-Type', 'application/json')
            ->withHeader('Location', '/orders/' . $this->calls)
            ->withBody($this->factory->createStream(json_encode(['id' => $this->calls, 'status' => 'placed', 'order' => $order], JSON_THROW_ON_ERROR)));
    }
};

$passes = (int) ($argv[1] ?? 1);
$totals = ['created' => 0, 'replayed' => 0, 'bytes' => 0];

for ($pass = 0; $pass < $passes; ++$pass) {
    // A new store each pass, so every pass claims and replays the same keys.
    $middleware = new IdempotencyMiddleware(
        idempotency: new Idempotency(new InMemoryStore()),
        scope: static fn(ServerRequestInterface $request): string => 'client-7',
        responses: $factory,
        streams: $factory,
        documentation: 'https://developer.example.com/idempotency',
    );

    for ($request = 0; $request < LANE_REQUESTS; ++$request) {
        $order = $request % 50;
        $body = json_encode(['customer' => 'customers/' . ($order % 7), 'lines' => [['sku' => 'SKU-' . $order, 'quantity' => 1 + $order % 3]], 'total' => 120.5 + $order], JSON_THROW_ON_ERROR);
        $post = $factory->createServerRequest('POST', 'https://api.example.com/orders')
            ->withHeader('Content-Type', 'application/json')
            ->withHeader('Idempotency-Key', sprintf('"8e03978e-40d5-43e8-bc93-%012d"', $order))
            ->withBody($factory->createStream($body));
        $response = $middleware->process($post, $handler);

        if ($response->getStatusCode() === 201) {
            ++$totals[$request < 50 ? 'created' : 'replayed'];
        }

        $totals['bytes'] += strlen((string) $response->getBody());
    }
}

$expected = ['created' => 50, 'replayed' => 50];

foreach ($expected as $total => $count) {
    if ($totals[$total] !== $count * $passes || $handler->calls !== 50 * $passes) {
        fwrite(STDERR, sprintf("idempotency-http: %s over %d passes: %s\n", json_encode($totals), $passes, $total));
        exit(1);
    }
}
