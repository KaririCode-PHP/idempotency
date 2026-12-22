<?php

declare(strict_types=1);

namespace KaririCode\Idempotency\Tests\Support;

use Override;
use PDO;

/** A connection in silent mode, whose rollback only answers that it did not happen. */
final class SilentConnection extends PDO
{
    #[Override]
    public function rollBack(): bool
    {
        return false;
    }
}
