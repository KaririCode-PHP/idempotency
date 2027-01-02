# KaririCode Idempotency

[![CI](https://github.com/KaririCode-PHP/idempotency/actions/workflows/ci.yml/badge.svg)](https://github.com/KaririCode-PHP/idempotency/actions/workflows/ci.yml)
[![Packagist](https://img.shields.io/packagist/v/kariricode/idempotency)](https://packagist.org/packages/kariricode/idempotency)
[![PHP](https://img.shields.io/badge/PHP-%5E8.4-777BB4)](composer.json)
[![License](https://img.shields.io/badge/license-MIT-green)](LICENSE)
[![ARFA](https://img.shields.io/badge/ARFA-1.3%20level%201-blue)](#conformance)
[![ASVS](https://img.shields.io/badge/ASVS-5.0%20level%201-blue)](SECURITY.md)
[![Spec](https://img.shields.io/badge/Spec-4.11.0-blue)](https://github.com/KaririCode-PHP/specification/releases/tag/v4.11.0)

Idempotency-Key for HTTP APIs: a repeated POST or PATCH runs once, and the retry gets the first response back.

A client that loses the connection cannot tell whether its request got through,
so it sends it again, and the shop creates two orders. With this library the
client sends a key with the request: the first request runs, and a repeated one
receives the same response without running. Use it for endpoints that create
orders, payments or bookings, for a queue consumer that may receive a message
twice, or for a command that must not repeat its effect after a crash.

It works with any PSR-15 application on PHP 8.4, without a framework, and the
core needs no HTTP. One process needs no service; several workers share the keys
through Redis or through the SQL database that the request changes.

## Contents

- [Overview](#overview)
- [Features](#features)
- [Requirements](#requirements)
- [Installation](#installation)
- [Usage](#usage)
- [Keys, scopes and fingerprints](#keys-scopes-and-fingerprints)
- [What is kept](#what-is-kept)
- [Stores](#stores)
- [Without HTTP](#without-http)
- [Limits](#limits)
- [Architecture](#architecture)
- [Ecosystem](#ecosystem)
- [Errors](#errors)
- [Conformance](#conformance)
- [Compatibility](#compatibility)
- [Development](#development)
- [Documentation](#documentation)
- [Security](#security)
- [Contributing](#contributing)
- [Changelog](#changelog)
- [License](#license)

## Overview

Each key is claimed before the work and completed with the result after it. The
claim is atomic, so two requests with the same key never both start while the
first holds it. A repeated request is answered with the kept result, with "still
running" or with "this key belongs to another request". Over HTTP a middleware
does all of this, with the answers of the IETF draft
`draft-ietf-httpapi-idempotency-key-header-09`; elsewhere you call `begin()` and
`complete()`.

| You want to | Use | See |
|---|---|---|
| make `POST /orders` safe to retry | `IdempotencyMiddleware` | [Usage](#usage) |
| share the keys among workers and servers | `RedisStore` | [Stores](#stores) |
| commit the key together with the order, or neither | `PdoStore` | [Stores](#stores) |
| settle a payment whose process died half-way | `PdoStore` and `recover()` | [A request that was cut off](#a-request-that-was-cut-off) |
| process a redelivered queue message once | `Idempotency`, without HTTP | [Without HTTP](#without-http) |

**Which store?**

| Store | Keys are shared by | When the time of a key ends | Needs |
|---|---|---|---|
| `InMemoryStore` | one process | the same request runs again | nothing |
| `RedisStore` | every worker and node | the same request runs again | ext-redis and a Redis server |
| `PdoStore` | every process on that database | the result goes, the key stays: the request does not run again | ext-pdo with PostgreSQL, MySQL, MariaDB or SQLite |

**Boundaries.** The client creates the key and sends it again on a retry. The
application says whose key it is (the authenticated client or the tenant), and
keeps the work of a handler transactional, because a failed request runs again.
An effect outside the database, such as a card payment, cannot commit with the
key: the library tells you that it was cut off, and you ask the provider what
happened. To limit how often a client may call, use
[`kariricode/rate-limiter`](https://github.com/KaririCode-PHP/rate-limiter).

## Features

- **HTTP middleware.** PSR-15, for POST and PATCH or the methods you list, with
  any PSR-7 and PSR-17 implementation. The key can be required or optional.
  [Usage](#usage)
- **Standard answers.** 400 for a missing or malformed key, 409 while the first
  request runs, 422 for a key used with another request, as RFC 9457 problem
  details that link to your documentation page.
  [ADR-003](docs/adr/ADR-003-the-http-edge.md)
- **Response replay.** Status, fields and body are kept and sent again. A 5xx or
  an answer such as 429 is not kept, so the retry runs.
  [What is kept](#what-is-kept)
- **Request matching.** A fingerprint of the method, path, query, content type
  and body finds a key reused for another request; your own closure can replace
  it. [Keys, scopes and fingerprints](#keys-scopes-and-fingerprints)
- **Key format and scope.** 16 to 255 characters by default, other lengths, or a
  UUID only. Keys of two clients never meet, and the store sees only a SHA-256 of
  the scope and the key.
  [Keys, scopes and fingerprints](#keys-scopes-and-fingerprints)
- **Three stores.** Memory, Redis or SQL through PDO, as the table above
  compares; another one implements `IdempotencyStore`. [Stores](#stores)
- **Commit with the effect.** In `PdoStore` the key, the change and the result
  commit in one transaction, also through the middleware.
  [ADR-006](docs/adr/ADR-006-a-store-in-the-transaction-of-the-effect.md)
- **Recovery.** Another process finds a request that was cut off, and completes
  or abandons it. `PdoStore` only.
  [A request that was cut off](#a-request-that-was-cut-off)
- **Any transport.** The same core serves queue consumers and commands, with a
  result you serialize as a string. [Without HTTP](#without-http)
- **Service provider.** One file of the application says whose keys they are,
  where they are kept and who commits them; a route names the middleware.
  [In a container](#in-a-container)
- **Times you choose.** How long a result is kept, up to 30 days, and how long a
  running request holds its key, up to one day.
  [Keys, scopes and fingerprints](#keys-scopes-and-fingerprints)
- **Store failures stop the request.** When the store cannot claim the key, the
  request fails with an exception instead of running without protection.
  [Errors](#errors), and [Limits](#limits) for a failure after the request ran

## Requirements

PHP ^8.4, `kariricode/contract` ^3.0, `kariricode/exception` ^3.0, and the interfaces
of PSR-7, PSR-15, PSR-17 and PSR-20. For `RedisStore`: ext-redis 6.0 or later and Redis 5.0 or
later. For `PdoStore`: ext-pdo with the driver of PostgreSQL, MySQL, MariaDB or
SQLite 3.24 or later. The core and middleware depend only on their contracts, not an HTTP
implementation. The runnable example and tests use
[KaririCode HTTP](https://github.com/KaririCode-PHP/http) as the PSR-17 implementation.

## Installation

```bash
composer require kariricode/idempotency
```

## Usage

Install KaririCode HTTP alongside Idempotency to run this example in a new
project:

```bash
composer require kariricode/idempotency kariricode/http:^6.1
```

Save the PHP below as `orders.php` and run `php orders.php`. The middleware
guards POST and PATCH. The same request and key replay the first response;
the same key with a different request returns 422. The in-memory store and
fixed client scope are for this single-process exercise.

```php
<?php

use KaririCode\Http\Core\Factory\HttpFactory;
use KaririCode\Idempotency\Core\Idempotency;
use KaririCode\Idempotency\Core\Store\InMemoryStore;
use KaririCode\Idempotency\Integration\Http\IdempotencyMiddleware;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

if (!class_exists(HttpFactory::class)) {
    require_once __DIR__ . '/vendor/autoload.php';
}

$psr17 = new HttpFactory();
$middleware = new IdempotencyMiddleware(
    idempotency: new Idempotency(new InMemoryStore()),
    scope: static fn(ServerRequestInterface $request): string => 'demo-client',
    responses: $psr17,
    streams: $psr17,
    documentation: 'https://developer.example.com/idempotency',
);

$createOrder = new class ($psr17) implements RequestHandlerInterface {
    public int $orders = 0;

    public function __construct(private readonly ResponseFactoryInterface $psr17) {}

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        ++$this->orders;

        return $this->psr17->createResponse(201)->withHeader('Location', '/orders/' . $this->orders);
    }
};

$key = bin2hex(random_bytes(16));   // one key for each operation: the client keeps it and sends it again on a retry

$post = static fn(string $body): ServerRequestInterface => $psr17->createServerRequest('POST', 'https://example.test/orders')
    ->withHeader('Idempotency-Key', '"' . $key . '"')
    ->withBody($psr17->createStream($body));

$first = $middleware->process($post('{"total":120.5}'), $createOrder);
$retry = $middleware->process($post('{"total":120.5}'), $createOrder);   // replayed, the handler does not run
$other = $middleware->process($post('{"total":99}'), $createOrder);      // the same key, another request

assert($first->getHeaderLine('Location') === '/orders/1' && $retry->getHeaderLine('Location') === '/orders/1');
assert($other->getStatusCode() === 422 && $createOrder->orders === 1);

echo $first->getHeaderLine('Location'), ' ', $retry->getHeaderLine('Location'), ' ', $other->getStatusCode(), ' ', $createOrder->orders, "\n";
```

It prints `/orders/1 /orders/1 422 1`: two answers with the same location, one
refusal and one order.

In an application, resolve the scope from the authenticated principal or
tenant set by trusted middleware, not a client-supplied header. Use a shared
atomic store when requests may reach different workers or application nodes.

The 422 is a problem detail with a Link to the documentation:

```http
HTTP/1.1 422 Unprocessable Content
Content-Type: application/problem+json
Content-Language: en
Link: <https://developer.example.com/idempotency>; rel="describedby"

{"type":"about:blank","title":"Unprocessable Content","status":422,"detail":"Idempotency-Key is already used by another request: send this one with a new key."}
```

| The request | The answer |
|---|---|
| a method the middleware does not guard | runs as it is |
| no `Idempotency-Key` | 400, or runs as it is with `required: false` |
| a field that is no String, or a key out of the format | 400 |
| a new key | runs; its response is kept, unless it asks the client to try again |
| a key whose request completed, the same fingerprint | the kept response, without running |
| a key whose request is still in flight | 409 |
| a key whose request ran and whose response `PdoStore` no longer keeps | 409 |
| a key whose request was cut off, and that `PdoStore` holds until it is settled | 409 |
| a key used with another fingerprint | 422 |

### In a container

`IdempotencyServiceProvider` binds the middleware, `Idempotency` and the store in
any container of `kariricode/contract`, such as that of an application on
`kariricode/framework`. With `kariricode/orm` 8.4 the keys are rows beside the
orders, and the session commits both:

```php
// illustrative: the container of an application with the providers of the ORM and of its tenants
use KaririCode\Contract\DI\BindableContainer;
use KaririCode\Idempotency\Core\Store\PdoStore;
use KaririCode\Idempotency\Provider\IdempotencyServiceProvider;
use KaririCode\ORM\Core\Connection\Connection;
use KaririCode\ORM\Session;
use KaririCode\Tenancy\Core\Registry\TenantRegistry;
use Psr\Http\Message\ServerRequestInterface;

new IdempotencyServiceProvider(
    scope: static fn(ServerRequestInterface $request, BindableContainer $services): string => $services->get(TenantRegistry::class)->current()->id->value,
    store: static fn(BindableContainer $services): PdoStore => new PdoStore($services->get(Connection::class)->nativeConnection()),
    transaction: static fn(BindableContainer $services): Closure => $services->get(Session::class)->transactional(...),
);
```

Then the route names `IdempotencyMiddleware::class` among its middleware, and the
handler does not know that there are keys. The container needs the PSR-17
factories of responses and streams under their interfaces.

**One owner, one connection.** The transaction belongs to who writes the effect.
With the ORM that is its session, on every database: PDO has one transaction for
each connection, so a flush fails inside the one of `PdoStore`. A key on another
connection is refused. A store with a transaction of its own, beside a handler
that writes through another connection, is refused by nobody, and the order can
stay without its key ([ADR-007](docs/adr/ADR-007-a-service-provider-and-one-owner-of-the-transaction.md)).

## Keys, scopes and fingerprints

- **The key format** is what the API publishes and checks: `new
  KeyFormat()`, 16 to 255 characters of `A–Z a–z 0–9 - . _ ~`, takes UUIDs
  and random strings; `new KeyFormat(minLength: 32)` asks for longer ones;
  `KeyFormat::uuid()` takes a UUID and nothing else. Give it to the
  middleware as `format:`.
- **The scope** is a closure of the request, required: the authenticated
  principal or the tenant, so one client never gets a response kept for
  another. Run the middleware after authentication.
- **The fingerprint** is, by default, a SHA-256 of the method, the path, the
  query, the Content-Type and the body, so a key reused for another
  operation is 422 too. PHP parses a `multipart/form-data` POST itself and
  leaves its body empty: there the fields and the name, type and size of each
  file count in its place, without the boundary. A form that something before the
  middleware parsed into an object is refused. `fingerprint:` takes a closure
  of the request and its body to fingerprint only part of it, as the draft
  allows.
- **Methods**: `methods: ['POST', 'PATCH', 'DELETE']` guards more.
- **Times**: `new Idempotency($store, ttlSeconds: 86400, lockSeconds: 60)`;
  a completed key lives for its time to live, and a key in flight stays
  locked for its lock, the longest the operation takes.

## What is kept

A response below 500 is kept and replayed with its status, reason phrase,
fields and body, byte for byte, but `408`, `409`, `425` and `429`, which ask
the client to try again. A 5xx response, and an exception of the handler,
release the key, so the retry runs the request again: the work of the
handler must be transactional. A replay leaves out `Set-Cookie`, `Date` and
the hop-by-hop fields of RFC 9110 §7.6.1.

## Stores

`InMemoryStore` keeps the keys of one process: for tests and a
long-running server with one worker. Every other deployment needs a store
that its workers and nodes share, `RedisStore`:

```php
// illustrative: needs a Redis server
use KaririCode\Idempotency\Core\Idempotency;
use KaririCode\Idempotency\Core\Store\RedisStore;

$redis = new \Redis();
$redis->connect('127.0.0.1', 6379);

$idempotency = new Idempotency(new RedisStore($redis, prefix: 'shop:idempotency:'), ttlSeconds: 86400, lockSeconds: 30);
```

Each step is one Lua script over one key. The store takes a `\Redis` connection,
not `\RedisCluster`, and the connection must not use `OPT_SERIALIZER`.

Both give a key back when its time ends, and then the same request runs again.
When it must not, the key belongs in the database that the request changes.
`PdoStore` claims it in the transaction of the effect:

```php
use KaririCode\Idempotency\Core\Idempotency;
use KaririCode\Idempotency\Core\Store\PdoStore;
use KaririCode\Idempotency\Enum\Outcome;
use KaririCode\Idempotency\ValueObject\IdempotencyKey;

$pdo = new PDO('sqlite::memory:');
$pdo->exec(PdoStore::createTable('sqlite'));                  // once, in a migration
$pdo->exec('CREATE TABLE books (title VARCHAR(200))');

$store = new PdoStore($pdo);
$idempotency = new Idempotency($store, ttlSeconds: 86400);
$add = static fn(string $title): string => $store->transactional(static function () use ($pdo, $idempotency, $title): string {
    $claim = $idempotency->begin(new IdempotencyKey('8e03978e-40d5-43e8'), hash('sha256', $title), scope: 'tenant a');

    if ($claim->outcome === Outcome::Acquired) {
        $pdo->prepare('INSERT INTO books (title) VALUES (?)')->execute([$title]);
        $idempotency->complete($claim, 'book 1');
    }

    return $claim->outcome->name;                             // the key, the book and the result commit, or none of them
});

assert($add('Iracema') === 'Acquired');
assert($add('Iracema') === 'Replayed');                       // the result, and one book
assert($add('Senhora') === 'Mismatched');
```

The effect must use the connection of the store. An application with kariricode/orm
gives the store the `PDO` of the ORM, and the transaction is the one of its session
([In a container](#in-a-container)). After the time to live the
result is gone and the answer is `Expired`: the request ran, and does not run
again. `eraseExpiredResults()` erases the results whose time ended.

A database can end the transaction under the work: MySQL and MariaDB roll all of
it back on a deadlock. A work that takes that for a passing failure and goes on
does not run twice. There what it still writes is rolled back too. PostgreSQL
refuses it, and SQLite lets no other connection take the key before the work
returns; on both the key stays, `Interrupted`. Persistent connections, a pooler
and the WAL mode of SQLite have
[limits](docs/spec/SPEC-001-idempotency.md#6-known-limits). This is what
`transactional()` of the store does. The session of kariricode/orm 8.3 and later
does it in its own way: it sends nothing more in such a transaction, and its commit
fails.

Over `PdoStore` the middleware needs the same transaction, and is not built
without it. A handler that writes and then answers 409 has its write rolled back
with the key, and the client gets the 409:

```php
// illustrative: $store, $idempotency and $psr17 as above
$middleware = new IdempotencyMiddleware(
    idempotency: $idempotency,
    scope: static fn(ServerRequestInterface $request): string => (string) $request->getAttribute('principal'),
    responses: $psr17,
    streams: $psr17,
    transaction: $store->transactional(...),                  // or the one of the ORM session, when the handler writes through the ORM
);
```

### A request that was cut off

An effect outside the database, such as a payment, cannot be in the
transaction. The application commits the claim first, and a crash can leave it
without a result. After its lock the answer is `Interrupted`, and no time
frees the key. Any process, after any restart, finds it again with the key and
the request alone, and settles it once the application knows what happened:

```php
use KaririCode\Idempotency\Core\Idempotency;
use KaririCode\Idempotency\Core\Store\PdoStore;
use KaririCode\Idempotency\Enum\Outcome;
use KaririCode\Idempotency\ValueObject\IdempotencyKey;

$pdo = new PDO('sqlite::memory:');
$pdo->exec(PdoStore::createTable('sqlite'));
$key = new IdempotencyKey('8e03978e-40d5-43e8');
$request = hash('sha256', 'pay invoice 7');

// The first process commits its claim, asks for the payment, and dies.
$first = new PdoStore($pdo);
$first->transactional(static fn() => new Idempotency($first, lockSeconds: 1)->begin($key, $request, scope: 'tenant a'));
sleep(1);

// Another one finds it, asks the provider what happened, and settles it.
$recovered = new Idempotency(new PdoStore($pdo))->recover($key, $request, scope: 'tenant a');
assert($recovered?->outcome === Outcome::Interrupted);
$paid = 'payment 41';                                         // what the provider says about invoice 7
assert(new Idempotency(new PdoStore($pdo))->complete($recovered, $paid));
```

`abandon()` instead lets the request run again: only with proof that it did not
run and will not, from the system that has the effect. The end of its lock is no
such proof. The claim that `begin()` gives a repeated request settles nothing
([ADR-006](docs/adr/ADR-006-a-store-in-the-transaction-of-the-effect.md)).

Another store implements
`Contract\IdempotencyStore`, with three atomic steps: `claim()`,
`complete()` and `release()`. Keep the parameter names of the interface: the
library calls these methods with named arguments, and a renamed parameter fails
when the method is called.

## Without HTTP

`Idempotency` does not know HTTP: a queue consumer claims the message id,
and a redelivered message gets the result of the first.

```php
use KaririCode\Idempotency\Core\Idempotency;
use KaririCode\Idempotency\Core\Store\InMemoryStore;
use KaririCode\Idempotency\Enum\Outcome;
use KaririCode\Idempotency\ValueObject\IdempotencyKey;
use KaririCode\Idempotency\ValueObject\KeyFormat;

$idempotency = new Idempotency(new InMemoryStore());
$consume = static function (string $id, string $body) use ($idempotency): string {
    $claim = $idempotency->begin(new IdempotencyKey($id, KeyFormat::uuid()), hash('sha256', $body), scope: 'invoices');

    if ($claim->outcome === Outcome::Acquired) {
        $invoice = 'invoice for ' . $body;
        $idempotency->complete($claim, $invoice);

        return $invoice;
    }

    return $claim->payload ?? 'still running';
};

echo $consume('0b2e9a4c-6f5e-4a8f-9d61-2c1f0e7b3a55', 'order 7'), "\n";   // invoice for order 7
echo $consume('0b2e9a4c-6f5e-4a8f-9d61-2c1f0e7b3a55', 'order 7'), "\n";   // invoice for order 7, from the first run
```

## Limits

- Over `RedisStore` and `InMemoryStore`, a request that runs longer than the lock
  of its key can run twice, when a retry claims the key after the lock ends, and
  so can one repeated after the time to live. `PdoStore` does neither
  ([ADR-002](docs/adr/ADR-002-atomic-claims-tokens-and-stores.md),
  [ADR-006](docs/adr/ADR-006-a-store-in-the-transaction-of-the-effect.md)).
- Over `RedisStore` and `InMemoryStore`, a request that ran but whose result could
  not be kept, because the process died or the store failed before `complete()`,
  runs again when it is repeated after the lock. For a payment, use `PdoStore` and
  commit the claim before the call
  ([ADR-006](docs/adr/ADR-006-a-store-in-the-transaction-of-the-effect.md)).
- The default fingerprint does not read the files of a `multipart/form-data`
  request that PHP parsed: another file with the same name, type and size looks
  like the same request. Where that matters, give a `fingerprint:` closure that
  hashes them. When the body still holds the form, as for a PATCH, a retry with a
  new boundary is another request, 422
  ([SPEC-001 §5](docs/spec/SPEC-001-idempotency.md#5-the-http-edge)).
- `RedisStore` knows only what Redis still holds: a key that Redis evicts, or loses
  in a restart or a failover, lets the same request run again. Where that must not
  happen, use `PdoStore`
  ([ADR-006](docs/adr/ADR-006-a-store-in-the-transaction-of-the-effect.md)).
- An effect outside the database is not covered by the transaction of
  `PdoStore`: after a crash the application settles the key
  ([ADR-006](docs/adr/ADR-006-a-store-in-the-transaction-of-the-effect.md)).
- The bodies of a guarded request and of its response are read whole, and a
  kept response stays in the store for the time to live of its key
  ([ADR-003](docs/adr/ADR-003-the-http-edge.md)). `PdoStore` stops sending it
  then, but the row holds it until `eraseExpiredResults()` runs: schedule it.
- The memory store does not share its keys between processes
  ([ADR-002](docs/adr/ADR-002-atomic-claims-tokens-and-stores.md)).
- The answers use the problem type `about:blank`; the page given as
  `documentation` explains them
  ([ADR-003](docs/adr/ADR-003-the-http-edge.md)).

[SPEC-001 §6](docs/spec/SPEC-001-idempotency.md#6-known-limits) lists them
with their reasons.

## Architecture

| Path | Files | Role |
|---|---|---|
| `src/Core` | 2 | `Idempotency`, and the `SystemClock` of the stores (`@internal`) |
| `src/Core/Store` | 5 | `InMemoryStore`, `RedisStore`, `PdoStore`, and the `EntryCodec` they read entries with and the `GuardedTransaction` of a work (`@internal`) |
| `src/Contract` | 2 | `IdempotencyStore`, the port of the keys, and `TransactionalStore`, of those whose keys commit with the effect |
| `src/ValueObject` | 4 | `KeyFormat`, `IdempotencyKey`, `Entry`, `Claim` |
| `src/Enum` | 1 | `Outcome` |
| `src/Integration/Http` | 3 | `IdempotencyMiddleware`, and the `KeyField` parser and `ResponseRecord` codec (`@internal`) |
| `src/Provider` | 1 | `IdempotencyServiceProvider` |
| `src/Exception` | 8 | `IdempotencyCode`, `IdempotencyException` and six final exceptions, one per code |
| `tests` | — | Unit, Integration (the stores against Redis and the databases), Conformance, Support |

Details: [docs/README.md](docs/README.md). Working on the package:
[CONTRIBUTING.md](CONTRIBUTING.md). Security policy:
[SECURITY.md](SECURITY.md).

## Ecosystem

```text
client ── Idempotency-Key: "…" ──▶ IdempotencyMiddleware (PSR-15) ──▶ handler
                                        │  KeyField · KeyFormat · fingerprint · scope
                                        ▼
                                   Idempotency ── claim / complete / release ──▶ IdempotencyStore
                                                                                  ├─ RedisStore (Lua, every node)
                                                                                  ├─ InMemoryStore (one process)
                                                                                  └─ PdoStore (the transaction of the effect)
kariricode/exception ^3.0   family bases · IDEM 5500–5599
kariricode/contract ^3.0    DI\BindableContainer · DI\ServiceProvider
```

In the kariricode/framework pipeline the middleware goes after
authentication, so the scope can read the principal: in the Application
slot, or on the routes that create or change resources. kariricode/http's
ProblemDetails answers the failures of the store; kariricode/rest-api
writes the responses that are kept and replayed.

## Errors

Codes come from block 5500–5599, which CODE-BLOCKS.md of
`kariricode/exception` registers for kariricode/idempotency under the prefix
IDEM. `$e->errorCode` is the `IdempotencyCode` case and `getCode()` its
integer; messages start with `[IDEM_55xx]`, name the rule, and never repeat a
value they were given. Every exception implements `IdempotencyException`
([ADR-004](docs/adr/ADR-004-exceptions-and-the-idem-code-block.md)). The
middleware answers the client's mistakes itself, so over HTTP only the store
throws.

| Code | Class | Family | Named constructors |
|---|---|---|---|
| IDEM_5500 | `InvalidKeyException` | Protocol | `outOfFormat()`, `notAUuid()` |
| IDEM_5520 | `ClaimNotAcquiredException` | Configuration | `notAcquired()` |
| IDEM_5521 | `TransactionBoundaryException` | Configuration | `claimOutside()`, `releaseInside()`, `endedByTheWork()`, `keyLost()`, `responseNotKept()`, `notRun()` |
| IDEM_5540 | `StoreUnavailableException` | Runtime | `unreachable($previous)`, `statementFailed($previous)`, `keyVanished()`, `commandRejected()`, `malformedReply()` |
| IDEM_5541 | `CorruptRecordException` | Runtime | `notAnEntry()`, `notAResponse()` |
| IDEM_5570 | `InvalidSettingException` | Configuration | `ttlOutOfRange()`, `lockOutOfRange()`, `lengthsOutOfRange()`, `methodsNotTokens()`, `documentationNotAbsolute()`, `prefixOutOfRules()`, `tableOutOfRules()`, `driverNotSupported()`, `transactionMissing()`, `transactionWithoutStore()`, `formNotReadable()`, `storeNotRecoverable()`, `serviceNotBound()` |

```php
use KaririCode\Idempotency\Exception\IdempotencyCode;
use KaririCode\Idempotency\Exception\IdempotencyException;
use KaririCode\Idempotency\ValueObject\IdempotencyKey;

try {
    new IdempotencyKey('short');
} catch (IdempotencyException $e) {
    var_dump($e->errorCode === IdempotencyCode::InvalidKey);   // bool(true)
    echo $e->getMessage(), "\n";   // [IDEM_5500] An idempotency key has the length its format sets, in letters, digits, "-", ".", "_" and "~".
}
```

## Conformance

This revision declares KaririCode Specification 4.11.0, ARFA 1.3 level 1 and ASVS 5.0 level 1 (`composer.json`, `extra.kariricode`). Its quality record is [QD-V4110-COMPLIANCE](docs/quality/QD-V4110-COMPLIANCE.md).

| Standard | Declared in `composer.json` |
|---|---|
| KaririCode Specification | 4.11.0 |
| ARFA | 1.3, level 1 |
| OWASP ASVS | 5.0, level 1 |
| Error codes | IDEM 5500–5599 |

The editions it follows: draft-ietf-httpapi-idempotency-key-header-09,
RFC 9651, RFC 9457 and RFC 9110
([SPEC-001 §1](docs/spec/SPEC-001-idempotency.md#1-scope)). The ASVS 5.0
requirements the package touches, with the tests behind them:
[SECURITY.md](SECURITY.md#asvs-50-requirement-map).

## Compatibility

| | |
|---|---|
| PHP | 8.4, 8.5 |
| Redis | 5.0 and later, with ext-redis 6.0 and later |
| SQL, through PDO | PostgreSQL, MySQL and MariaDB, and SQLite 3.24 and later. CI runs PostgreSQL 16 and 17, MySQL 8.4, and MariaDB 10.11 and 11.8 |
| PSR | PSR-7 2.0, PSR-15 1.0, PSR-17 1.1, PSR-20 1.0 |

Releases follow Semantic Versioning: the `@api` types keep their signatures
within a major version; `@internal` ones may change. The table that
`PdoStore::createTable()` describes is covered too, with its columns and their
types, because applications create it in their own migrations. Message texts,
performance and the format of a value stored in Redis are not covered.

## Development

The tools come from [KaririCode Devkit](https://github.com/KaririCode-PHP/devkit)
(`kcode`). Install once the release that [ci.yml](.github/workflows/ci.yml) pins
by version and SHA-256, then:

```bash
composer install   # the runtime and KaririCode HTTP fixture, from composer.lock
kcode init         # the toolchain pinned in devkit.php, into .kcode/
composer check     # style, PHPStan max, Psalm 1, complexity, loop audit, the suites, mutation
```

The integration suite runs `RedisStore` against the Redis at `REDIS_HOST` and
`REDIS_PORT` (127.0.0.1:6379 by default), and `PdoStore` against SQLite and the
databases whose DSNs are in `IDEMPOTENCY_PGSQL` and `IDEMPOTENCY_MYSQL`, with
their users in `IDEMPOTENCY_PGSQL_USER` and `IDEMPOTENCY_MYSQL_USER`. The cases
of a server that is not there are skipped.

## Documentation

- [docs/README.md](docs/README.md): where each decision is written down.
- [SPEC-001](docs/spec/SPEC-001-idempotency.md): the normative behaviour.
- ADRs: [the draft and the core](docs/adr/ADR-001-the-draft-and-a-core-without-http.md),
  [claims and stores](docs/adr/ADR-002-atomic-claims-tokens-and-stores.md),
  [the HTTP edge](docs/adr/ADR-003-the-http-edge.md),
  [exceptions](docs/adr/ADR-004-exceptions-and-the-idem-code-block.md),
  [the instruction lane](docs/adr/ADR-005-instruction-lane.md),
  [the store in the transaction](docs/adr/ADR-006-a-store-in-the-transaction-of-the-effect.md).
- [QD-V480-COMPLIANCE](docs/quality/QD-V480-COMPLIANCE.md): the quality record.

## Security

Report a vulnerability as [SECURITY.md](SECURITY.md) describes; it also
holds the threat model and the ASVS map.

## Contributing

See [CONTRIBUTING.md](CONTRIBUTING.md).

## Changelog

See [CHANGELOG.md](CHANGELOG.md).

## License

[MIT](https://github.com/KaririCode-PHP/devkit/blob/main/LICENSE) © Walmir Silva / KaririCode Framework
