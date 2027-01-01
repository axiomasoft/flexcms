<?php

declare(strict_types=1);

namespace Packman\Schema\Laravel;

use Illuminate\Console\Events\ArtisanStarting;
use Illuminate\Container\Container;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Packman\Foundation\Contracts\PackageRegistrar;
use Packman\Schema\Contracts\Compiler\SchemaOwnership;
use Packman\Schema\Contracts\Migration\ModuleMigrationBoundary;
use Packman\Schema\Contracts\Migration\SchemaMigrator;
use Packman\Schema\Contracts\Migration\SchemaSetProvider;
use Packman\Schema\Contracts\Migration\SchemaSets;
use Packman\Schema\Data\Compiler\TableNames;
use Packman\Schema\Exceptions\SchemaSetException;
use Packman\Schema\Internal\Commands\MigrateSchemaCommand;
use Packman\Schema\Internal\Commands\SchemaStatusCommand;
use Packman\Schema\Internal\Compiler\ScopedOwnershipRegistry;
use Packman\Schema\Internal\Configuration\SchemaOptions;
use Packman\Schema\Internal\Migration\DefaultSchemaMigrator;
use Packman\Schema\Internal\Migration\TaggedSchemaSets;
use ReflectionClass;

#[Spi(kind: SpiKind::Call, since: '1.0')]
final class DatabaseRegistrar implements PackageRegistrar
{
    public function register(Application $app): void
    {
        $app->singletonIf(SchemaOptions::class, static fn (Application $app): SchemaOptions => self::resolveOptions($app));
        $app->singletonIf(SchemaOwnership::class, static fn (): SchemaOwnership => new ScopedOwnershipRegistry);

        $app->singletonIf(TableNames::class, static function (Application $app): TableNames {
            $options = self::resolveOptions($app);

            return new TableNames(
                prefix: $options->tablePrefix,
                ownership: SchemaExtensions::ownershipFor($app->make(SchemaOwnership::class), $options->tablePrefix),
                connections: $app->make('db'),
                connection: $options->connection,
            );
        });

        $app->singletonIf(SchemaSets::class, static fn (Application $app): SchemaSets => self::schemaSets($app));

        $app->singletonIf(SchemaMigrator::class, static function (Application $app): SchemaMigrator {
            $options = self::resolveOptions($app);
            $db = $app->make('db');

            return new DefaultSchemaMigrator(
                sets: $app->make(SchemaSets::class),
                migrator: $app->make('migrator'),
                db: $db,
                moduleBoundary: $app->bound(ModuleMigrationBoundary::class)
                    ? static fn (): ModuleMigrationBoundary => $app->make(ModuleMigrationBoundary::class)
                    : null,
                prerequisiteSetId: $options->modulePrerequisiteSet,
                isActiveHost: static fn (): bool => Container::getInstance() === $app
                    && Facade::getFacadeApplication() === $app
                    && DB::getFacadeRoot() === $db,
                prerequisiteTable: $options->modulePrerequisiteTable,
                baselinePattern: $options->baselinePattern,
                container: $app instanceof Container ? $app : null,
            );
        });
    }

    private static function resolveOptions(Application $app): SchemaOptions
    {
        if (! $app->bound(Repository::class)) {
            return SchemaOptions::fromArray([]);
        }

        $config = $app->make(Repository::class);
        $primary = (array) $config->get('packman-schema', []);
        $scoped = (array) $config->get('packman.schema', []);

        return SchemaOptions::fromArray(array_replace_recursive($primary, $scoped));
    }

    public function boot(Application $app): void
    {
        if ($app->runningInConsole()) {
            $app->make(Dispatcher::class)->listen(ArtisanStarting::class, self::registerCommands(...));
        }
    }

    private static function registerCommands(ArtisanStarting $event): void
    {
        $event->artisan->resolveCommands([MigrateSchemaCommand::class, SchemaStatusCommand::class]);
    }

    private static function schemaSets(Application $app): SchemaSets
    {
        /** @var array<class-string, true> $seenStateless */
        $seenStateless = [];
        /** @var array<int, true> $seenObjects */
        $seenObjects = [];
        $providers = [];

        foreach ($app->tagged(SchemaSetProvider::class) as $provider) {
            if (! $provider instanceof SchemaSetProvider) {
                throw SchemaSetException::invalidSet('SchemaSetProvider tag');
            }

            $objectId = spl_object_id($provider);

            if (isset($seenObjects[$objectId])) {
                continue;
            }

            $reflection = new ReflectionClass($provider);
            $constructor = $reflection->getConstructor();
            $isStatelessNamed = ! $reflection->isAnonymous()
                && ($constructor === null || $constructor->getNumberOfParameters() === 0)
                && (array) $provider === [];

            if ($isStatelessNamed && isset($seenStateless[$provider::class])) {
                continue;
            }

            $seenObjects[$objectId] = true;

            if ($isStatelessNamed) {
                $seenStateless[$provider::class] = true;
            }

            $providers[] = $provider;
        }

        return new TaggedSchemaSets($providers);
    }
}
