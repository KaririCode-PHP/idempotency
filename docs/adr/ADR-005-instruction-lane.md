# ADR-005 — An Instruction Lane for the Request Path

**Status:** Accepted (1.0.0)
**Date:** 2026-12-18

## Context

The middleware runs on every guarded request of an API: it parses the
field, checks the key, fingerprints the body, claims the key and keeps or
replays a response. Specification 4.8.1 §13.4 (E-078) keeps the speed of
such a path with instruction lanes: a workload whose instructions Valgrind
counts, compared with a committed baseline within a tolerance, which a
wall clock cannot do on shared runners.

## Decision

- One lane, `idempotency-http` (`tools/quality/lane-http.php`): a pass
  serves 100 POST requests through `IdempotencyMiddleware` over an
  `InMemoryStore`, 50 with a new key, which run the handler and keep a 201
  with a JSON body, and 50 that repeat one of them and are replayed. The
  workload checks its own totals, so a lane that stops doing the work fails.
  The PSR-17 factory is supplied by KaririCode HTTP. Counts taken before the
  factory change are historical and cannot be used to compare this workload.
- `devkit.php` declares it in the opcache and JIT modes with a tolerance of
  1%; `tools/quality/devkit-instructions.json` holds the baseline, recorded
  on PHP 8.4.29. `composer perf-cachegrind` runs it where Valgrind is.

## Consequences

### Positive

- A change that slows the request path by more than 1% fails the lane, on
  any machine, whatever its load.

### Negative

- The memory store stands for the store: the round trip to Redis, which
  dominates a real request, is outside the lane.
- The baseline is per PHP version; a new patch of PHP records it again.

## Alternatives Considered

- **A lane over Redis.** Rejected: the network round trip varies more than
  the 1% tolerance, and it is the server's time, not the package's.

## References

- KaririCode Specification 4.8.1 §13.4, E-078.
- KaririCode Devkit 1.9.0, `perf:cachegrind`.
- ADR-002, ADR-003.
