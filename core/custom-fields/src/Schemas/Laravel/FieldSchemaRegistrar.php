<?php

declare(strict_types=1);

namespace Flex\CustomFields\Schemas\Laravel;

use Flex\CustomFields\Internal\CustomFieldsOptions;
use Flex\CustomFields\Schemas\Contracts\DeclaredFields;
use Flex\CustomFields\Schemas\Contracts\FieldCatalogue;
use Flex\CustomFields\Schemas\Contracts\FieldMetadata;
use Flex\CustomFields\Schemas\Contracts\FieldProjectionCatalogue;
use Flex\CustomFields\Schemas\Contracts\FieldSchemaDependencies;
use Flex\CustomFields\Schemas\Contracts\FieldSchemas;
use Flex\CustomFields\Schemas\Contracts\SchemaHeads;
use Flex\CustomFields\Schemas\Internal\DatabaseFieldCatalogue;
use Flex\CustomFields\Schemas\Internal\DatabaseFieldProjectionCatalogue;
use Flex\CustomFields\Schemas\Internal\DatabaseFieldSchemas;
use Flex\CustomFields\Schemas\Internal\DatabaseSchemaHeads;
use Flex\CustomFields\Schemas\Internal\DeclaredSchema;
use Flex\CustomFields\Schemas\Internal\DirectDdlRoute;
use Flex\CustomFields\Schemas\Internal\FieldMetadataReader;
use Flex\CustomFields\Schemas\Internal\FieldModuleReferences;
use Flex\CustomFields\Schemas\Internal\SchemaJournal;
use Flex\CustomFields\Schemas\Internal\SchemaReferences;
use Flex\CustomFields\Schemas\Internal\SchemaSteps;
use Flex\CustomFields\Schemas\Internal\SchemaWorker;
use Flex\CustomFields\Types\Contracts\FieldTypes;
use Flex\Foundation\Context\Contracts\AccountConnectionResolver;
use Flex\Foundation\Context\Contracts\CurrentWorkScope;
use Flex\Foundation\Context\Contracts\DataScopeFactory;
use Flex\Foundation\Context\Contracts\StoredWorkRunner;
use Flex\Foundation\Context\Contracts\TenantContextResolver;
use Flex\Foundation\Context\Contracts\WorkScopeRunner;
use Flex\Foundation\Data\Contracts\DataScopeCodec;
use Flex\Foundation\Foundation\Contracts\ModuleReferences;
use Illuminate\Console\Events\ArtisanStarting;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Arr;
use InvalidArgumentException;
use Packman\Attributes\Internal;
use Packman\Foundation\Contracts\PackageRegistrar;
use Packman\Modules\Contracts\Entities\EntityRegistry;
use Packman\Modules\Contracts\Registry\ModuleRegistry;
use Psr\Clock\ClockInterface;

#[Internal]
final class FieldSchemaRegistrar implements PackageRegistrar
{
    public function register(Application $app): void
    {
        $app->scoped(FieldModuleReferences::class);
        $app->tag(FieldModuleReferences::class, ModuleReferences::class);

        $app->scoped(DeclaredSchema::class, static fn (Application $app): DeclaredSchema => new DeclaredSchema(types: $app->make(FieldTypes::class),
            declarations: static fn (): iterable => self::tagged(app: $app, type: DeclaredFields::class),
            entities: $app->bound(EntityRegistry::class) ? $app->make(EntityRegistry::class) : null, modules: $app->bound(ModuleRegistry::class) ? $app->make(ModuleRegistry::class) : null));
        $app->scoped(DirectDdlRoute::class, static fn (Application $app): DirectDdlRoute => new DirectDdlRoute(
            current: $app->make(CurrentWorkScope::class),
            routes: $app->bound(AccountConnectionResolver::class) ? $app->make(AccountConnectionResolver::class) : null,
            enabled: $app->make(CustomFieldsOptions::class)->ddl,
            declaredConnection: static fn (string $name): mixed => self::declaredConnection(app: $app, name: $name),
        ));
        $app->scoped(SchemaReferences::class, static fn (Application $app): SchemaReferences => new SchemaReferences(static fn (): iterable => self::tagged(app: $app, type: FieldSchemaDependencies::class)));
        $app->scoped(DatabaseSchemaHeads::class);
        $app->alias(DatabaseSchemaHeads::class, SchemaHeads::class);
        $app->scoped(FieldSchemas::class, DatabaseFieldSchemas::class);
        $app->scoped(FieldCatalogue::class, DatabaseFieldCatalogue::class);
        $app->bind(FieldMetadata::class, FieldMetadataReader::class);
        $app->scoped(FieldProjectionCatalogue::class, DatabaseFieldProjectionCatalogue::class);
        $app->scoped(SchemaWorker::class, static fn (Application $app): SchemaWorker => new SchemaWorker(database: $app->make(DatabaseManager::class),
            contexts: $app->make(TenantContextResolver::class), scopes: $app->make(DataScopeFactory::class), runner: $app->make(WorkScopeRunner::class), stored: $app->make(StoredWorkRunner::class),
            current: $app->make(CurrentWorkScope::class), codec: $app->make(DataScopeCodec::class), journal: $app->make(SchemaJournal::class), clock: $app->make(ClockInterface::class),
            steps: static fn (): SchemaSteps => $app->make(SchemaSteps::class)));
    }

    private static function declaredConnection(Application $app, string $name): mixed
    {
        $connections = $app->make(Repository::class)->get('database.connections');

        return is_array($connections) ? Arr::get($connections, $name) : null;
    }

    /**
     * @template T of object
     *
     * @param  class-string<T>  $type
     * @return iterable<T>
     */
    private static function tagged(Application $app, string $type): iterable
    {
        foreach ($app->tagged($type) as $contribution) {
            if (! $contribution instanceof $type) {
                throw new InvalidArgumentException('Invalid field schema contribution.');
            }
            yield $contribution;
        }
    }

    public function boot(Application $app): void
    {
        if ($app->runningInConsole()) {
            $app->make(Dispatcher::class)->listen(ArtisanStarting::class, static fn (ArtisanStarting $event) => $event->artisan->resolveCommands([RunFieldSchemaWorker::class]));
        }
    }
}
