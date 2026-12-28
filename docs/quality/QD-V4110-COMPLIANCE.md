# QD-V4110-COMPLIANCE: kariricode/idempotency

Quality record of version 1.1.2 against KaririCode Specification 4.11.0 (§29.4).
The gates ran on 2026-12-28 on revision [`0d4ec73cc`](https://github.com/KaririCode-PHP/idempotency/commit/0d4ec73cc72a53f2bcb64e47234a7a532a2c5ac4),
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
| Instruction counts | `composer perf-cachegrind` | each lane within 1% of its baseline (§13.4) | idempotency-http: 17,848,735 opcache (-3.12%), 15,136,698 jit (-37.49%) instructions per steady pass | pass |
| Unit tests | `composer test` | every suite passes; no failure, warning, deprecation or risky test | 411 tests, 1,680 assertions | pass |
| Coverage | `kcode test --coverage` | §19.5: 90% of the domain, 80% overall | lines: 99.18% (362 of 365), domain 99.09% (218 of 220); branches: 95.91% (446 of 465), domain 96.32% (262 of 272) | pass |
| Mutation | `composer mutation` | MSI and covered-code MSI at least 80% (§19.4) | covered-code MSI 99%, 561 mutants, 2 not detected | pass |
| Conformance | `composer test-conformance` | the rules of §29.2 pass | 35 tests, 229 assertions, part of the suite above | pass |
| Type coverage | `composer psalm` | error level 1, no error, no baseline | no error | pass |
| Security | `composer security` | no advisory, no secret, the fail-closed suite passes (§24) | no advisory in the project and toolchain locks, 0 secrets, 152 fail-closed tests | pass |
| Specification | `kcode spec:check` | nothing failed | 8 checks passed, 0 warnings | pass |
| Examples (§17.3) | `kcode docs:examples:run` | every example that is not illustrative runs | 24 run, 3 illustrative | pass |

## Reproduction

[CI run 52354037658](https://github.com/KaririCode-PHP/idempotency/actions/runs/52354037658) ran every check above except coverage and the instruction counts,
which CI does not repeat. Coverage ran on the same revision in a container without network, with PCOV for lines and Xdebug for branches, PHP 8.4.27: `kcode test --coverage`, and PHPUnit with `--path-coverage`.
The instruction counts ran in a container without network, with Valgrind 3.24.0 and PHP 8.4.29, the build of the baseline.

## Not automated

An independent reviewer decided these gates on 2026-12-28, on revision
`0d4ec73cc72a53f2bcb64e47234a7a532a2c5ac4`. The reviewer is an AI agent (Claude) that wrote
none of the changes. Another such agent had reviewed the library in depth before.

| Gate | Decision | What it rests on |
|---|---|---|
| G2, the content: C1–C5 of §17.1, the README rules of §17.2, and whether each document serves its kind (§17.6) | Accepted | The earlier review checked the documentation against the code and asked for three corrections about multipart forms; all three are in place and agree with the code. This review read every line changed since then, the 1.1.2 CHANGELOG section and the opening and limits of the README; three places that still named version 1.1.1 are corrected. |
| G3: a manual review for P0 issues | Accepted, no P0 | No critical defect was found, and no source file changed since the earlier review, which compared 291,679 generated forms without two different ones that looked the same. This review ran its form probe again: another form under the same key gets 422, except when the form was parsed into an object, as documented. |
| G4: the declared levels have evidence | Accepted | The declared levels, ARFA 1.3 level 1 and ASVS 5.0 level 1, are the same in composer.json, the README, SECURITY.md and SPEC-001. The ASVS map was accepted by the earlier review and has not changed; this review checked the remediation targets added for V15.1.1. |

The decision covers the commits after that revision as well: they add 3 corrections of documents in the reviewer's own words and this record,
and change nothing else.

The reviews did not run PostgreSQL, MySQL, MariaDB or Redis; the integration tests in CI do. A multipart form that something parsed into an object before the middleware counts by its Content-Type only: give a fingerprint closure in that case. On databases other than MySQL and MariaDB, another request can take a key when a transaction ends under its work and the work goes on. The package still needs kariricode/exception 2.x.
