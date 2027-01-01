<?php

declare(strict_types=1);

namespace Flex\Operations\Laravel;

use Flex\Foundation\Config\Laravel\Configuration;
use Flex\Operations\Data\SchemaOptions;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\DatabaseManager;
use Override;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Packman\Foundation\Contracts\PackageRegistrar;

/** Binds the explicit budget and tenant schema identities. */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final class ApiSchemaBindingsRegistrar implements PackageRegistrar
{
    #[Override]
    public function register(Application $app): void
    {
        Configuration::bind($app, 'flex-operations.schema', SchemaOptions::class, SchemaOptions::fromArray(...));
        $app->scoped(ApiSchemaConnections::class, static fn (Application $app): ApiSchemaConnections => ApiSchemaConnections::connect(
            schema: $app->make(SchemaOptions::class),
            database: $app->make(DatabaseManager::class),
        ));
    }

    #[Override]
    public function boot(Application $app): void {}
}
