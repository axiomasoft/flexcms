<?php

declare(strict_types=1);

namespace Chatom\Schema\Internal\Bootstrap;

use Chatom\Configuration\Internal\Services\RuntimeDefinitions;
use Chatom\Configuration\Internal\Settings\MigrationSettings;
use Chatom\Plugins\Plugins;
use Chatom\Schema\Internal\Console\MigrationJournal;
use Chatom\Schema\Internal\Data\CompiledSchema;
use Chatom\Schema\Internal\Data\SchemaPaths;
use Chatom\Schema\Internal\Services\SchemaStepRunner;
use Closure;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Migrations\Migrator;
use Packman\Attributes\Internal;
use Packman\Schema\SchemaMigrationGuard;

/**
 * Lazy schema factories and the booted migration-path filter. The provider still calls loadMigrationsFrom.
 */
#[Internal]
final class SchemaBootstrap
{
    public static function register(Application $app): void
    {
        $app->bind(
            CompiledSchema::class,
            static fn (Application $app): CompiledSchema => $app->make(RuntimeDefinitions::class)->compiledSchema,
        );
        $app->bind(
            SchemaStepRunner::class,
            static fn (Application $app): SchemaStepRunner => new SchemaStepRunner($app->make(CompiledSchema::class), $app->make('db')),
        );
        $app->bind(
            SchemaPaths::class,
            static fn (Application $app): SchemaPaths => new SchemaPaths(
                $app->make(MigrationSettings::class)->path ?? $app->databasePath('migrations/chatom'),
            ),
        );
        $app->bind(
            MigrationJournal::class,
            static fn (Application $app): MigrationJournal => new MigrationJournal(
                $app->make('migrator'),
                $app->make('migration.repository'),
                $app->databasePath('migrations'),
            ),
        );
    }

    /** @param Closure(string): void $loadMigrationsFrom */
    public static function boot(Application $app, string $coreMigrations, Closure $loadMigrationsFrom): void
    {
        $autoLoad = SchemaMigrationGuard::shouldAutoLoad($app);
        if ($autoLoad) {
            $loadMigrationsFrom($coreMigrations);
            $spaceMigrations = $app->make(SchemaPaths::class)->spaceMigrations;
            if (is_dir($spaceMigrations)) {
                $loadMigrationsFrom($spaceMigrations);
            }
        }

        // After every provider has added its paths: a disabled plugin contributes no migration directory.
        $app->booted(static function () use ($app, $autoLoad): void {
            $filter = static function (Migrator $migrator, Application $container) use ($autoLoad): void {
                self::withoutDisabledMigrations($container, $migrator, $autoLoad);
            };
            $app->afterResolving('migrator', $filter);

            if ($app->resolved('migrator')) {
                $filter($app->make('migrator'), $app);
            }
        });
    }

    /**
     * A plugin that is registered but disabled has no compiled component, so its generated steps would fail on a
     * database that has not run them yet. Its migration directory (`database/migrations` next to the declared resource
     * root) is taken off the migrator, so `migrate` skips the steps and enabling the plugin later applies them.
     */
    private static function withoutDisabledMigrations(Application $app, Migrator $migrator, bool $autoLoad): void
    {
        $disabled = $app->make(RuntimeDefinitions::class)->plugins->disabled;
        $directories = [];

        foreach (Plugins::registered($app) as $class) {
            $manifest = (new $class)->manifest();

            if ($manifest->resourceRoot !== null && (! $autoLoad || in_array($manifest->id, $disabled, true))) {
                $directories[] = self::realPath(dirname($manifest->resourceRoot).'/database/migrations');
            }
        }

        if ($directories === []) {
            return;
        }

        $kept = array_values(array_filter(
            $migrator->paths(),
            static fn (string $path): bool => ! in_array(self::realPath($path), $directories, true),
        ));

        // The migrator offers no way to drop a path it was given.
        (function () use ($kept): void {
            $this->paths = $kept;
        })->call($migrator);
    }

    private static function realPath(string $path): string
    {
        $real = realpath($path);

        return $real === false ? $path : $real;
    }
}
