# KaririCode\Idempotency — Documentation

Where each decision about `kariricode/idempotency` 1.2.0 is written down, and how to verify it. The package follows KaririCode Specification 4.11.0 and ARFA 1.3 level 1, and draft-ietf-httpapi-idempotency-key-header-09.

## Architecture

```text
   client: POST /orders, Idempotency-Key: "8e03978e-…"
       │
       ▼
   ┌──────────────────────────────────────────────────────────────┐
   │ IdempotencyMiddleware (PSR-15)                                │  ADR-003
   │   KeyField: the RFC 9651 String · KeyFormat: the published key │  ADR-001
   │   fingerprint: method, path, query, Content-Type, body         │
   │   scope: the principal or the tenant                           │
   └──────────────────────────────┬───────────────────────────────┘
                                  ▼
   Idempotency: begin → Acquired | Replayed | Outstanding | Mismatched   ADR-001
                       | Expired | Interrupted                         ADR-006
       │ complete(payload) · abandon() · recover()
       ▼
   IdempotencyStore: claim · complete · release, each atomic          ADR-002
       ├─ RedisStore: one Lua script over one key, every node
       ├─ InMemoryStore: the keys of one process
       └─ PdoStore: the transaction of the effect; time ends no key    ADR-006
   answers: 400 · 409 · 422 as RFC 9457, the rest replayed or run      ADR-003
   errors → IdempotencyException: one final class per code, [IDEM_55xx] ADR-004
```

## Documents

| Document | Question it answers |
|---|---|
| [ADR-001](adr/ADR-001-the-draft-and-a-core-without-http.md) | What the draft asks, and why the core knows no HTTP |
| [ADR-002](adr/ADR-002-atomic-claims-tokens-and-stores.md) | How a key is claimed once, why each claim has a token, and what each store does |
| [ADR-003](adr/ADR-003-the-http-edge.md) | How the field is read, what the middleware answers, and which responses are kept |
| [ADR-004](adr/ADR-004-exceptions-and-the-idem-code-block.md) | Which family each exception belongs to, and how the IDEM block is laid out |
| [ADR-005](adr/ADR-005-instruction-lane.md) | How the speed of the request path is kept, with an instruction lane |
| [ADR-006](adr/ADR-006-a-store-in-the-transaction-of-the-effect.md) | How a key commits with its effect, why time ends no key, and how another process recovers a request that was cut off |
| [ADR-007](adr/ADR-007-a-service-provider-and-one-owner-of-the-transaction.md) | How a container gets the middleware, and who owns the transaction when the ORM writes the effect |
| [SPEC-001](spec/SPEC-001-idempotency.md) | Normative behaviour: the types, the claims, the stores, the HTTP edge and the known limits |
| [QD-V4110-COMPLIANCE](quality/QD-V4110-COMPLIANCE.md) | Gate results of 1.2.0 against Specification 4.11.0 |
| [QD-V480](quality/QD-V480-COMPLIANCE.md) | Measured gate results of 1.1.1 against Specification 4.8.1 |
| [SECURITY](../SECURITY.md) | How to report a vulnerability; the threat model and the ASVS map |

## ARFA 1.3 — declared level 1

| Principle | Status | Evidence |
|---|---|---|
| P1 Immutable State | met | every class but the exceptions and `InMemoryStore` is `final readonly`; the deviation is listed in SpecConformanceTest with ADR-002 |
| P2 Reactive Flow | level 2 | not in this package: a claim is one call |
| P3 Adaptive Context | level 2 | not in this package |
| P4 Protocol Agnosticism | met | `Idempotency` and the stores know no HTTP; the middleware is one adapter, and a queue consumer uses the core directly |
| P5 Continuous Observability | not applicable | recommended at level 1; the package exports no telemetry |

## Layout

```text
kariricode-idempotency/
├── src/                     the roles of Specification §31
│   ├── Contract/            IdempotencyStore, TransactionalStore
│   ├── Core/                Idempotency, SystemClock (@internal)
│   │   └── Store/           InMemoryStore, RedisStore, PdoStore, EntryCodec (@internal)
│   ├── Enum/                Outcome
│   ├── Exception/           IdempotencyCode, IdempotencyException and six final exceptions
│   ├── Integration/Http/    IdempotencyMiddleware, KeyField and ResponseRecord (@internal)
│   ├── Provider/            IdempotencyServiceProvider
│   └── ValueObject/         KeyFormat, IdempotencyKey, Entry, Claim
├── tests/
│   ├── Unit/                the claims, the memory store, the codecs, the field, the middleware, the provider, the exceptions
│   ├── Integration/         RedisStore against Redis, PdoStore against SQLite, PostgreSQL, MySQL and MariaDB
│   ├── Conformance/         Specification 4.11.0 rules over src/, §30 and §31, the code block registry
│   └── Support/             a clock the tests move, a handler that counts
├── tools/quality/           the lane idempotency-http and its baseline
└── docs/                    ADRs, SPEC-001, the quality record
```

## Verifying

```bash
composer check                         # every gate, in CI order
kcode test --testsuite=unit            # the behaviour
kcode test --testsuite=integration     # RedisStore with REDIS_HOST and REDIS_PORT; PdoStore with IDEMPOTENCY_PGSQL and IDEMPOTENCY_MYSQL
kcode test --testsuite=conformance     # Specification 4.11.0 over src/, §30, §31 and the registry
kcode docs:examples:run                # the PHP examples of the README
composer perf-cachegrind               # the lane idempotency-http, with Valgrind
```
