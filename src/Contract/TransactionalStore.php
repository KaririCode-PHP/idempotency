<?php

declare(strict_types=1);

namespace KaririCode\Idempotency\Contract;

use KaririCode\Idempotency\Exception\IdempotencyException;
use KaririCode\Idempotency\ValueObject\Entry;

// ── Contract: TransactionalStore ─────────────────────────────────────
// A store whose keys commit with the effect, and end with no time.
// ─────────────────────────────────────────────────────────────────────

/**
 * A store in the database that the effect changes, whose claim, effect and
 * result commit together. claim() runs in the transaction of the effect, and
 * release() outside one. A key does not end with its lock: a request that was
 * cut off stays under it, and any process that knows the key and the request
 * can find it again, through Idempotency::recover(), and settle it. A store
 * outside that database gives its keys back when the lock ends, and does not
 * implement this.
 *
 * Preconditions: those of IdempotencyStore; a pending entry whose lock ended
 * is returned as an interrupted one.
 *
 * Thread-safety: that of the store.
 *
 * Side effects: held() reads the store and writes nothing.
 *
 * Example:
 *
 * ```php
 * use KaririCode\Idempotency\Core\Store\PdoStore;
 * use KaririCode\Idempotency\ValueObject\Entry;
 *
 * $pdo = new PDO('sqlite::memory:');
 * $pdo->exec(PdoStore::createTable('sqlite'));
 * $store = new PdoStore($pdo);
 * $pending = new Entry(token: str_repeat('a1', 16), fingerprint: 'order-991');
 *
 * // the claim commits together with whatever the work writes
 * $store->transactional(fn () => $store->claim('pay-991', $pending, lockSeconds: 60));
 *
 * assert($store->held('pay-991')?->fingerprint === 'order-991');
 * assert($store->held('pay-992') === null);   // nothing holds the key
 * ```
 *
 * References: ASVS 5.0 V2.3.3; ADR-006.
 *
 * @api
 */
interface TransactionalStore extends IdempotencyStore
{
    /**
     * What holds $key, or null when nothing does.
     *
     * @throws IdempotencyException 5540 for a store that could not be reached or answered wrong, 5541 for an entry that does not read
     *
     * @phpstan-impure
     */
    public function held(string $key): ?Entry;
}
