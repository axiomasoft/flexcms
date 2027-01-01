<?php

declare(strict_types=1);

namespace Flex\Operations\Laravel;

use Flex\Access\Contracts\AccessChecker;
use Flex\Foundation\Modules\Compiler\CompiledRegistryStore;
use Flex\Foundation\Modules\Discovery\ModuleDiscoverer;
use Flex\Foundation\Modules\Enums\DiscoverySource;
use Flex\Foundation\Time\Laravel\SystemClock;
use Flex\Operations\Authorization\Contracts\ClientScopeAuthorizer;
use Flex\Operations\Authorization\Contracts\OperationAuthorizer;
use Flex\Operations\Authorization\Contracts\OperationFieldAuthorizer;
use Flex\Operations\Authorization\Contracts\PrincipalResolver;
use Flex\Operations\Authorization\Contracts\ReplayAuthorizer;
use Flex\Operations\Authorization\Internal\DenyOperationAuthorizer;
use Flex\Operations\Authorization\Laravel\AccessCheckerOperationAuthorizer;
use Flex\Operations\Authorization\Laravel\AuthenticatedPrincipalResolver;
use Flex\Operations\Authorization\Laravel\DeclaredFieldAuthorizer;
use Flex\Operations\Authorization\Laravel\DefaultClientScopeAuthorizer;
use Flex\Operations\Cost\Contracts\BudgetExecution;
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
        $app->bindIf(PrincipalResolver::class, AuthenticatedPrincipalResolver::class);
        $app->bindIf(RequestContextProvider::class, CurrentRequestContext::class);
        $app->bindIf(ClientScopeAuthorizer::class, DefaultClientScopeAuthorizer::class);
        $app->bindIf(OperationAuthorizer::class, static fn (Application $app): OperationAuthorizer => $app->bound(AccessChecker::class)
            ? new AccessCheckerOperationAuthorizer($app->make(AccessChecker::class))
            : new DenyOperationAuthorizer);
        $app->bindIf(OperationFieldAuthorizer::class, DeclaredFieldAuthorizer::class);
        $isComposition = static fn (string $module): bool => self::isCompositionModule($app, $module);
        $app->bindIf(OperationInvoker::class, static fn (Application $app): OperationInvoker => new DefaultOperationInvoker(
            modules: $app->make(ModuleRegistry::class),
            clientScopes: $app->make(ClientScopeAuthorizer::class),
            authorizer: $app->make(OperationAuthorizer::class),
            fields: $app->make(OperationFieldAuthorizer::class),
            container: $app,
            budget: $app->bound(BudgetExecution::class) ? $app->make(BudgetExecution::class) : null,
            isCompositionModule: $isComposition,
        ));
        $app->bindIf(ReplayAuthorizer::class, static fn (Application $app): ReplayAuthorizer => new DefaultReplayAuthorizer(
            modules: $app->make(ModuleRegistry::class),
            clientScopes: $app->make(ClientScopeAuthorizer::class),
            authorizer: $app->make(OperationAuthorizer::class),
            fields: $app->make(OperationFieldAuthorizer::class),
            isCompositionModule: $isComposition,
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

    public static function isCompositionModule(Application $app, string $moduleName): bool
    {
        $descriptors = [];
        if ($app->bound(CompiledRegistryStore::class) && $app->make(CompiledRegistryStore::class)->exists()) {
            $descriptors = $app->make(CompiledRegistryStore::class)->load()->modules;
        } elseif ($app->bound(ModuleDiscoverer::class)) {
            $descriptors = $app->make(ModuleDiscoverer::class)->discover();
        }

        foreach ($descriptors as $descriptor) {
            if ($descriptor->name === $moduleName) {
                return in_array($descriptor->source, [DiscoverySource::Core, DiscoverySource::Official], true);
            }
        }

        return false;
    }
}
