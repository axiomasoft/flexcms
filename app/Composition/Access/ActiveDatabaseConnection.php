<?php

declare(strict_types=1);

namespace App\Composition\Access;

use AzGuard\Storage\Contracts\ConnectionResolverInterface;
use Illuminate\Database\DatabaseManager;

/**
 * Resolve on each new session. The migrator selects a target connection and the runtime
 * may then replace it with a restricted login. Retaining the boot connection would bypass both.
 */
final readonly class ActiveDatabaseConnection implements ConnectionResolverInterface
{
    public function __construct(private DatabaseManager $database) {}

    public function connectionName(): string
    {
        return $this->database->getDefaultConnection();
    }
}
