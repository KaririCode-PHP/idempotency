# ADR-006 — A Store in the Transaction of the Effect

**Status:** Accepted
**Date:** 2026-12-22

## Context

RedisStore and InMemoryStore keep a key outside the database that the
request changes, and give it back when its time ends: a pending one after its
lock, at most a day, a completed one after its time to live, at most 30 days.
Two failures remain. A node that dies between the effect and `complete()`
leaves an effect without a result, and a retry runs it again once the lock
ends. And a client that repeats a request after the time to live runs it
again, although nobody asked for a second effect.

`kariricode/mcp` needs neither to happen: a model repeats calls, and a server
over stdio is restarted with calls in flight. Its KC-AI-007-R08 says that time
does not turn a used key into a new one, and that an unknown outcome waits for
a reconciliation.

## Decision

- `Core\Store\PdoStore` implements the port over a table of the database of
  the application. `claim()` runs only inside a transaction that is open on
  the connection it was given, and fails with `TransactionRequiredException`
  (5521) outside one. The claim, the effect and the result commit together or
  not at all.
- Time ends the result and never the entry. `ttlSeconds` says how long the
  payload is sent again. After it, `claim()` returns the entry without its
  result and `begin()` answers `Outcome::Expired`, whatever time passed.
  `eraseExpiredResults()` erases the payloads whose time ended.
- `lockSeconds` is not used. Until the transaction ends, the database holds
  the key and a second transaction waits. A claim that was committed without a
  result is an operation whose outcome nobody knows: it stays Outstanding
  until the application settles it, with `complete()` or `abandon()`.
- The rules stay in `Core\Idempotency`, which gains one line: an entry whose
  result expired is Expired, after the comparison of the fingerprint. The port
  gains no method. `ValueObject\Entry` gains `resultExpired`.
- The middleware answers 409 to an expired result.
- PostgreSQL, MySQL, MariaDB and SQLite. `createTable()` gives the statement
  for a migration. The key is written with the conflict clause of each
  database, and the count of rows says whose it is.

## Consequences

### Positive

- A process that dies before the commit leaves nothing, and one that dies
  after it leaves the result to be sent again.
- The stores that exist do not change, and neither does code that uses them.

### Negative

- The table keeps one row for each operation: two hashes, a digest and three
  dates once the result is erased. Nothing deletes a row because of its age.
- An effect outside that database is not in the transaction. The application
  commits the claim first, and settles it after a crash.
- `Outcome` has a new case. A `match` over it without a default has to say what
  an expired result means, although only `PdoStore` answers it.
- Two transactions that wait for the same key can be ended by the database as
  a deadlock, or by its limit of time. Both are 5540, nothing ran, and the
  request can be sent again.

## Alternatives Considered

- **A longer time to live.** Rejected: it moves the day on which the request
  runs again.
- **A method on the port for an expired result.** Rejected: a new method on an
  interface breaks every store outside the package within a major version.
- **A claim in autocommit mode.** Rejected as a default that fails in silence:
  a claim that commits before the effect is what this store exists to avoid.
- **An adapter over kariricode/orm.** Rejected: the ORM takes a PDO that the
  application gives it, so both share the transaction and this package needs
  no other dependency.

## References

- OWASP ASVS 5.0 V2.3.3, V15.4.2.
- draft-ietf-httpapi-idempotency-key-header-09 §2.3, §2.6.
- PostgreSQL, INSERT, ON CONFLICT; MySQL, INSERT IGNORE and locking reads;
  SQLite, UPSERT.
- ADR-001, ADR-002, ADR-004.
