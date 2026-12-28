# QD-V4110-COMPLIANCE: kariricode/idempotency

Quality record of version 1.2.0 against KaririCode Specification 4.11.0 (§29.4).
The gates ran on 2026-12-28 on revision [`fb0edc81a`](https://github.com/KaririCode-PHP/idempotency/commit/fb0edc81a223dd2d1b9047566ae0a41b216c7c21),
with PHP 8.4.29, the official KaririCode DevKit 1.15.0 (`kcode.phar`, SHA-256
`27d68088e0d467b7c1f2a3349dab10608198415d88ef086192c7b56169a1bc9a`) and the tools locked in `devkit.lock`.
The commits after it add these results and corrections of documents, and change nothing else.

- **Status: PASS** (G1, G4 and G5)

**Standards:** Specification 4.11.0; ARFA 1.3 level 1; ASVS 5.0 level 1 (`composer.json`, `extra.kariricode`).

G6, the security gate of §24, runs on the exact commit of the release, so its result cannot be
in this file: the GitHub release carries its evidence.

## Gates (§29.1)

| Check | Command | Budget | Measured | Result |
|---|---|---|---|---|
| Static analysis | `composer phpstan` | level max, no error, no baseline | no error | pass |
| Code style | `composer cs-check` | no file to fix (`@PER-CS3x0`) | 0 of 50 files | pass |
| Complexity | `composer complexity` | budgets of §13, cognitive complexity included | 128 methods within the budgets, 0 accepted | pass |
| Algorithmic cost | `composer perf-audit` | no finding outside the baseline (§13.3) | 24 files, 0 findings, 0 accepted | pass |
| Instruction counts | `composer perf-cachegrind` | each lane within 1% of its baseline (§13.4) | idempotency-http: 17,850,114 opcache (-3.12%), 15,138,227 jit (-37.48%) instructions per steady pass | pass |
| Unit tests | `composer test` | every suite passes; no failure, warning, deprecation or risky test | 411 tests, 1,681 assertions | pass |
| Coverage | `kcode test --coverage` | §19.5: 90% of the domain, 80% overall | lines: 99.18% (362 of 365), domain 99.09% (218 of 220); branches: 95.91% (446 of 465), domain 96.32% (262 of 272) | pass |
| Mutation | `composer mutation` | MSI and covered-code MSI at least 80% (§19.4) | covered-code MSI 99%, 561 mutants, 2 not detected | pass |
| Conformance | `composer test-conformance` | the rules of §29.2 pass | 35 tests, 229 assertions, part of the suite above | pass |
| Type coverage | `composer psalm` | error level 1, no error, no baseline | no error | pass |
| Security | `composer security` | no advisory, no secret, the fail-closed suite passes (§24) | no advisory in the project and toolchain locks, 0 secrets, 152 fail-closed tests | pass |
| Specification | `kcode spec:check` | nothing failed | 8 checks passed, 0 warnings | pass |
| Examples (§17.3) | `kcode docs:examples:run` | every example that is not illustrative runs | 24 run, 3 illustrative | pass |

## Reproduction

[CI run 52395545311](https://github.com/KaririCode-PHP/idempotency/actions/runs/52395545311) ran every check above except coverage and the instruction counts,
which CI does not repeat. Coverage ran on the same revision in a container without network, with PCOV for lines and Xdebug for branches, PHP 8.4.27: `kcode test --coverage`, and PHPUnit with `--path-coverage`.
The instruction counts ran in a container without network, with Valgrind 3.24.0 and PHP 8.4.29, the build of the baseline.

## Not automated

An independent reviewer decided these gates on 2026-12-28, on revision
`fb0edc81a223dd2d1b9047566ae0a41b216c7c21`. The reviewer is an AI agent (Claude) that wrote
none of the changes. Another such agent had reviewed the library in depth before.

| Gate | Decision | What it rests on |
|---|---|---|
| G2, the content: C1–C5 of §17.1, the README rules of §17.2, and whether each document serves its kind (§17.6) | Accepted | An earlier review accepted the documentation of 1.1.2. This review read every line that changed since then, compared the version and the required kariricode/exception ^3.0 in all documents, ran the documented examples (24 passed, 3 are marked illustrative), and added one sentence: the changelog now says what an application does that still needs 2.x. |
| G3: a manual review for P0 issues | Accepted, no P0 | An earlier manual review of 1.1.2 found no critical defect, and no file under src/ has changed since then. This review found no use of the exception classes that Exception 3.0 replaced, built the exceptions of all 27 named constructors of the package with kariricode/exception 2.2.2 and 3.0.1, and tried the core, the store in memory, the SQLite store and the HTTP middleware, with a damaged entry and a failing store: the results are the same with both. |
| G4: the declared levels have evidence | Accepted | ARFA 1.3 level 1 and ASVS 5.0 level 1 are the same in composer.json, the README and SECURITY.md. An earlier review accepted the evidence for 1.1.2, and it has not changed since: the only test that changed expects the new range of kariricode/exception. |

The decision covers the commits after that revision as well: they add one correction of documents in the reviewer's own words and this record,
and change nothing else.

The review did not repeat the full test suite, the static analysis or the mutation testing; the gates of this record cover them. Its probes used SQLite and the store in memory only; the integration tests in CI run PostgreSQL, MySQL, MariaDB and Redis. Two limits of 1.1.2 remain: a multipart form that something parsed into an object before the middleware counts by its Content-Type only, so give a fingerprint closure in that case, and on databases other than MySQL and MariaDB another request can take a key when a transaction ends under its work and the work goes on.
