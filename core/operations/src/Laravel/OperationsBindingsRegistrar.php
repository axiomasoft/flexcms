<?php

declare(strict_types=1);

namespace Flex\Operations\Laravel;

use Flex\Foundation\Time\Laravel\SystemClock;
use Flex\Operations\Authorization\Contracts\ClientScopeAuthorizer;
use Flex\Operations\Authorization\Contracts\OperationAuthorizer;
use Flex\Operations\Authorization\Contracts\OperationFieldAuthorizer;
use Flex\Operations\Authorization\Contracts\PrincipalResolver;
use Flex\Operations\Authorization\Contracts\ReplayAuthorizer;
use Flex\Operations\Authorization\Internal\DenyClientScopeAuthorizer;
use Flex\Operations\Authorization\Internal\DenyOperationAuthorizer;
use Flex\Operations\Authorization\Internal\DenyPrincipalResolver;
use Flex\Operations\Authorization\Laravel\DeclaredFieldAuthorizer;
use Flex\Operations\Cost\Data\CostOptions;
use Flex\Operations\Definition\Contracts\SchemaContributor;
use Flex\Operations\Definition\Internal\DeclaredSchemaContributor;
use Flex\Operations\Definition\Laravel\OperationPortBindings;
use Flex\Operations\Errors\Contracts\ResponseSerializer;
use Flex\Operations\Errors\Internal\HttpResponseSerializer;
use Flex\Operations\Idempotency\Internal\DefaultReplayAuthorizer;
use Flex\Operations\Internal\AppKeyCheck;
use Flex\Operations\Invocation\Contracts\OperationInvoker;
use Flex\Operations\Invocation\Contracts\RequestContextProvider;
use Flex\Operations\Invocation\Internal\CurrentRequestContext;
use Flex\Operations\Invocation\Internal\DefaultOperationInvoker;
use Flex\Operations\Laravel\Support\ApiOptions;
use Flex\Operations\Laravel\Support\OperationsConfigSection;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Foundation\Application;
use Override;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Packman\Config\Contracts\ConfigReportSectionInterface;
use Packman\Config\Contracts\RuntimeConfigCheck;
use Packman\Foundation\Contracts\PackageRegistrar;
use Packman\Modules\Contracts\Registry\ModuleRegistry;
use Psr\Clock\ClockInterface;

/** Composition of the operations package. */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final class OperationsBindingsRegistrar implements PackageRegistrar
{
    #[Override]
    public function register(Application $app): void
    {
        OperationPortBindings::register($app);
        $app->tag([OperationsConfigSection::class], ConfigReportSectionInterface::class);

        $app->singleton(ApiOptions::class, static fn (Application $app): ApiOptions => ApiOptions::fromArray(
            (array) $app->make(Repository::class)->get('corex-operations', []),
        ));
        $app->bind(AppKeyCheck::class, static fn (Application $app): AppKeyCheck => new AppKeyCheck($app->make(Repository::class)->get('app.key')));
        $app->tag([AppKeyCheck::class], RuntimeConfigCheck::class);
        $app->bindIf(PrincipalResolver::class, DenyPrincipalResolver::class);
        $app->bindIf(RequestContextProvider::class, CurrentRequestContext::class);
        $app->bindIf(ClientScopeAuthorizer::class, DenyClientScopeAuthorizer::class);
        $app->bindIf(OperationAuthorizer::class, DenyOperationAuthorizer::class);
        $app->bindIf(OperationFieldAuthorizer::class, DeclaredFieldAuthorizer::class);
        $app->bindIf(OperationInvoker::class, DefaultOperationInvoker::class);
        $app->bindIf(ReplayAuthorizer::class, static fn (Application $app): ReplayAuthorizer => new DefaultReplayAuthorizer(
            modules: $app->make(ModuleRegistry::class),
            clientScopes: $app->make(ClientScopeAuthorizer::class),
            authorizer: $app->make(OperationAuthorizer::class),
            fields: $app->make(OperationFieldAuthorizer::class),
        ));
        $app->bindIf(ResponseSerializer::class, HttpResponseSerializer::class);
        $app->bindIf(SchemaContributor::class, DeclaredSchemaContributor::class);

        if (! $app->bound(ClockInterface::class)) {
            $app->singleton(ClockInterface::class, SystemClock::class);
        }
    }

    #[Override]
    public function boot(Application $app): void
    {
        $app->make(ApiOptions::class);
        $app->make(CostOptions::class);
    }
}
