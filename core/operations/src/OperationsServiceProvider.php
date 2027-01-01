<?php

declare(strict_types=1);

namespace Flex\Operations;

use Flex\Operations\Bulk\Data\BulkOptions;
use Flex\Operations\Bulk\Internal\Commands\WorkBulkOperations;
use Flex\Operations\Bulk\Laravel\BulkBindingsRegistrar;
use Flex\Operations\Cost\Laravel\CostBindingsRegistrar;
use Flex\Operations\Errors\Internal\PackageProblemDefinitions;
use Flex\Operations\Internal\OperationsSchemaSets;
use Flex\Operations\Laravel\ApiSchemaBindingsRegistrar;
use Flex\Operations\Laravel\Commands\PruneApiOperations;
use Flex\Operations\Laravel\Commands\RunOperationCommand;
use Flex\Operations\Laravel\HttpRegistrar;
use Flex\Operations\Laravel\IdempotencyRegistrar;
use Flex\Operations\Laravel\OperationBusRegistrar;
use Flex\Operations\Laravel\OperationsBindingsRegistrar;
use Flex\Operations\Laravel\PaginationRegistrar;
use Flex\Operations\OpenApi\Internal\Commands\WriteApiSnapshots;
use Illuminate\Console\Events\ArtisanStarting;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Support\ServiceProvider;
use Override;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Packman\Errors\Laravel\ProblemDefinitions;
use Packman\Foundation\Contracts\PackageRegistrar;
use Packman\Schema\Contracts\Migration\SchemaSetProvider;

/** Manually registered; routes and tenant migration publication remain explicit. */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final class OperationsServiceProvider extends ServiceProvider
{
    /** @var list<class-string<PackageRegistrar>> */
    private const array REGISTRARS = [
        OperationsBindingsRegistrar::class,
        IdempotencyRegistrar::class,
        OperationBusRegistrar::class,
        PaginationRegistrar::class,
        HttpRegistrar::class,
        ApiSchemaBindingsRegistrar::class,
        CostBindingsRegistrar::class,
        BulkBindingsRegistrar::class,
    ];

    #[Override]
    public function register(): void
    {
        $this->app->tag([OperationsSchemaSets::class], SchemaSetProvider::class);

        ProblemDefinitions::register(app: $this->app, composerManifest: __DIR__.'/../composer.json', provider: PackageProblemDefinitions::class);

        $this->mergeConfigFrom(__DIR__.'/../config/corex-operations.php', 'corex-operations');

        foreach (self::REGISTRARS as $registrar) {
            (new $registrar)->register($this->app);
        }
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $commands = [WriteApiSnapshots::class, PruneApiOperations::class, RunOperationCommand::class];

            if ($this->app->make(BulkOptions::class)->enabled) {
                $commands[] = WorkBulkOperations::class;
            }

            $this->app->make(Dispatcher::class)->listen(ArtisanStarting::class, static fn (ArtisanStarting $event) => $event->artisan->resolveCommands($commands));
        }

        foreach (self::REGISTRARS as $registrar) {
            (new $registrar)->boot($this->app);
        }

        $this->publishes([__DIR__.'/../config/corex-operations.php' => config_path('corex-operations.php')], 'corex-operations-config');
    }
}
