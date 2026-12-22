<?php

declare(strict_types=1);

// A request that commits its key before an effect outside the database, and
// dies there: SIGKILL runs no finally, no destructor and no shutdown function.
// What the claim held in memory is gone with this process.

use KaririCode\Idempotency\Core\Idempotency;
use KaririCode\Idempotency\Core\Store\PdoStore;
use KaririCode\Idempotency\ValueObject\IdempotencyKey;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

[, $dsn, $user, $table, $key, $fingerprint, $scope] = $argv;

$store = new PdoStore(new PDO($dsn, $user), $table);
$claim = $store->transactional(static fn() => new Idempotency($store, lockSeconds: 60)->begin(new IdempotencyKey($key), $fingerprint, $scope));

echo $claim->outcome->name;
posix_kill(posix_getpid(), 9);
