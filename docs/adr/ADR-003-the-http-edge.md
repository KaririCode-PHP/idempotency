# ADR-003 — The HTTP Edge: the Field, the Answers and What Is Kept

**Status:** Accepted (1.0.0)
**Date:** 2026-12-18

## Context

Over HTTP the key travels in the `Idempotency-Key` field, an Item Structured
Field holding a String (RFC 9651), and the draft gives the answers: 400 for
a key missing where it is required, 422 for a key reused with another
request, 409 for a request still in flight, with a link to the
documentation. Three more choices are left to the API: which requests a key
guards, how a request is fingerprinted, and which responses a retry gets
again.

## Decision

- `Integration\Http\IdempotencyMiddleware` (PSR-15) guards the methods it is
  given, POST and PATCH by default, compared case sensitively as RFC 9110
  says. A request of another method runs as it is.
- The field is parsed by RFC 9651 (`Integration\Http\KeyField`): spaces
  around the String, its escapes, and parameters after it, parsed by their
  grammar and ignored. Another bare item, several values joined with a
  comma, or a key out of the format is 400. A missing field is 400 when the
  middleware requires one, its default, and the request runs as it is when
  it does not.
- The fingerprint is a SHA-256 of the method, the path, the query, the
  Content-Type and the body, so a key reused for another operation is 422
  too; an application may give its own, such as selected fields of the body
  (draft §2.4).
- The scope is a closure of the request the application gives, required:
  the authenticated principal or the tenant, so one client never receives a
  response kept for another.
- A response below 500 is kept, but 408, 409, 425 and 429, which ask the
  client to try again; another response, and an exception of the handler,
  releases the key, so a retry runs the request again. A failure of the
  store while the key is released is chained to the handler's failure, which
  goes on.
- A kept response is replayed with its status, reason phrase, fields and
  body, byte for byte (`Integration\Http\ResponseRecord`), but the
  hop-by-hop fields of RFC 9110 §7.6.1, `Set-Cookie` and `Date`.
- The middleware writes the three answers itself, as RFC 9457 problem
  details in English (`Content-Language: en`): type `about:blank`, the title
  RFC 9110 gives the status, the rule in `detail`, and
  `Link: <documentation>; rel="describedby"` when the application names the
  page that documents its keys. It throws only what it cannot answer: a
  store that fails (5540, 5541).

## Consequences

### Positive

- The answers are the draft's, with or without kariricode/http's error
  boundary, and a client learns where the keys are documented.
- A retry of a failed request runs again, and a retry of a request that
  succeeded never does.

### Negative

- The whole body of a guarded request and of its response is read into
  memory, and the response is kept as long as its key lives.
- A handler whose work is not transactional and fails half way leaves that
  half done when the retry runs.

## Alternatives Considered

- **Throwing coded exceptions for the three answers**, encoded by the error
  boundary. Rejected: the draft asks for a link to the documentation, which
  an exception cannot carry, and the answers would depend on a boundary
  being there.
- **Keeping every response, 5xx included.** Rejected: a retry after a
  failure of the server would get the failure back for the whole life of
  the key, with no way to succeed but a new key.
- **A problem type per answer.** Left for later: the draft's examples use
  one documentation page, and `about:blank` with the title of the status
  keeps RFC 9457's rule that a title does not change between occurrences.

## References

- draft-ietf-httpapi-idempotency-key-header-09 §2.1, §2.4, §2.6, §2.7, §5.
- RFC 9651 §3.3, §4.2; RFC 9457 §3, §4.2.1; RFC 9110 §7.6.1, §9.2.2,
  §15.5.10, §15.5.21; RFC 6265 §4.1; PSR-15; PSR-17.
- ADR-001, ADR-002.
