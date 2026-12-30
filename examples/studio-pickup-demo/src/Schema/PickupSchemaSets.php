<?php

declare(strict_types=1);

namespace Examples\PickupDemo\Schema;

use Examples\PickupDemo\PickupModule;
use Packman\Schema\Contracts\Migration\SchemaSetProvider;
use Packman\Schema\Data\Migration\SchemaSet;
use Packman\Schema\Enums\SchemaLifecycle;
use Packman\Schema\Enums\SchemaScope;

final readonly class PickupSchemaSets implements SchemaSetProvider
{
    private string $migrationsPath;

    public function __construct(
        ?string $migrationsPath = null,
        private int $version = 2,
        private string $package = PickupModule::PACKAGE,
    ) {
        $this->migrationsPath = $migrationsPath ?? dirname(__DIR__, 2).'/database/migrations/tenant';
    }

    /** @return list<SchemaSet> */
    public function sets(): array
    {
        return [
            new SchemaSet(
                package: $this->package,
                name: 'tenant',
                scope: SchemaScope::Tenant,
                path: $this->migrationsPath,
                version: $this->version,
                drivers: ['pgsql'],
                lifecycle: SchemaLifecycle::Module,
                prerequisiteSets: ['axiomasoft/packman-modules:tenant'],
            ),
        ];
    }
}
