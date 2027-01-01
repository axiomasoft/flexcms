<?php

declare(strict_types=1);

namespace Packman\Modules\Internal\Schema;

use Packman\Attributes\Internal;
use Packman\Schema\Contracts\Migration\SchemaSetProvider;
use Packman\Schema\Data\Migration\SchemaSet;
use Packman\Schema\Enums\SchemaLifecycle;
use Packman\Schema\Enums\SchemaScope;

/**
 * Central ownership survives a tenant purge even when both scopes share a database.
 *
 * @internal
 */
#[Internal]
final readonly class ModulesSchemaSets implements SchemaSetProvider
{
    /** @return list<SchemaSet> */
    public function sets(): array
    {
        return [
            new SchemaSet(
                package: 'axiomasoft/packman-modules',
                name: 'central',
                scope: SchemaScope::Central,
                path: dirname(__DIR__, 3).'/database/migrations/central',
                version: 1,
                drivers: ['pgsql'],
                lifecycle: SchemaLifecycle::Platform,
            ),
            new SchemaSet(
                package: 'axiomasoft/packman-modules',
                name: 'tenant',
                scope: SchemaScope::Tenant,
                path: dirname(__DIR__, 3).'/database/migrations/tenant',
                version: 1,
                drivers: ['pgsql'],
                lifecycle: SchemaLifecycle::Platform,
            ),
        ];
    }
}
