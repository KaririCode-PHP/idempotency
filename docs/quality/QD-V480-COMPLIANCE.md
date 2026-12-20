# QD-V480-COMPLIANCE: kariricode/idempotency

Quality record against KaririCode Specification 4.8.1 (§29.4), written from
measured runs: the CI run of `main` at `e25dad95ef1c913e8e08fa5d334809474cd50bb0`
(2026-12-18), [run 50324756357](https://github.com/KaririCode-PHP/idempotency/actions/runs/50324756357), on PHP 8.4.29 with
KaririCode Devkit 1.9.0 (`kcode.phar`, SHA-256
`a60e91f4e53086d371afae19967cfca9de83092665de304c2cfe7f8d24176d4b`) and the
tools locked in `devkit.lock`. The component version is 1.0.0, released from this revision.

**Status: PASS** — every §29.1 check that applies ran and passed.

**Standards:** Specification 4.8.1; ARFA 1.3 level 1; ASVS 5.0 level 1 (`composer.json`, `extra.kariricode`).

## Gates (§29.1)

| Check | Command | Budget | Measured | Result |
|---|---|---|---|---|
| Code style | `composer cs-check` | 0 files to fix, @PER-CS3x0 | Found 0 of 40 files to fix | pass |
| Static analysis | `composer phpstan` | level max, 0 errors, no baseline | no errors | pass |
| Type coverage | `composer psalm` | error level 1, 0 errors, no baseline | no errors | pass |
| Complexity | `composer complexity` | §13 budgets | 80 methods within the §13 budgets of the Specification 4.8.0; 0 accepted breaches | pass |
| Algorithmic cost | `kcode perf:audit` | 0 findings outside the baseline | 21 file(s) in 32 ms, 0 finding(s), 0 accepted by the baseline | pass |
| Instruction counts | `composer perf-cachegrind` | every lane within 1% of the baseline (§13.4) | idempotency-http 19,228,382 (opcache) and 33,476,312 (jit) instructions per steady pass, the baseline this release records, PHP 8.4.29, with `opcache.file_update_protection=0`; a pass serves 100 requests through `IdempotencyMiddleware` over an `InMemoryStore`: 50 with a new key, which run the handler, and 50 that repeat one of them and get it replayed (local run; ADR-005) | pass |
| Tests | `composer test` | every suite passes, none skipped; failOn* set | 246 tests, 713 assertions (unit, the Redis integration suite against Redis 7.4, and conformance); none skipped | pass |
| Mutation | `composer mutation` | MSI and covered MSI ≥ 80% | covered-code MSI 100%, mutation code coverage 100%, 0 escaped (360 mutants) | pass |
| Security | `composer security` | no advisory; secret scan clean | no advisory, secret-scan: 0 finding(s) | pass |
| Specification | `kcode spec:check` | 0 failed | passed (7 passed, 1 warning(s), 0 failed, 0 incomplete) | pass |
| Examples (§17.3) | `kcode docs:examples:run` | 0 failed | 4 examples: 3 passed, 0 failed, 1 illustrative not run. | pass |
| SBOM | `composer sbom` | a CycloneDX 1.5 document | 117 components (7 runtime, 1 development, 112 toolchain), 0 unresolved requirements | pass |

PHPStan and Psalm run without a baseline, and the complexity baseline
(`tools/complexity-baseline.json`) and the `perf:audit` baseline are empty.
Mutation testing runs over the unit and integration suites. No mutant
escapes: the ones that escaped while the suite was written pointed at
missing cases (the bounds of a time to live, a script the server no longer
holds, replies of Redis that do not read, the default prefix and methods,
a nested JSON failure kept as the previous one), which were added, or at a
flag and a cast that changed nothing, which were removed.

The instruction baseline committed with the pull request (OPcache
19,234,528, JIT 30,681,037) does not reproduce on its own revision with
this build: `cd0e634` counts 19,227,358 and 33,482,606 today, with
kariricode/exception 2.2.1 or 2.2.2. This record refreshes
`tools/quality/devkit-instructions.json` from the release, so later changes
are measured against the code that ships.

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

## Lowest dependencies

The job `lowest` of the same run resolves kariricode/exception 2.2.2,
kariricode/contract 2.14.1 and the lowest releases of the PSR interfaces
that install there, and runs the suites on PHP 8.5.14 against Redis 5.0.14, the
minimum the README documents: 246 tests, 713 assertions.

## Reproduction

CI repeats every row above on each push to `main` and on pull requests
([run 50324756357](https://github.com/KaririCode-PHP/idempotency/actions/runs/50324756357)), with the Redis integration suite against
Redis 7.4 (gates) and Redis 5.0 (lowest), except the instruction counts,
which need Valgrind and the PHP build of the baseline: `composer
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
| The package on Packagist, so that `composer require kariricode/idempotency` resolves | author |

## Development follow-up: KaririCode HTTP

The request workload now uses `KaririCode\Http\Core\Factory\HttpFactory`.
This changes the measured HTTP implementation, not the Idempotency runtime API.
A same-environment comparison on PHP 8.4.29, Valgrind 3.24.0 and DevKit 1.9.0
kept the same 100-request workload and devkit configuration. The control used
the lock at `1bffcf0` (Nyholm 1.8.3); the candidate used KaririCode HTTP 6.1.1.

| Mode | Control instructions | Candidate instructions | Change |
|---|---:|---:|---:|
| OPcache | 19,366,239 | 18,421,973 | -4.88% |
| JIT | 33,577,742 | 24,212,448 | -27.89% |

These are instructions per steady pass, not elapsed latency or an ORM/Redis
benchmark. All four measurements had zero GC runs. The existing 1% tolerance
is unchanged. The release report above remains historical.
