# ADR-006 — A Store in the Transaction of the Effect

**Status:** Accepted (1.1.0, amended in 1.1.1)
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

**One transaction.** `Core\Store\PdoStore` implements the port over a table of
the database of the application. The claim, the effect and the result commit
together or not at all. Two rules keep it so, each refused with
`TransactionBoundaryException` (5521):

- `claim()` runs only inside a transaction of its connection, or it would
  commit before the effect;
- `release()` runs only outside one, or it would delete the key and let the
  effect commit without it. Inside, the way back is to roll back.

`transactional()` commits what returns and rolls back what throws. A commit
that fails is never a success, and a rollback that fails is what fails, with
the first failure as its cause: the middleware then answers no 409, which a
client would read as "nothing happened".

**The transaction can end under its work** (1.1.1). InnoDB rolls back the whole
transaction on a deadlock, SQLite does it for `OR ROLLBACK` and for a full disk,
and a work can end it itself. The key goes with it. What the work writes after
that would commit by itself, without the key, and the next request would write it
again. So `transactional()`:

- turns autocommit off on MySQL and MariaDB while the work runs. What it writes
  after the rollback is in another transaction, which is rolled back too, also
  when another request took the key at that moment;
- keeps the keys on the other databases, where a statement may have committed
  already, as those of a request that was cut off. Nothing runs under them until
  the application settles them;
- reads, before the commit, that each key is still held by its claim, so a work
  that swallowed the failure is not taken for a success. PostgreSQL would answer
  the commit of a transaction that it gave up as if it had committed.

**The middleware.** It takes the transaction as a closure, such as
`PdoStore::transactional()` or the `transactional()` of kariricode/orm, and
runs the whole exchange in it. A response that is not kept (408, 409, 425, 429
and 5xx) and a failure of the handler roll back the write and the key
together. The middleware deletes no key there, so no write commits without
its key, whatever the closure does. It is given a transaction exactly when its
store is in one: over Redis a response would be kept before a commit that can
fail, and over PdoStore without one no key could be given back. Both are
refused when the middleware is built.

**Time ends no key.** `ttlSeconds` says how long the payload is sent again.
After it `begin()` answers `Outcome::Expired`, whatever time passed.
`lockSeconds` says how long a request that committed its claim first can take.
After it, without a result, `begin()` answers `Outcome::Interrupted`: nobody
knows whether the request ran, and it does not run again. The end of a lock
says that the time passed. It is no proof that the effect did not happen.

**Recovery is a step of its own.** `Idempotency::recover()` takes the key, the
request and the scope, and needs nothing that the first process had in memory,
so any process can call it after a restart. It reads and claims nothing. Its
Interrupted claim can be completed or abandoned, once the application knows
what happened. The claim of a repeated request cannot, so no request settles
another by itself. Of two that settle the same key, the first one does. The
store shows what holds a key through `Contract\TransactionalStore`, a port of
its own, because a new method on `IdempotencyStore` would break the stores
outside this package.

**The rest.** The rules stay in `Core\Idempotency`. `eraseExpiredResults()`
erases the payloads whose time ended. `createTable()` gives the statement for
a migration, for PostgreSQL, MySQL, MariaDB and SQLite.

## Consequences

### Positive

- A process that dies before the commit leaves nothing, and one that dies
  after it leaves the result to be sent again.
- A request that was cut off before a result, because its effect is outside the
  database, is found again from another process, and stays until it is settled.
- The stores that exist do not change, and neither does code that uses them.

### Negative

- The table keeps one row for each operation: two hashes, a digest and four
  dates once the result is erased. Nothing deletes a row because of its age.
- The application has to find out what happened to a request that was cut off.
  It abandons it only when it knows that the request did not run and will not:
  a process that is slow and not dead would run its effect beside the new one.
- Each transaction costs one read more, and two statements more on MySQL and
  MariaDB.
- A work that ends the transaction and begins another one itself can still commit
  what it wrote in between.
- The `transactional()` of kariricode/orm 8.2 does not turn autocommit off, and
  the one of the store cannot hold a flush of the ORM. An application that writes
  through the ORM on MySQL or MariaDB needs its release 8.3.0, which sends nothing
  more in a transaction that the database gave up (ADR-007).
- `Outcome` has two new cases. A `match` over it without a default has to say
  what they mean, although only a `TransactionalStore` answers them.
- Two transactions that wait for the same key can be ended by the database as
  a deadlock, or by its limit of time. Both are 5540, nothing ran, and the
  request can be sent again.

## Amendment: what comes after the end of a transaction (1.3.0)

Outside MySQL and MariaDB a second request could take the key between the end
of the transaction and the return of the work, and what both wrote stayed.
`Core\Store\GuardedTransaction` now holds the connection until the work returned:

- **PostgreSQL** gets `default_transaction_read_only = on`, and the transaction
  of the work begins as `READ WRITE`. What follows its end fails with SQLSTATE
  25006, in a new transaction too. The setting is committed before the work,
  because a rollback would take it back.
- **SQLite** gets `locking_mode = EXCLUSIVE` after the first claim, so the
  connection keeps its lock for writing when the transaction ends. Another
  request waits, and finds the key interrupted. In WAL mode SQLite gives that
  lock back, and asks for the whole file at the next write: it fails while
  another connection has the file open.

The keys stay without a result on both, as before. A persistent connection would
carry the setting to another request if the process died, and a pooler to another
client, so neither is touched: PDO says which process it connected to, and behind
a pooler `pg_backend_pid()` is another one. There the limit of SPEC-001 §6 stays.
Each transaction costs three statements more on PostgreSQL, and each one with a
claim three on SQLite, which need no network.

`release()` asks the server before it says that a transaction is open. PDO also
takes a PostgreSQL session that was lost for one in a transaction, and the advice
to roll back was wrong there.

## Alternatives Considered

- **A longer time to live.** Rejected: it moves the day on which the request
  runs again.
- **Give the key back when the lock ends, as the other stores do.** Rejected:
  the effect may have happened, and nobody asked.
- **Let the claim of a repeated request settle the first one.** Rejected: one
  careless line in the path of a request would free keys automatically.
- **`release()` inside the transaction.** Rejected: a handler that writes and
  answers 409 would commit the write without its key.
- **An adapter over kariricode/orm.** Rejected: the ORM takes a PDO that the
  application gives it, so both share the transaction and this package needs
  no other dependency.

## References

- OWASP ASVS 5.0 V2.3.3, V15.4.2.
- draft-ietf-httpapi-idempotency-key-header-09 §2.3, §2.6.
- PostgreSQL, INSERT, ON CONFLICT; MySQL, INSERT IGNORE and locking reads;
  SQLite, UPSERT.
- ADR-001, ADR-002, ADR-003, ADR-004.
