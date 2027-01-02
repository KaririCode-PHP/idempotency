# SPEC-001 — kariricode/idempotency 1.2.0

**Status:** Accepted
**Date:** 2026-12-18, revised 2026-12-28 for 1.2.0
**Specification:** KaririCode Specification 4.11.0, ARFA 1.3 level 1

The normative behaviour of the package. "MUST" and "MUST NOT" are used as in
RFC 2119; each rule names the test class that checks it.

## 1. Scope

The package runs a request that may be repeated once per key: it claims the
key in an atomic store, replays the result of the request that ran, and
refuses a key in flight or reused. It follows these editions:

| Document | Edition | Used for |
|---|---|---|
| draft-ietf-httpapi-idempotency-key-header | -09, 21 November 2026 | the `Idempotency-Key` field, its rules and its errors |
| RFC 9651, Structured Field Values | September 2024 | the syntax of the field |
| RFC 9457, Problem Details | July 2023 | the bodies of 400, 409 and 422 |
| RFC 9110, HTTP Semantics | June 2022 | methods, statuses, hop-by-hop fields |
| RFC 3986 §2.3, RFC 9562 §4 | | the characters of a key, a UUID |

The draft is a working group document of the IETF, not yet an RFC. The
package keeps no state of its own but in `InMemoryStore`, and sends no
response but the three answers of §5.

## 2. Types

| Type | Tier | Role |
|---|---|---|
| `Core\Idempotency` | `@api` | claims a key, completes or abandons the claim |
| `Contract\IdempotencyStore` | `@api` | the port of the keys: claim, complete, release |
| `Contract\TransactionalStore` | `@api` | the port of a store whose keys commit with the effect and end with no time |
| `Core\Store\InMemoryStore`, `RedisStore` | `@api` | the keys of one process; the keys of every node, in Redis |
| `Core\Store\PdoStore` | `@api` | the keys in the database and the transaction of the effect |
| `Core\Store\EntryCodec` | `@internal` | an entry as the text Redis keeps, or of the columns of a table |
| `Core\Store\GuardedTransaction` | `@internal` | the transaction of a work of `PdoStore`, and what holds back the writes after its end |
| `Core\SystemClock` | `@internal` | the time of the machine, for the stores |
| `ValueObject\KeyFormat`, `IdempotencyKey` | `@api` | the format an API publishes; a key checked against it |
| `ValueObject\Entry`, `Claim` | `@api` | what a key holds; what begin() found |
| `Enum\Outcome` | `@api` | Acquired, Replayed, Outstanding, Mismatched, Expired, Interrupted |
| `Integration\Http\IdempotencyMiddleware` | `@api` | the field at the PSR-15 edge |
| `Integration\Http\KeyField`, `ResponseRecord` | `@internal` | the parser of the field; a response as a payload |
| `Provider\IdempotencyServiceProvider` | `@api` | the services above in a container of kariricode/contract |
| `Exception\IdempotencyCode`, `IdempotencyException` and 6 final exceptions | `@api` | §7 |

Every class is `final readonly` but the exceptions and `InMemoryStore`,
whose state is what it is for (ADR-002); nothing holds static state
(SpecConformanceTest).

## 3. Claims

- A key format MUST take from `minLength` to `maxLength` characters of
  `A–Z a–z 0–9 - . _ ~`, 16 to 255 by default, with 1 <= `minLength` <=
  `maxLength` <= 255; `KeyFormat::uuid()` takes a UUID in its text form, in
  either letter case, and nothing else. An `IdempotencyKey` out of its
  format MUST be refused with 5500 (KeyFormatTest).
- `Idempotency` MUST take a time to live of 1 second to 30 days and a lock
  of 1 second to a day, at most the time to live; 86400 and 60 by default
  (IdempotencyTest).
- `begin($key, $fingerprint, $scope)` MUST claim the key with a pending
  entry whose token is 32 hexadecimal digits from `random_bytes()`, and
  answer: Acquired when nothing held the key; Mismatched when the entry that
  holds it has another fingerprint, before anything else; Expired when that
  entry is completed and its result is no longer kept; Interrupted when it is
  pending, its lock ended and the store still holds it; Outstanding when it is
  pending; Replayed, with its payload, when it is completed. Only an Acquired
  claim lets the request run (IdempotencyTest).
- `recover()` MUST take the key, the request and the scope alone, and answer
  as `begin()` does without claiming: null when nothing holds the key, and an
  Interrupted claim that can be completed or abandoned. The Interrupted claim
  of `begin()` MUST NOT be. A store that is no `TransactionalStore` MUST be
  refused with 5570 (IdempotencyTest, PdoStoreTest).
- The store MUST see the key as the SHA-256 of the scope, a NUL and the
  key, so keys of different scopes never meet (IdempotencyTest).
- `complete()` MUST keep the payload for the time to live and `abandon()`
  MUST release the key, both only for an Acquired or recovered claim, refused
  with 5520 otherwise; each returns false when that claim no longer holds the
  key (IdempotencyTest, PdoStoreTest).

## 4. Stores

- `claim()` MUST, in one atomic step, return the entry that holds the key,
  or write the pending entry with the lock and return null; `complete()`
  and `release()` MUST change the key only while it holds the pending entry
  of the same token (InMemoryStoreTest, RedisStoreTest).
- `InMemoryStore` MUST expire a pending entry when its lock ends and a
  completed one when its time to live ends, by its PSR-20 clock to the
  microsecond, and sweep the expired entries when it reaches 1024 entries
  and each time it doubles from there (InMemoryStoreTest).
- `RedisStore` MUST run each step as one Lua script over one key under its
  prefix, 1 to 64 printable ASCII characters without spaces,
  `idempotency:` by default; run it with EVALSHA and again with EVAL on
  NOSCRIPT; let Redis expire the keys with `PX`; and fail with 5540 when the
  connection fails, Redis refuses the command or the reply is of another
  kind (RedisStoreTest).
- `PdoStore` MUST claim only inside a transaction that is open on its
  connection and release only outside one, and refuse the rest with 5521, so
  no effect commits without its key. A second transaction with the key MUST
  wait for the first or fail with 5540, never run beside it (PdoStoreTest).
- `transactional()` MUST commit what returns, roll back what throws, and fail
  with 5540 when the transaction does not begin, does not commit or does not
  roll back, with the first failure as the last cause (PdoStoreTest).
- `transactional()` MUST NOT commit when its work no longer holds a key that it
  claimed. When the transaction ends while the work runs, what the work writes
  after that MUST NOT be left for a second run: on MySQL and MariaDB it MUST be
  rolled back; on PostgreSQL it MUST fail; on SQLite no other connection MUST get
  the key before the work returns; and on the last two the keys MUST stay without
  a result and the call fail with 5521. §6 says for which connections this does
  not hold. The settings of the connection MUST be as they were when the call
  ends, and a transaction that was open before MUST be left as it is
  (PdoStoreTest, IdempotencyMiddlewareTest).
- A session that the server ended holds no transaction: `release()` MUST fail
  there with 5540, and not with 5521 (PdoStoreTest).
- `PdoStore` MUST NOT make a used key new because of time: a completed entry
  MUST come back without its result once the time to live ends, and a pending
  one that was committed MUST come back interrupted once its lock ends,
  whatever time passed. Another process MUST be able to recover and settle it
  after the first one was killed. The end of a lock MUST NOT be taken as proof
  that the effect did not happen. `eraseExpiredResults()` MUST erase only the
  payloads whose time ended (PdoStoreTest).
- `PdoStore` MUST accept PostgreSQL, MySQL, MariaDB and SQLite, and a table
  named with 1 to 63 letters, digits or `_`, the first not a digit; refuse
  others with 5570; and fail with 5540 when a statement fails (PdoStoreTest).
- An entry MUST be kept as JSON of a version, the token, and the
  fingerprint and payload in base64; the same entry MUST give the same
  text; text of another shape MUST be refused with 5541 (EntryCodecTest).

## 5. The HTTP edge

- `IdempotencyMiddleware` MUST guard the methods it is given, a list of one
  or more tokens, POST and PATCH by default, compared case sensitively; a
  request of another method runs as it is (IdempotencyMiddlewareTest).
- The field MUST be read as an Item Structured Field: spaces around a
  String, its escapes, and parameters with any bare item as their value,
  ignored. Anything else, values joined by a comma among them, is no key
  (KeyFieldTest).
- A guarded request without the field MUST be answered 400 when the field
  is required, the default, and run as it is otherwise; a field that is no
  key of the format, 400; a key held by a request in flight or cut off, or
  whose response is no longer kept, 409; a key used with another fingerprint, 422;
  a key whose request completed, the kept response. None of them runs the
  handler (IdempotencyMiddlewareTest).
- These answers but the kept response MUST be `application/problem+json` with
  `Content-Language: en`, type `about:blank`, the title RFC 9110 gives the
  status, the status, and the rule as `detail`; with
  `Link: <documentation>; rel="describedby"` when the middleware is given an
  absolute http(s) URI of the page that documents the keys
  (IdempotencyMiddlewareTest).
- The default fingerprint MUST be the SHA-256 of the method, the path, the
  query, the Content-Type and the body, joined by line feeds; a closure of
  the request and its body MAY replace it. When the body of a
  `multipart/form-data` request is empty, as PHP leaves it, and its fields or
  files were parsed, the media type without parameters MUST take the place of
  the Content-Type, and the fields with the name, type, size and error of each
  file that of the body. Such a form whose parsed body is an object, which PSR-7
  does not allow, MUST be refused with 5570, because its fields cannot be
  compared. The scope is a closure of the request
  (IdempotencyMiddlewareTest).
- A response below 500 MUST be kept, but 408, 409, 425 and 429; any other
  response and an exception of the handler MUST release the key. A failure
  of the store while the key is released MUST be chained to the handler's
  failure, which goes on (IdempotencyMiddlewareTest).
- Given a transaction, the middleware MUST run the exchange in it, and MUST
  NOT delete the key: a response that is not kept and a failure roll back what
  the handler wrote together with its key, and the client still gets that
  response. A response that is not kept MUST NOT leave when its transaction did
  not roll back. A commit that fails, a key that the handler lost and a transaction
  that did not run the request MUST NOT be answered as a success. A write that
  the application commits by itself MUST commit with its key. A transaction
  without a `TransactionalStore`, and the reverse, MUST be refused with 5570
  (IdempotencyMiddlewareTest, against each database).
- A kept response MUST be replayed with its status, reason phrase, fields
  and body byte for byte, but `Connection`, `Date`, `Keep-Alive`,
  `Proxy-Connection`, `Set-Cookie`, `TE`, `Trailer`, `Transfer-Encoding` and
  `Upgrade`; a payload of another shape MUST be refused with 5541
  (ResponseRecordTest).
- `IdempotencyServiceProvider` MUST bind the store, `Idempotency` and the
  middleware without resolving any of them. A store that is given with a
  transaction MUST be built again each time it is asked for, and any other once.
  The scope MUST get the request and the container. A container without the PSR-17
  factories of responses and streams MUST be refused with 5570
  (IdempotencyServiceProviderTest).

## 6. Known limits

- **The lock and the time to live.** In `RedisStore` and `InMemoryStore` they
  give a key back. A request that runs longer than its lock can run twice, and
  so can one repeated after the time to live. In `PdoStore` neither happens.
- **Effects outside the database.** `PdoStore` guards what commits in its
  transaction. For another effect the claim is committed first, and a crash
  leaves it Interrupted until the application finds out what happened and
  settles it, through `recover()`.
- **Half-done work.** A handler that fails after part of its work releases
  the key, and the retry runs the request again: the work must be
  transactional.
- **Memory.** The body of a guarded request and of its response are read
  whole; a kept response stays in the store for the time to live of its key,
  and in the table of `PdoStore` until `eraseExpiredResults()` runs.
- **Files of a form.** PHP gives no body for a `multipart/form-data` POST, and
  the default fingerprint does not read the contents of its files, because a
  stream that does not rewind would reach the handler empty: where they matter,
  the application gives a fingerprint of its own.
- **A result that was not kept.** In `RedisStore` and `InMemoryStore` a request
  that ran, and whose result the store did not take, runs again when it is
  repeated after its lock.
- **A transaction that ends under its work.** The key is free from that moment
  until the work returns, and a request that takes it then runs too. What both
  wrote may stay in three cases: on a persistent connection to PostgreSQL or
  SQLite; on PostgreSQL behind a pooler; and on SQLite in WAL mode, when the other
  request ended and closed its connection before the work wrote again. A work that
  begins a transaction of its own and says that it may write is not held either.
- **An old snapshot in MariaDB.** From 11.6.2 on (`innodb_snapshot_isolation`) a
  transaction that read before another one committed the same key is refused with
  5540 when it asks for it. Nothing ran, and the same request in a new transaction
  gets the kept result. The middleware asks for the key first, so this needs an
  application that reads before it.
- **The memory store** keeps the keys of one process: workers or nodes that
  do not share it run a retry again.
- **The field.** A key holds only the characters of its format, so a String
  with a quote or a backslash, which RFC 9651 allows, is never a key.
- **Problem types.** The answers use `about:blank`; a type per answer is the
  application's, through the error page it documents.

## 7. Errors

Codes of block 5500–5599, prefix IDEM, as CODE-BLOCKS.md of
kariricode/exception registers them; see the table in the README and
[ADR-004](../adr/ADR-004-exceptions-and-the-idem-code-block.md). Each code
has its own final class, built only by its named constructors, one per rule,
which take no text: 5500 `InvalidKeyException` (Protocol), 5520
`ClaimNotAcquiredException` and 5521 `TransactionBoundaryException`
(Configuration), 5540
`StoreUnavailableException` and 5541 `CorruptRecordException` (Runtime),
5570 `InvalidSettingException` (Configuration). A message names the rule and
never repeats a value it was given; the cause of a failure of the store is
its previous exception (NamedConstructorsTest, ExceptionShapeTest,
CodeBlockRegistryTest).

## 8. Conformance

SpecConformanceTest checks src/ against Specification 4.11.0: one type per
file in its namespace, tiers, `final readonly` but the listed deviation, no
static state, typed constants, backed enums only with an outside contract
(E-003), patterns anchored with `\z`, named arguments in calls of three or
more, exceptions built by named constructors on a family base, imports where
they belong (no HTTP outside `Integration/Http`), the five comment criteria,
ADR and SPEC references, and the pinned supply chain. The lane
`idempotency-http` keeps the speed of the request path within 1% of its
baseline (§13.4, [ADR-005](../adr/ADR-005-instruction-lane.md)).
