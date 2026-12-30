<?php

declare(strict_types=1);

namespace FlexCMS\Operations\Laravel;

use FlexCMS\Foundation\Context\Contracts\TenancyManager;
use FlexCMS\Foundation\Context\Contracts\TenantContextResolver;
use FlexCMS\Operations\Bulk\Laravel\BulkHttpRegistrar;
use FlexCMS\Operations\Definition\Contracts\OperationRegistry;
use FlexCMS\Operations\Errors\Contracts\ErrorMapping;
use FlexCMS\Operations\Errors\Contracts\ResponseSerializer;
use FlexCMS\Operations\Errors\Laravel\OperationErrorBoundary;
use FlexCMS\Operations\Internal\Http\HttpOperationResponder;
use FlexCMS\Operations\Invocation\Contracts\ContextResolver;
use FlexCMS\Operations\Invocation\Contracts\OperationInvoker;
use FlexCMS\Operations\Invocation\Internal\TrustedContextResolver;
use FlexCMS\Operations\Invocation\Laravel\OperationContextResolver;
use FlexCMS\Operations\Laravel\Contracts\HttpOperationDispatcher as Dispatcher;
use FlexCMS\Operations\Laravel\Support\ApiOptions;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Route;
use Override;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Packman\Foundation\Contracts\PackageRegistrar;

/** Composition of the operations package. */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final class HttpRegistrar implements PackageRegistrar
{
    #[Override]
    public function register(Application $app): void
    {
        $app->bind(HttpOperationDispatcher::class, static fn (Application $app): HttpOperationDispatcher => self::dispatcher(app: $app));
        $app->alias(HttpOperationDispatcher::class, Dispatcher::class);

        if (! $app->bound(ContextResolver::class)) {
            $app->bind(ContextResolver::class, static fn (Application $app): TrustedContextResolver => new TrustedContextResolver(
                tenants: $app->make(TenantContextResolver::class),
                manager: $app->make(TenancyManager::class),
                requirePhysicalTenancy: $app->make(ApiOptions::class)->requirePhysicalTenancy,
            ));
        }
    }

    #[Override]
    public function boot(Application $app): void
    {
        $options = $app->make(ApiOptions::class);

        if ($options->routesEnabled && ! $app->make('router')->has('corex.api.discovery')) {
            (new BulkHttpRegistrar)->boot($app);
            Route::prefix($options->routePrefix)
                ->middleware([OperationErrorBoundary::class, ...$options->routeMiddleware])
                ->group(__DIR__.'/../../routes/api.php');
        }
    }

    private static function dispatcher(Application $app): HttpOperationDispatcher
    {
        $key = $app->make(Repository::class)->get('app.key');

        return new HttpOperationDispatcher(
            operations: $app->make(OperationRegistry::class),
            contexts: $app->make(OperationContextResolver::class),
            serializer: $app->make(ResponseSerializer::class),
            errors: $app->make(ErrorMapping::class),
            invoker: $app->make(OperationInvoker::class),
            responder: $app->make(HttpOperationResponder::class),
            etagSecret: is_string($key) && $key !== '' ? $key : null,
            container: $app,
        );
    }
}
