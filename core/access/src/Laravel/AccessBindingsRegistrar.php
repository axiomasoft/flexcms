<?php

declare(strict_types=1);

namespace Flex\Access\Laravel;

use Flex\Access\Access\Internal\CoreXAccessContextMapper;
use Flex\Access\Access\Internal\PanelAccessChecker;
use Flex\Access\Access\Internal\ScopedFieldPolicy;
use Flex\Access\Contracts\AccessChecker;
use Flex\Access\Contracts\AccessDecider;
use Flex\Access\Sources\ModuleManifestPermissionSource;
use Flex\Foundation\Context\ContextStateHolder;
use Flex\Foundation\Context\Contracts\TenancyManager;
use Flex\Foundation\Data\Contracts\DataScopeAuthorizer;
use Flex\Foundation\Data\Contracts\FieldUsePolicy;
use Flex\Foundation\Modules\Compiler\CompiledRegistryStore;
use Flex\Foundation\Modules\Contracts\WithPermissions;
use Flex\Foundation\Modules\Discovery\ModuleDiscoverer;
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

        $app->scoped(ModuleManifestPermissionSource::class, static fn (Application $app): ModuleManifestPermissionSource => new ModuleManifestPermissionSource(
            static fn (): array => self::modulesWithPermissions($app),
        ));

        $app->scoped(ScopedFieldPolicy::class);
        $app->alias(ScopedFieldPolicy::class, DataScopeAuthorizer::class);
        $app->alias(ScopedFieldPolicy::class, FieldUsePolicy::class);

        $app->scoped(PanelAccessChecker::class);
        $app->alias(PanelAccessChecker::class, AccessChecker::class);
        $app->alias(PanelAccessChecker::class, AccessDecider::class);
        $app->alias(PanelAccessChecker::class, ScopeResolver::class);
    }

    /** @return list<WithPermissions> */
    private static function modulesWithPermissions(Application $app): array
    {
        $compiled = $app->make(CompiledRegistryStore::class);
        $modules = [];
        foreach ($compiled->exists() ? $compiled->load()->modules : $app->make(ModuleDiscoverer::class)->discover() as $descriptor) {
            if (is_a($descriptor->class, WithPermissions::class, true)) {
                $modules[] = new $descriptor->class;
            }
        }

        return $modules;
    }

    #[Override]
    public function boot(Application $app): void
    {
        $app->make(AuthOptions::class);
    }
}
