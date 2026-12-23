# QD-V480-COMPLIANCE: kariricode/idempotency

Quality record against KaririCode Specification 4.8.1 (§29.4), written from
measured runs: the CI run of `45a85b51adb95ca4010e58a8e4d449f0428aceea`, in pull request #7
(2026-12-22), [run 51203179796](https://github.com/KaririCode-PHP/idempotency/actions/runs/51203179796), on PHP 8.4.29 with
KaririCode Devkit 1.9.0 (`kcode.phar`, SHA-256
`a60e91f4e53086d371afae19967cfca9de83092665de304c2cfe7f8d24176d4b`) and the
tools locked in `devkit.lock`. The component version is 1.1.1, whose code is that of this revision.

**Status: PASS** — every §29.1 check that applies ran and passed.

**Standards:** Specification 4.8.1; ARFA 1.3 level 1; ASVS 5.0 level 1 (`composer.json`, `extra.kariricode`).

## Gates (§29.1)

| Check | Command | Budget | Measured | Result |
|---|---|---|---|---|
| Code style | `composer cs-check` | 0 files to fix, @PER-CS3x0 | Found 0 of 50 files to fix | pass |
| Static analysis | `composer phpstan` | level max, 0 errors, no baseline | no errors | pass |
| Type coverage | `composer psalm` | error level 1, 0 errors, no baseline | no errors | pass |
| Complexity | `composer complexity` | §13 budgets | 126 methods within the §13 budgets of the Specification 4.8.0; 0 accepted breaches | pass |
| Algorithmic cost | `kcode perf:audit` | 0 findings outside the baseline | 24 file(s), 0 finding(s), 0 accepted by the baseline | pass |
| Instruction counts | `composer perf-cachegrind` | every lane within 1% of the baseline (§13.4) | idempotency-http 18,923,574 (opcache, +0.89%) and 15,993,056 (jit, -36.11%) instructions per steady pass against the `src/` of 1.0.1 measured on the same build, PHP 8.4.28, with `opcache.file_update_protection=0`; a pass serves 100 requests through `IdempotencyMiddleware` over an `InMemoryStore`: 50 with a new key, which run the handler, and 50 that repeat one of them and get it replayed (local run; ADR-005): see Instruction counts | pass |
| Tests | `composer test` | every suite passes, none skipped; failOn* set | 396 tests, 1647 assertions (unit, the integration suites against Redis 7.4, PostgreSQL 17, MySQL 8.4 and SQLite, and conformance); none skipped | pass |
| Mutation | `composer mutation` | MSI and covered MSI ≥ 80% | covered-code MSI 100%, mutation code coverage 100%, 0 escaped (539 mutants, one of them a syntax error) | pass |
| Security | `composer security` | no advisory; secret scan clean | no advisory, secret-scan: 0 finding(s) | pass |
| Specification | `kcode spec:check` | 0 failed | passed (7 passed, 1 warning(s), 0 failed, 0 incomplete) | pass |
| Examples (§17.3) | `kcode docs:examples:run` | 0 failed | 7 examples: 5 passed, 0 failed, 2 illustrative not run. | pass |
| SBOM | `composer sbom` | a CycloneDX 1.5 document | 118 components (7 runtime, 2 development, 112 toolchain), 0 unresolved requirements | pass |

PHPStan and Psalm run without a baseline, and the complexity baseline
(`tools/complexity-baseline.json`) and the `perf:audit` baseline are empty.
Mutation testing runs over the unit and integration suites. No mutant
escapes: the ones that escaped while the suite was written pointed at
missing cases (the bounds of a time to live, a script the server no longer
holds, replies of Redis that do not read, the default prefix and methods,
a nested JSON failure kept as the previous one), which were added, or at a
flag and a cast that changed nothing, which were removed.

The warning of `kcode spec:check` says that kcode 1.9.0 checks against the
4.8.0 manifest it bundles while the component declares 4.8.1, a patch that
changes no rule (E-093).

## The documents

| Document | Edition | Checked by |
|---|---|---|
| draft-ietf-httpapi-idempotency-key-header, the `Idempotency-Key` field | -09, 21 November 2026 | `KeyFieldTest`, `KeyFormatTest`, `IdempotencyMiddlewareTest` |
| RFC 9651, Structured Field Values | September 2024 | `KeyFieldTest` |
| RFC 9457, problem details | July 2023, §3 | `IdempotencyMiddlewareTest` |
| RFC 9110, methods, statuses and hop-by-hop fields | June 2022 | `IdempotencyMiddlewareTest`, `ResponseRecordTest` |
| RFC 3986 §2.3 and RFC 9562 §4, the characters of a key and a UUID | January 2005; May 2024 | `KeyFormatTest` |
| Atomic claims over a store | ADR-002 | `IdempotencyTest`, `InMemoryStoreTest`, `RedisStoreTest`, `EntryCodecTest` |
| A key in the transaction of the effect | ADR-006 | `PdoStoreTest`, `IdempotencyTest`, `IdempotencyMiddlewareTest` |

## Instruction counts

Counts compare on one PHP build only (§13.4). The baseline
(`tools/quality/devkit-instructions.json`) is of PHP 8.4.29, and the machine of
this record has 8.4.28, where `kcode` leaves both lanes undecided. So the row
compares 1.1.0 with the `src/` of 1.0.1, both with the workload of today, and
the baseline does not change. The code that this lane runs is the same in 1.1.1,
which changes `PdoStore`, one exception and a comment of the middleware:

| Mode | 1.0.1 | 1.1.0 | |
|---|---:|---:|---:|
| opcache | 18,756,804 | 18,923,574 | +0.89% |
| jit | 25,031,242 | 15,993,056 | -36.11% |

With OPcache each version counts one of two values, some 221,000 apart, from
one run to the next: 18,756,804 or 18,978,681 for 1.0.1, and 18,923,574 or
19,144,877 for 1.1.0. The table has the lower one of each, and the higher ones
differ by 0.88%. These are instructions, not times.

## Lowest dependencies

The job `lowest` of the same run resolves kariricode/exception 2.2.2,
kariricode/contract 2.14.1 and the lowest releases of the PSR interfaces
that install there, and runs the suites on PHP 8.5.14 against Redis 5.0.14, the
minimum the README documents, PostgreSQL 16 and MariaDB 10.11: 396 tests, 1647
assertions.

## Reproduction

CI repeats every row above on each push to `main` and on pull requests
([run 51203179796](https://github.com/KaririCode-PHP/idempotency/actions/runs/51203179796)), except the instruction
counts, which need Valgrind and the PHP build of the baseline: `composer
perf-cachegrind` repeats them locally (ADR-005).

## Not automated

Open, not scored (E-006):

- G2: the content criteria C1–C5 of the documentation, beyond the examples
  that run.
- G3: a manual review for P0 issues.
- The coverage floors of §19.5: CI does not publish a coverage report.

## Open items

| Item | Owner |
|---|---|
| Signed tag for the release (§32.2) | author |
