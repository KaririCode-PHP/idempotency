# Changelog

All notable changes to this package are documented here. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and the package
follows [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

### Added

- `Provider\IdempotencyServiceProvider` binds the middleware, `Idempotency` and the store in a container of
  `kariricode/contract`. The application gives it three closures: whose keys they are, where they are kept and,
  for a store in the database of the effect, who owns the transaction
  ([ADR-007](docs/adr/ADR-007-a-service-provider-and-one-owner-of-the-transaction.md)).

### Changed

- **`kariricode/contract` ^3.0 is required**, for the provider. `kariricode/exception` installs it already. While
  another package of a project asks for 2.x, Composer keeps 1.2.0.
- **A `multipart/form-data` request whose body is empty and whose parsed body is an object is refused** with
  `IDEM_5570`, unless the middleware has a `fingerprint:` of its own. PSR-7 gives those fields as an array.
  The default fingerprint counted only the Content-Type, so another form with the same key and boundary got
  the first response.

### Fixed

- The README asked an application with kariricode/orm on MySQL or MariaDB for the transaction of `PdoStore`. In it
  no flush of the ORM runs, because PDO has one transaction for each connection. The owner is the session of the
  ORM, on every database, from its release 8.3.0 on.
- `PdoStore::transactional()` holds the connection until the work returned, also on PostgreSQL and SQLite.
  When the transaction ended under a work that went on, another request could take its key, and what both
  wrote stayed. PostgreSQL now refuses what comes after the end, and SQLite lets no other connection take
  the key before the work returns. SPEC-001 §6 says for which connections this does not hold: persistent
  ones, PostgreSQL behind a pooler, and one case of the WAL mode of SQLite.
- `PdoStore::release()` fails with `IDEM_5540` and the cause when PostgreSQL has ended the session. It threw
  `IDEM_5521` and asked to roll back a transaction that was not there.

## [1.2.0] — 2026-12-28

### Changed

- **`kariricode/exception` ^3.0 is required.** 2.x is no longer accepted, because its support ends.
  Exception 3.0 changes no class, family, code or message of the exceptions of this package. Only code that
  uses `InvalidCodeBlockException`, `InvalidErrorCodeTableException` or `InvalidFailureException` of
  `kariricode/exception` may have to change: 3.0 replaces the last two by six classes, and every one is
  built by a named constructor. See its
  [upgrade guide](https://github.com/KaririCode-PHP/exception/blob/main/UPGRADE.md#upgrading-from-2x-to-30).
  An application that still needs 2.x stays on 1.1.2, the last release that accepts it; with a range such as
  `^1.0`, Composer chooses that release.

## [1.1.2] — 2026-12-28

### Fixed

- A key reused with another `multipart/form-data` form got the response of the
  first form, and the second one did not run. PHP leaves the body of such a POST
  empty, so the default fingerprint did not see the difference. It now covers the
  fields and the name, type and size of each file, and answers 422. A true retry
  gets its response also when the client made a new boundary; before, that was
  422. A multipart request kept by an earlier version, and repeated after the
  update, is 422: it does not run again under that key. The answer asks for a new
  key, and with one it would run a second time: update when no client waits to
  repeat such a request, or check first whether it ran.

### Changed

- For contributors: DevKit 1.15.0 with its own cognitive complexity check, and
  `composer security` also runs the fail-closed suite, the tests where a fault or
  hostile input must end in a refusal: `kcode test --group=fail-closed`.
- The package declares KaririCode Specification 4.11.0 (`extra.kariricode.spec`), and its quality
  record is [QD-V4110-COMPLIANCE](docs/quality/QD-V4110-COMPLIANCE.md). CI runs the gates with
  KaririCode DevKit 1.15.0, pinned by version and SHA-256.

### Documentation

- The README, SECURITY.md and SPEC-001 state four limits that were missing: over
  Redis or memory a request whose result could not be kept runs again after its
  lock; the default fingerprint does not read the files of a
  `multipart/form-data` form; `PdoStore` holds a result until
  `eraseExpiredResults()` runs; and on databases other than MySQL and MariaDB
  another request can take the key when a transaction ends under its work.
- The README opens with what the library is for, its use cases and its feature
  families (Specification 4.11.0 §17.2, E-101).
- Every public type has an example in its docblock, which runs unless it needs
  Redis.
- `Contract\IdempotencyStore` and the README say that a store must keep the
  parameter names of the interface, because the library calls it with named
  arguments.
- The README says what the version number covers: the table of `PdoStore`, but
  not message texts, performance or the format of a value stored in Redis.

## [1.1.1] — 2026-12-23

### Fixed

- One key could run its effect twice over `PdoStore` when the database ended the
  transaction under the handler, as MySQL and MariaDB do on a deadlock, and the
  handler went on. What it still wrote was committed without its key.
  `PdoStore::transactional()` now rolls it back on MySQL and MariaDB, and keeps
  the key without a result on the other databases. The middleware needs no change.
- `PdoStore::transactional()` commits nothing when its work lost a key that it
  claimed, also when the work does not look at what `complete()` returned.

### Changed

- A work that ends the transaction of `transactional()` itself fails with
  `TransactionBoundaryException` (5521), which has the failure of the work as its
  cause.

## [1.1.0] — 2026-12-22

A store in the database of the application, so that a key commits with the
effect it guards, and time never runs an effect again (ADR-006). A caller of
1.0 with `RedisStore` or `InMemoryStore` changes nothing, but for a `match`
over `Outcome` without a default, which needs the two new cases.

### Added

- `Core\Store\PdoStore` keeps the keys in the database of the application, in
  the transaction of the effect: the claim, the effect and the result commit
  together or not at all. Time ends the result and never the key, and
  `eraseExpiredResults()` erases the results whose time ended. It runs on
  PostgreSQL, MySQL, MariaDB and SQLite (ADR-006).
- `Idempotency::recover()` and `Contract\TransactionalStore`: any process can
  find a request that was cut off, with its key and the request alone, and
  settle it. Time does not free its key.
- `IdempotencyMiddleware` takes a `transaction`: what the handler wrote commits
  with its key and its response, and a response that is not kept rolls all of
  it back. It is required over `PdoStore`, and refused over the other stores.
  When the rollback fails, that failure goes on instead of the response.
- `Outcome::Expired` and `Outcome::Interrupted`: the request ran and its result
  is no longer kept, or it was cut off and nobody knows whether it ran. Only
  `PdoStore` answers them. A `match` over `Outcome` without a default needs
  both cases. The middleware answers 409.
- `TransactionBoundaryException` (5521), for a claim outside a transaction and a
  key given back inside one.

### Changed

- Use `kariricode/http` to exercise the PSR-17 boundary in tests, examples and
  the request workload. Keep the runtime dependencies and public PSR contracts
  unchanged. Document a runnable installation and an authenticated scope.

## [1.0.1] — 2026-12-21

### Changed

- SECURITY.md: private vulnerability reports go to security@kariricode.org,
  and the boundaries of the policy are stated. Documentation only; no runtime
  changes.

## [1.0.0] — 2026-12-18

The first release: the `Idempotency-Key` field of
draft-ietf-httpapi-idempotency-key-header-09 at the PSR-15 edge, over a core
that knows no HTTP and an atomic store (ADR-001 to ADR-005).

### Added

- `Core\Idempotency`: `begin()` claims a key in a scope for a request with
  its fingerprint and answers Acquired, Replayed, Outstanding or
  Mismatched; `complete()` keeps the payload of an acquired claim for the
  time to live of its key; `abandon()` gives the key back.
- `Contract\IdempotencyStore`, three atomic steps, and two stores:
  `Core\Store\RedisStore`, one Lua script over one key per step, and
  `Core\Store\InMemoryStore`, the keys of one process.
- `ValueObject\KeyFormat` (16 to 255 unreserved characters by default, or a
  UUID only), `IdempotencyKey`, `Entry`, `Claim`, and `Enum\Outcome`.
- `Integration\Http\IdempotencyMiddleware`: guards POST and PATCH by
  default; reads the field as an RFC 9651 String; answers a missing key or
  a key out of the format with 400, a key in flight with 409 and a key used
  with another request with 422, as RFC 9457 problem details with a Link to
  the documentation; keeps every response below 500 but 408, 409, 425 and
  429, and replays it byte for byte without `Set-Cookie`, `Date` and the
  hop-by-hop fields.
- Codes IDEM 5500–5599 (`InvalidKeyException` 5500,
  `ClaimNotAcquiredException` 5520, `StoreUnavailableException` 5540,
  `CorruptRecordException` 5541, `InvalidSettingException` 5570), one final
  class per code.
- The instruction lane `idempotency-http`, with its baseline on PHP 8.4.29.

[Unreleased]: https://github.com/KaririCode-PHP/idempotency/compare/v1.2.0...HEAD
[1.2.0]: https://github.com/KaririCode-PHP/idempotency/compare/v1.1.2...v1.2.0
[1.1.2]: https://github.com/KaririCode-PHP/idempotency/compare/v1.1.1...v1.1.2
[1.1.1]: https://github.com/KaririCode-PHP/idempotency/releases/tag/v1.1.1
[1.1.0]: https://github.com/KaririCode-PHP/idempotency/releases/tag/v1.1.0
[1.0.1]: https://github.com/KaririCode-PHP/idempotency/releases/tag/v1.0.1
[1.0.0]: https://github.com/KaririCode-PHP/idempotency/releases/tag/v1.0.0
