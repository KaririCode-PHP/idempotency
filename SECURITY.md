# Security Policy

## Policy boundaries

This policy covers official KaririCode releases and this repository's
published material. An upstream flaw is in scope even if first found in a
downstream application. Use synthetic data in reports; do not send credentials,
customer data, or production dumps.

Application teams review their integrations and operate their own deployments.
This policy does not offer incident response for third-party systems, a fixed
service level, or any additional warranty. It does not change the applicable
license, separate written agreements, or rights and obligations under
applicable law. This policy is not permission to test any system.

## Supported versions

| Version | Supported |
|---|---|
| 1.x | yes |

## Reporting a vulnerability

Report it privately through GitHub's
[security advisories](https://github.com/KaririCode-PHP/idempotency/security/advisories/new),
or by e-mail to [security@kariricode.org](mailto:security@kariricode.org). Please do not open a public
issue.

## Risk-based remediation targets

For supported releases, a confirmed vulnerability in this package, in a runtime
dependency or in the tools that build a release is corrected within these
calendar days, counted from the day its severity is confirmed (ASVS 5.0 V15.1.1):

| Priority | Remediation target |
|---|---|
| Critical or actively exploited | Immediate triage; within 7 days |
| High | Within 30 days |
| Medium | Within 90 days |
| Low | Within 180 days |

They are targets, not guarantees. Specification §24.6 applies as well: a report is
acknowledged within 7 days and triaged within 14, in private, and disclosure is
coordinated. A stricter deadline of another policy comes first. An exception
records its reason, the mitigation, an owner and an expiry date.

## Threat model

The key comes from the client, and the response the package keeps may hold
what only that client should see: an order, a payment, a token. The package
must run a repeated request once, must not hand one client a response kept
for another, and must not let a key reach the store unchecked. It defends
these things:

| Threat | Defence |
|---|---|
| A request run twice after a crash, or because it is repeated much later | `PdoStore` commits the key, the effect and the result together, and time ends the result and never the key. A request that was cut off waits until the application settles it (SPEC-001 §4, ADR-006). `RedisStore` and `InMemoryStore` give a key back when its time ends |
| A request run twice because the database ended its transaction, as on a deadlock, and its handler went on | `PdoStore::transactional()` rolls back what is written after that on MySQL and MariaDB; PostgreSQL refuses it; SQLite lets no other connection take the key before the work returns; and on both the key stays without a result. SPEC-001 §6 lists the connections for which this does not hold (SPEC-001 §4, ADR-006). The session of kariricode/orm does it from its release 8.3.0 on, by sending nothing more in a transaction that the database gave up (ADR-007) |
| A request run twice: two requests with one key at the same moment, on one node or on two | reading and claiming a key are one atomic step, a Lua script over one key in Redis (SPEC-001 §4, ADR-002) |
| A request that outlived its lock undoing the claim that followed it | each claim has a token of 16 random bytes; complete and release change a key only while it holds the pending entry of that token |
| One client receiving another's kept response, by guessing or reusing its key | keys live in a scope the application gives (the principal or the tenant), the default format asks for 16 characters or more, and the store sees a SHA-256 of the scope and the key (draft §5) |
| A key reused for another request, to get a response kept for something else | the fingerprint covers the method, the path, the query, the Content-Type and the body; another fingerprint is 422. PHP gives no body for a `multipart/form-data` POST: there it covers the fields and the name, type and size of each file, and a form that was parsed into an object is refused. A route where the contents of a file decide needs a `fingerprint:` closure over them |
| A key that breaks the store or its scripts: injection, control characters, a huge value | a key is checked against the published format before it is used: 1 to 255 unreserved characters, or a UUID; the field is parsed by RFC 9651 |
| A store that cannot answer letting requests run unguarded | when the key cannot be claimed the request is not run: 5540 or 5541, idempotency fails closed (`IdempotencyMiddlewareTest`). When the store fails after the request ran, `RedisStore` and `InMemoryStore` let it run again once the lock ends; `PdoStore` rolls it back |
| Session state replayed to someone else | `Set-Cookie` is never kept; neither are `Date` and the hop-by-hop fields |
| Input in logs through an exception | messages name the rule and never repeat a key, a record or what Redis said (E-047) |

Out of scope, by design:

- Authentication: the scope is only as good as the principal the
  application gives; run the middleware after authentication.
- Encryption of the kept responses at rest: Redis holds them in clear for
  the time to live of their keys, and the table of `PdoStore` until
  `eraseExpiredResults()` runs; protect both as any store of the
  application's data.
- Operations longer than the lock, and handlers that are not
  transactional: see SPEC-001 §6.

## ASVS 5.0 requirement map

The target is level 1; ASVS verifies applications, so each row names what
the package does and what stays with the application. The requirement text
is summarized here; the authoritative wording is in
[OWASP ASVS 5.0.0](https://github.com/OWASP/ASVS/tree/v5.0.0), chapters V2,
V14 and V15.

| Requirement | Level | What the package does | Left to the application | Evidence |
|---|---|---|---|---|
| V2.2.1 input is validated against an expected structure and limits | 1 | the field is parsed by RFC 9651 and the key checked against the published format before it is used | publish the format and the page that documents it | `KeyFieldTest`, `KeyFormatTest`, `IdempotencyMiddlewareTest` |
| V2.3.3 transactions at the level of the business logic succeed whole or are rolled back | 2 | `PdoStore` claims a key only inside the transaction of the effect, and the middleware rolls the write back with its key; when the database ends the transaction under the handler, MySQL and MariaDB roll back the rest too, PostgreSQL refuses it, and there and on SQLite the key stays without a result | give the middleware the transaction of the store, and run the effect on its connection | `PdoStoreTest`, `IdempotencyMiddlewareTest` |
| V2.3.4 business logic locks keep a limited resource from being booked twice | 2 | a key is claimed atomically, so a repeated request runs once | name the operations a key guards | `IdempotencyTest`, `RedisStoreTest` |
| V14.2.2 sensitive data is not kept in caches, or is purged after use | 2 | a kept response is sent again only for the time to live of its key, 1 second to 30 days; Redis deletes it then, and `PdoStore::eraseExpiredResults()` erases it from the table; `Set-Cookie` is never kept | choose the time to live; run `eraseExpiredResults()` on a schedule; keep secrets out of responses a retry may get | `IdempotencyTest`, `ResponseRecordTest` |
| V15.4.2 checks of a resource's state and the actions on it are one atomic operation | 3 | claim, complete and release are each one Lua script over one key | use a shared store with several workers or nodes | `RedisStoreTest`, `InMemoryStoreTest` |

## Fail-closed suite

`kcode test --group=fail-closed` runs the tests that inject a fault or hostile
input and assert the refusal; `composer security` ends with it.

## Supply chain

- Runtime dependencies: `kariricode/exception`, which needs
  `kariricode/contract`, and the PSR interfaces `psr/clock`,
  `psr/http-factory`, `psr/http-message`, `psr/http-server-handler` and
  `psr/http-server-middleware`.
- `composer.lock` is committed. `composer security` validates the manifest,
  audits the runtime lock and the toolchain lock (`.kcode/composer.lock`)
  for advisories, scans the tree for secrets, and runs the fail-closed suite.
- `composer sbom` writes a CycloneDX document; CI keeps it as a build
  artifact.
- CI installs kcode with a verified checksum, pins every action by its full
  commit SHA and every service image by its digest, and runs the dependency
  review on pull requests.
- Release tags are created and signed by the maintainer (Specification 4.11.0
  §32.2).
