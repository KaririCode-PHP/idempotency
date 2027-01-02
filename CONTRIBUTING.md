# Contributing

## Gates

```bash
composer install     # from composer.lock: runtime contracts and KaririCode HTTP for the tests
kcode init           # install the toolchain pinned in devkit.php into .kcode/
composer check       # cs-check, phpstan (max), psalm (1), complexity, perf-audit, the suites, mutation
composer security    # audit of the runtime and the toolchain, secret scan, fail-closed suite
kcode test --group=fail-closed   # that suite alone: the tests where a fault or hostile input must end in a refusal (§24.2)
composer sbom        # CycloneDX 1.5 SBOM
kcode assure --profile=fast   # while working: style, analysis, complexity, loop audit
```

[KaririCode Devkit](https://github.com/KaririCode-PHP/devkit) (`kcode`) installs the tools and runs this repository's configs. Install once, on PHP 8.4, the release that `.github/workflows/ci.yml` pins by version and SHA-256. Mutation testing needs pcov or Xdebug. `kcode assure --plan` prints the controls `devkit.php` selects for `kcode assure`.

The integration suite runs `RedisStore` against a Redis server at `REDIS_HOST` and `REDIS_PORT` (127.0.0.1:6379 when unset), with ext-redis; it is skipped without them, and CI runs it against Redis 7.4 and 5.0. `PdoStore` runs against SQLite, and against the PostgreSQL and the MySQL or MariaDB whose DSNs are in `IDEMPOTENCY_PGSQL` and `IDEMPOTENCY_MYSQL`; CI has PostgreSQL 17 and 16, MySQL 8.4, and MariaDB 10.11 and 11.8. `composer perf-cachegrind` counts the instructions of the lane `idempotency-http` and needs Valgrind.

## Code rules (KaririCode Specification 4.11.0)

- **Files.** `declare(strict_types=1)`, one type per file, PSR-4, PER Coding Style.
- **Type docblocks.** Each states the domain role, its preconditions, thread-safety and side effects, a usage example and references (§17), and one tier of §32.3. The conformance suite checks the markers.
- **Prohibited.** Zero-argument getters, setters, `toArray()`/`fromArray()`, magic methods, static state, inheritance other than an exception's family base, error suppression with `@`, patterns anchored with `$`, positional arguments in a call of three or more.
- **Immutability.** Every class is final and readonly, but the exceptions and `InMemoryStore`, whose state is what it is for (ADR-002).
- **No HTTP in the core.** PSR-7, PSR-15 and PSR-17 are imported only under `Integration/Http`; the claims and the stores know no transport (ADR-001).
- **Atomic steps.** A store implements claim, complete and release each as one atomic step, and changes a key only while it holds the pending entry of the same token (ADR-002).
- **Exceptions.** Thrown only through named constructors, with a code of `IdempotencyCode`; a new code takes the next free number of its range (ADR-004). A message never repeats a value it was given.
- **Complexity.** Cyclomatic ≤ 10, cognitive ≤ 15, nesting ≤ 3, parameters ≤ 4 (§13). `tools/complexity-baseline.json` lists accepted breaches with their reasons; it may only shrink.
- **Tests.** Every bug fix ships with a test that fails without it.

## Decisions and releases

- **ADRs** go in `docs/adr/` with Status, Date, and the sections Context, Decision, Consequences, Alternatives Considered and References, in that order.
- **Commits** follow Conventional Commits.
- **Releases** follow Semantic Versioning. Tags should be signed (`git tag -s`).
