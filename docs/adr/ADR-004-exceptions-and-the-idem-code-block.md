# ADR-004 — Exceptions and the IDEM Code Block

**Status:** Accepted (1.0.0)
**Date:** 2026-12-18

## Context

KaririCode Specification 4.8.1 §8.4 identifies a failure by its
kariricode/contract family plus a code, from a block the registry of
kariricode/exception gives each component, and gives each code its own
final class, built by named constructors whose messages state the rule and
never repeat a value they were given (E-047, E-073). The family decides how
an edge answers: Protocol 400, Configuration and Runtime 500 in
kariricode/http's ProblemDetails.

## Decision

- The package claims block 5500–5599, prefix IDEM, the lowest free block of
  100 codes in CODE-BLOCKS.md, laid out by area: a key out of its format
  5500–5519, a claim used out of turn 5520–5539, the store 5540–5569, a
  setting of the package 5570–5599.
- 1.0.0 throws five codes, each a final class on its family base, built by
  named constructors, implementing `Exception\IdempotencyException`:

  | Code | Class | Family |
  |---|---|---|
  | 5500 | `InvalidKeyException` | Protocol: the client fixes the key |
  | 5520 | `ClaimNotAcquiredException` | Configuration: the code that drives the claim is wrong |
  | 5521 | `TransactionBoundaryException` | Configuration: the code puts a key and its effect on two sides of a transaction (ADR-006) |
  | 5540 | `StoreUnavailableException` | Runtime: the store did not answer, or answered wrong |
  | 5541 | `CorruptRecordException` | Runtime: a record another program or version wrote |
  | 5570 | `InvalidSettingException` | Configuration: a setting out of its rules |

- The HTTP edge answers the client's mistakes itself (ADR-003): 5500 reaches
  a caller of the core API, not an HTTP client.
- A failure of the store keeps its cause as the previous exception; its
  message never repeats what the server said.

## Consequences

### Positive

- `catch (IdempotencyException $e)` catches every failure of the package,
  and the edge answers each family as Specification ADR-001 says.

### Negative

- The registry test reads the claim from the installed kariricode/exception:
  the package requires ^2.2.2, the first release that carries it.

## Alternatives Considered

- **One exception per family.** Rejected by §8.4: one final class per code.
- **Validation for a key out of its format.** Rejected: the key is a field
  of the protocol, and the draft answers a malformed one with 400, which is
  the Protocol family's status.

## References

- KaririCode Specification 4.8.1 §8.4, E-047, E-073; Specification ADR-001.
- kariricode/exception, CODE-BLOCKS.md (rules 1–5).
- ADR-002, ADR-003.
