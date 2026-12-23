<?php

declare(strict_types=1);

use KaririCode\Idempotency\Core\Idempotency;
use KaririCode\Idempotency\Core\Store\PdoStore;
use KaririCode\Idempotency\ValueObject\IdempotencyKey;

// The same request in another process, and the other half of a deadlock: it
// holds most of the stock, and asks for the key that the first one holds. It
// changed more rows, so InnoDB ends the first one.

require dirname(__DIR__, 2) . '/vendor/autoload.php';

[, $dsn, $user, $table, $key, $fingerprint, $scope] = $argv;

$pdo = new PDO($dsn, $user);
$store = new PdoStore($pdo, $table);

echo $store->transactional(static function () use ($pdo, $store, $table, $key, $fingerprint, $scope): string {
    $pdo->exec("UPDATE {$table}_stock SET taken = taken + 1 WHERE id >= 2");
    echo "holds\n";
    fgets(STDIN);
    $idempotency = new Idempotency($store);
    $claim = $idempotency->begin(new IdempotencyKey($key), $fingerprint, $scope);
    $pdo->exec("INSERT INTO {$table}_books (title) VALUES ('Iracema')");

    return $idempotency->complete($claim, 'the book of the rival') ? $claim->outcome->name : 'not kept';
});
