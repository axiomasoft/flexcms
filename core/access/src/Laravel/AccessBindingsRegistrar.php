<?php

declare(strict_types=1);

namespace FlexCMS\Access\Laravel;

use FlexCMS\Access\Access\Internal\CoreXAccessContextMapper;
use FlexCMS\Access\Access\Internal\PanelAccessChecker;
use FlexCMS\Access\Access\Internal\ScopedFieldPolicy;
use FlexCMS\Access\Contracts\AccessChecker;
use FlexCMS\Access\Sources\ModuleManifestPermissionSource;
use FlexCMS\Foundation\Context\ContextStateHolder;
use FlexCMS\Foundation\Context\Contracts\TenancyManager;
use FlexCMS\Foundation\Data\Contracts\DataScopeAuthorizer;
use FlexCMS\Foundation\Data\Contracts\FieldUsePolicy;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Foundation\Application;
use Override;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Packman\Foundation\Contracts\PackageRegistrar;

#[Spi(kind: SpiKind::Call, since: '1.0')]
final class AccessBindingsRegistrar implements PackageRegistrar
{
    #[Override]
    public function register(Application $app): void
    {
        $app->singleton(AuthOptions::class, static fn (Application $app): AuthOptions => AuthOptions::fromArray(
            (array) $app->make(Repository::class)->get('corex-access', []),
        ));

        $app->scoped(CoreXAccessContextMapper::class, static fn (Application $app): CoreXAccessContextMapper => new CoreXAccessContextMapper(
            tenancy: $app->bound(TenancyManager::class) ? $app->make(TenancyManager::class) : null,
            contextHolder: $app->bound(ContextStateHolder::class) ? $app->make(ContextStateHolder::class) : null,
        ));

        $app->scoped(ModuleManifestPermissionSource::class);

        $app->scoped(ScopedFieldPolicy::class);
        $app->alias(ScopedFieldPolicy::class, DataScopeAuthorizer::class);
        $app->alias(ScopedFieldPolicy::class, FieldUsePolicy::class);

        $app->scoped(PanelAccessChecker::class);
        $app->alias(PanelAccessChecker::class, AccessChecker::class);
        $app->alias(PanelAccessChecker::class, ScopeResolver::class);
    }

    #[Override]
    public function boot(Application $app): void
    {
        $app->make(AuthOptions::class);
    }
}
