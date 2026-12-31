<?php

declare(strict_types=1);

namespace AzGuard\Scopes;

use AzGuard\Contracts\Scopes\AssignmentScopeEvaluator;
use AzGuard\Contracts\Scopes\QueryableAssignmentScopeEvaluator;
use AzGuard\Scopes\Internal\ScopeEvaluator;
use AzGuard\Scopes\Laravel\Registrars\ScopesExtensionRegistrar;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;
use Packman\Attributes\Api;
use Packman\Foundation\Concerns\RegistersPackageRegistrars;
use Packman\Foundation\Contracts\PackageRegistrar;
use Packman\PackmanServiceProvider;
use Packman\Plugins\Laravel\PluginsServiceProvider;

/**
 * Composition root of `axiomasoft/azguard-scopes`.
 */
#[Api(since: '1.0')]
final class ScopesServiceProvider extends ServiceProvider
{
    use RegistersPackageRegistrars;

    /** @var list<class-string<PackageRegistrar>> */
    protected const array REGISTRARS = [
        ScopesExtensionRegistrar::class,
    ];

    public function register(): void
    {
        $this->app->register(PackmanServiceProvider::class);
        $this->app->register(PluginsServiceProvider::class);
        $this->registerPackageRegistrars();

        $defaultEvaluator = static fn (Application $app): ScopeEvaluator => new ScopeEvaluator($app);

        $this->app->bindIf(QueryableAssignmentScopeEvaluator::class, $defaultEvaluator);
        $this->app->bindIf(
            AssignmentScopeEvaluator::class,
            static fn (Application $app): AssignmentScopeEvaluator => $app->make(QueryableAssignmentScopeEvaluator::class),
        );
        $this->app->bindIf(
            ScopeEvaluator::class,
            static fn (Application $app): QueryableAssignmentScopeEvaluator => $app->make(QueryableAssignmentScopeEvaluator::class),
        );
    }
}
