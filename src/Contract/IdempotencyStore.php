<?php

declare(strict_types=1);

namespace KaririCode\Idempotency\Contract;

use KaririCode\Idempotency\Exception\IdempotencyException;
use KaririCode\Idempotency\ValueObject\Entry;

// ── Contract: IdempotencyStore ───────────────────────────────────────
// Where keys are claimed, completed and released, each step atomic.
// ─────────────────────────────────────────────────────────────────────

/**
 * The port of the keys: a place every node of the application shares,
 * where a key is claimed by one request at a time. Each method is one
 * atomic step, so two requests with one key never both run: claim() reads
 * the key and, when nothing holds it, writes the pending entry, in one
 * step; complete() and release() change the key only while it still holds
 * the pending entry of the same token. A pending entry expires after its
 * lock, so a node that died gives its keys back; a completed one after its
 * time to live. A TransactionalStore gives neither back: after its lock it
 * returns an interrupted entry, and after its time to live one without result.
 *
 * The parameter names are part of the contract: the library calls these
 * methods with named arguments, so an implementation keeps the names, or PHP
 * fails the call with "Unknown named parameter".
 *
 * Preconditions: keys are the hashes Idempotency derives, at most 64
 * characters; seconds are 1 or more.
 *
 * Thread-safety: an implementation is safe to share between the requests
 * of a node as far as its connection is.
 *
 * Side effects: writes and deletes the keys of the store.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Idempotency\Core\Store\InMemoryStore;
 * use KaririCode\Idempotency\ValueObject\Entry;
 *
 * $store = new InMemoryStore();
 * $pending = new Entry(token: str_repeat('a1', 16), fingerprint: 'order-991');
 *
 * assert($store->claim('pay-991', $pending, lockSeconds: 60) === null);   // the key is ours
 * assert($store->claim('pay-991', $pending, lockSeconds: 60) == $pending); // someone holds it
 *
 * assert($store->complete('pay-991', $pending->completedWith('receipt-17'), ttlSeconds: 86400));
 * assert($store->claim('pay-991', $pending, lockSeconds: 60)?->payload === 'receipt-17');
 * ```
 *
 * References: draft-ietf-httpapi-idempotency-key-header-09 §2.3, §2.6;
 * ASVS 5.0 V15.4.2; ADR-002, ADR-006.
 *
 * @api
 */
interface IdempotencyStore
{
    /**
     * Writes $pending under $key for $lockSeconds when nothing holds the
     * key, and returns null; otherwise returns the entry that holds it,
     * pending or completed, and writes nothing.
     *
     * @throws IdempotencyException 5540 for a store that could not be reached or answered wrong, 5541 for an entry that does not read
     *
     * @phpstan-impure
     */
    public function claim(string $key, Entry $pending, int $lockSeconds): ?Entry;

    /**
     * Replaces the pending entry of $completed's token under $key with
     * $completed, to live $ttlSeconds; false when the key no longer holds
     * that pending entry, and nothing is written.
     *
     * @throws IdempotencyException 5540 for a store that could not be reached or answered wrong
     *
     * @phpstan-impure
     */
    public function complete(string $key, Entry $completed, int $ttlSeconds): bool;

    /**
     * Removes $pending from $key, so the request can run again; false when
     * the key no longer holds it, and nothing is removed.
     *
     * @throws IdempotencyException 5540 for a store that could not be reached or answered wrong
     *
     * @phpstan-impure
     */
    public function release(string $key, Entry $pending): bool;
}
