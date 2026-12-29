<?php

declare(strict_types=1);

namespace Packman\Schema\Internal\Migration;

use Closure;
use Illuminate\Database\Connection;
use Packman\Attributes\Internal;
use Packman\Schema\Contracts\Migration\ModuleMigrationBoundary;

/**
 * Default transactional fallback boundary for standalone code-plugin packages declaring
 * module-lifecycle schema sets without `packman-modules` installed.
 */
#[Internal]
final readonly class FallbackModuleMigrationBoundary implements ModuleMigrationBoundary
{
    public function run(Connection $connection, string $connectionName, array $owners, Closure $run): void
    {
        $connection->transaction($run);
    }
}
