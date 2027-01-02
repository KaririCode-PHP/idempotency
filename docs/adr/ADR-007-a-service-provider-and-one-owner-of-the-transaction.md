# ADR-007 — A Service Provider, and One Owner of the Transaction

**Status:** Proposed (1.3.0)
**Date:** 2027-01-02

## Context

An application that wants the middleware builds the store, `Idempotency`, two
PSR-17 factories and the middleware by hand, and repeats that in each project.
The wiring is short. What goes wrong is the transaction, which the application
has to give to the middleware with the right store (ADR-006).

ADR-006 says that the store and kariricode/orm share one PDO, and that either of
them runs the transaction. On MySQL and MariaDB the README asked for the one of
the store, because the ORM 8.2 sent its next statement after the database had
given up the transaction. The four arrangements, with a work that writes an
entity and fails before its result is kept, on SQLite, PostgreSQL 17, MySQL 8.4
and MariaDB 11.8:

| Who owns the transaction | The key is on | What happened |
|---|---|---|
| the session of the ORM | its connection | the entity, the key and the result commit together, or none of them does |
| `PdoStore` | the connection of the ORM | the first flush fails, because PDO has one transaction for each connection |
| the session of the ORM | another connection with the same DSN | the claim is refused with 5521, and nothing is written |
| each has its own | two connections | the entity stays and the key does not: the retry writes it again |

So the advice for MySQL and MariaDB could not be followed by an application that
writes through the ORM. Its reason is gone too. Since 8.3.0 the ORM sends nothing
more in a transaction that the database gave up. With a real deadlock that the
work takes for a passing failure, on the three servers, its next flush is
refused, `complete()` keeps nothing, nothing commits, and the request runs again
with the same key.

## Decision

**A provider.** `Provider\IdempotencyServiceProvider` implements
`DI\ServiceProvider` of kariricode/contract. It binds the middleware, so a route
names its class and nothing else, `Idempotency`, for a command or a consumer, and
the store. Registering it resolves nothing.

**The application names the owner.** `store:` and `transaction:` are closures of
the container. With kariricode/orm the session is the owner on every database:
the store takes the PDO of its `Connection`, and the transaction is
`Session::transactional()`. An application that writes through PDO alone gives
`PdoStore::transactional()`. This package still names no type of the ORM.

**The connection of the moment.** A store that is given with a transaction is
built again each time it is asked for, because a connection that was opened again
is another PDO. Any other store is built once: `InMemoryStore` holds the keys
itself, and would forget them.

**Whose key it is.** `scope:` gets the request and the container, because the
tenant is often in a service and not in the request.

**The PSR-17 factories** come from the container, each under its interface.
Without one the middleware is refused with 5570.

## Consequences

### Positive

- One file of the application says whose keys they are, where they are and who
  commits them.
- The three wrong arrangements that one connection can have are refused, by PDO,
  by the store or by the middleware, before anything is written.

### Negative

- kariricode/contract ^3.0 is a runtime dependency. It holds interfaces, and
  kariricode/exception already installs it.
- Over a store in a transaction each request builds three small objects.
- Nobody can see the last row of the table. A store with its own transaction and
  a handler that writes through another connection are two owners, and each one
  is right by itself.

## Alternatives Considered

- **A provider that knows the ORM.** Rejected as in ADR-006: two closures say the
  same, and this package needs no other dependency.
- **The PDO that the container has.** Rejected: an application can have more than
  one, and the key must be on the connection of the effect, not on any.
- **`PdoStore::transactional()` unless the application says otherwise.** Rejected:
  with the ORM each flush would fail, and with a second connection the key would
  commit apart from the effect without a word.

## References

- ADR-002, ADR-003, ADR-006.
- OWASP ASVS 5.0 V2.3.3, V15.4.2.
- kariricode/orm ADR-020 (`Connection::nativeConnection()`, 8.4.0) and ADR-026
  (a transaction that the database gave up, 8.3.0).
- kariricode/contract `DI\BindableContainer`, `DI\ServiceProvider`; PSR-17.
