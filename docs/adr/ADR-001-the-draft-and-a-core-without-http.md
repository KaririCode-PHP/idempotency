# ADR-001 — The Idempotency-Key Draft, and a Core Without HTTP

**Status:** Accepted (1.0.0)
**Date:** 2026-12-18

## Context

POST and PATCH are not idempotent (RFC 9110 §9.2.2): a client that sends
one again after a timeout, because it cannot tell whether the first got
through, may create the order twice or charge the card twice. Payment APIs
solved this each their own way, Stripe, Adyen, PayPal and Square with a key
the client sends; the IETF HTTPAPI working group writes it down as the
`Idempotency-Key` request field, draft-ietf-httpapi-idempotency-key-header,
whose revision -09 of 21 November 2026 is the one this package follows:

- the field is an Item Structured Field whose value MUST be a String
  (RFC 9651);
- keys MUST be unique and MUST NOT be reused with another payload; a UUID or
  a similar random identifier is RECOMMENDED; the format is the API's, which
  should publish it and check every key against it (§2.2, §5);
- a resource MAY expire keys and fingerprint payloads, and documents both
  (§2.3, §2.4);
- the first request runs; a retry after it completed gets the result
  consistent with it; a retry while it is in flight is a conflict (§2.6);
- a missing key on an operation that requires one SHOULD be 400, a key
  reused with another payload 422, and a request still in flight 409, as
  problem details or with a Link to the documentation (§2.7).

The ecosystem had nothing for it: kariricode/rest-api answers the
conventions of a REST API, kariricode/rate-limiter limits how often a client
calls, and neither keeps a client's retry from running twice.

## Decision

- A new package, kariricode/idempotency, follows draft -09 as written.
- The core knows no HTTP (ARFA 1.3 P4): `Core\Idempotency` claims a key for
  a request with its fingerprint and answers Acquired, Replayed, Outstanding
  or Mismatched (`Enum\Outcome`); the caller runs the request and completes
  the claim with a payload, a string, or abandons it. A queue consumer uses
  it with the message id as the key; the HTTP middleware (ADR-003) is one
  caller of it.
- `ValueObject\KeyFormat` is the format an API publishes: 16 to 255
  characters of the unreserved set of RFC 3986 by default, narrower lengths
  on demand, or a UUID only. `ValueObject\IdempotencyKey` is checked against
  it when built, so a key out of the format never reaches the store.
- A key lives in a scope, such as the authenticated client or the tenant,
  and the store sees a SHA-256 of the scope and the key: the composite
  lookup key the draft recommends against data leaks (§5), and no key or
  scope in the store's clear text.
- The fingerprint is the caller's string; another fingerprint under a key is
  Mismatched before anything else, whatever became of the first request.

## Consequences

### Positive

- A retried POST or PATCH runs once, over HTTP or over a queue, with the
  statuses the draft asks for.
- The claims and the stores are tested without HTTP, and another transport
  needs no change of the core.

### Negative

- The draft is not an RFC yet; a later revision that changes a status or a
  rule is a change of this package.
- A request that runs longer than the lock of its key can run twice: the
  lock is the longest the operation takes (ADR-002).

## Alternatives Considered

- **An attribute on the controller, or a feature of kariricode/rest-api.**
  Rejected: idempotency belongs to the operation, not to the format of its
  answer, and a queue consumer needs it too.
- **Keys of any format.** Rejected: the draft names short or guessed keys as
  the way one client reaches another's stored response, and asks for a
  published format checked on every request.

## References

- J. Jena, S. Dalal, *The Idempotency-Key HTTP Header Field*,
  draft-ietf-httpapi-idempotency-key-header-09, 21 November 2026, §2–§5.
- RFC 9110 §9.2.2; RFC 9651 §3.3.3; RFC 3986 §2.3; RFC 9562 §4.
- ARFA 1.3 P4.
- ADR-002, ADR-003.
