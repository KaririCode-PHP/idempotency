<?php

declare(strict_types=1);

namespace KaririCode\Idempotency\Tests\Support;

use Override;
use PDO;
use PDOException;

/** A connection that the server dropped before the rollback. */
final class LostConnection extends PDO
{
    #[Override]
    public function rollBack(): bool
    {
        throw new PDOException('the connection was lost');
    }
}
