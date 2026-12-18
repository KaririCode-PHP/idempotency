# ADR-002 — Atomic Claims, Tokens and the Stores

**Status:** Accepted (1.0.0)
**Date:** 2026-12-18

## Context

Two requests with one key reach two nodes at the same moment: if each reads
the key, finds nothing and runs, the order is created twice, the failure
idempotency is there to prevent. The read and the write must be one step
(ASVS 5.0 V15.4.2). A node can also die in the middle of a request: its key
must not stay locked forever. And a request that outlives its lock must not
overwrite the key a later request claimed after the lock ran out.

## Decision

- `Contract\IdempotencyStore` has three steps, each atomic: `claim()` reads
  the key and, when nothing holds it, writes the pending entry with a lock,
  in one step, returning what it found; `complete()` replaces the pending
  entry with the completed one, for the time to live of the key; `release()`
  removes the pending entry, so the request can run again.
- `ValueObject\Entry` carries a token, drawn from 16 random bytes for each
  claim, the fingerprint and the payload, null while in flight.
  `complete()` and `release()` change a key only while it holds the pending
  entry of the same token; a claim whose lock ran out gets false, and the
  key stays with the later claim.
- `Core\Idempotency` takes the time to live (1 second to 30 days, 24 hours
  by default) and the lock (1 second to a day, at most the time to live, 60
  seconds by default).
- `Core\Store\RedisStore` runs each step as one Lua script over one key, so
  it is atomic and Redis Cluster routes it: `GET`, then `SET … PX` when the
  key is free; the pending entry is compared as the text
  `Core\Store\EntryCodec` writes, which is the same for the same entry, so
  no script reads JSON. Scripts run with EVALSHA and again with EVAL on
  NOSCRIPT. Redis expires the keys.
- `Core\Store\InMemoryStore` keeps the keys of one process, for tests and a
  long-running server with one worker, with a PSR-20 clock and a sweep of
  expired keys each time the store doubles. It is the one class of the
  package that is not readonly: its state is what it is for.
- A store that cannot be reached, refuses a command or answers with a reply
  no script returns is `StoreUnavailableException` (5540); a record that
  does not read is `CorruptRecordException` (5541). Neither lets the request
  run: idempotency fails closed.

## Consequences

### Positive

- Two requests with one key never both run, on one node or on many.
- A dead node gives its keys back when their locks end; a slow one cannot
  undo the claim that followed it.

### Negative

- A request that runs longer than its lock can run twice, once the lock
  ends and a retry claims the key. The lock is the longest an operation
  takes, and the operation's own transaction is the last guard (ASVS 5.0
  V2.3.3).
- The memory store does not share its keys: several workers or nodes need
  a shared store.

## Alternatives Considered

- **A PSR-16 cache.** Rejected: its interface has no atomic "set if absent"
  that returns what is there, so two requests could both claim a key.
- **WATCH/MULTI/EXEC.** Rejected: a transaction that aborts must be retried
  by the client, and a script does the same work in one round trip.
- **No token.** Rejected: a request that outlived its lock would complete or
  release the key of the request that came after it.

## References

- Redis documentation, "Scripting with Lua", EVALSHA, SET (PX, NX).
- PSR-20, Clock.
- OWASP ASVS 5.0 V2.3.3, V15.4.2.
- draft-ietf-httpapi-idempotency-key-header-09 §2.3, §2.6.
- ADR-001, ADR-004.
