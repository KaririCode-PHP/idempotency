<?php

declare(strict_types=1);

namespace KaririCode\Idempotency\Tests\Support;

use Override;
use PDO;

/** A connection to a pooler, whose statements another process of the server runs. */
final class PooledConnection extends PDO
{
    #[Override]
    public function getAttribute(int $attribute): mixed
    {
        return $attribute === PDO::ATTR_SERVER_INFO ? 'PID: 1; Client Encoding: UTF8' : parent::getAttribute($attribute);
    }
}
