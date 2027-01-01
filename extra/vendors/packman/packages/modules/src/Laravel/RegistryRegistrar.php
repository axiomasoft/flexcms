<?php

declare(strict_types=1);

namespace Packman\Modules\Laravel;

use Closure;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Foundation\Application as FoundationApplication;
use Override;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Packman\Config\Laravel\ConfigSectionRegistration;
use Packman\Context\Contracts\ContextScopeInterface;
use Packman\Foundation\Concerns\RegistersNothingOnBoot;
use Packman\Foundation\Contracts\PackageRegistrar;
use Packman\Modules\Contracts\Compiler\FieldCastRegistry;
use Packman\Modules\Contracts\Compiler\ManifestSectionCompiler;
use Packman\Modules\Contracts\Compiler\ModuleCompilation;
use Packman\Modules\Contracts\Definition\ModuleClassSource;
use Packman\Modules\Contracts\Definition\ModuleDiscovery as ModuleDiscoveryContract;
use Packman\Modules\Contracts\Entities\EntityRegistry;
use Packman\Modules\Contracts\Lifecycle\ModuleActivationGate;
use Packman\Modules\Contracts\Registry\CompiledRegistryStore;
use Packman\Modules\Contracts\Registry\ModuleRegistry;
use Packman\Modules\Contracts\Registry\ModuleRegistryCache;
use Packman\Modules\Contracts\Registry\ModuleStateReader;
use Packman\Modules\Contracts\Registry\ModuleStorage;
use Packman\Modules\Contracts\Registry\RegistryIntrospection;
use Packman\Modules\Data\Compiler\CompiledModule;
use Packman\Modules\Internal\Compiler\FieldCastMap;
use Packman\Modules\Internal\Compiler\RegistryCompiler;
use Packman\Modules\Internal\Discovery\ModuleDiscovery;
use Packman\Modules\Internal\Entities\InMemoryEntityRegistry;
use Packman\Modules\Internal\Gate\TaggedModuleActivationGate;
use Packman\Modules\Internal\Registry\CompiledModuleRegistry;
use Packman\Modules\Internal\Registry\PhpFileCompiledRegistryStore;
use Packman\Modules\Internal\Registry\ReadRegistryIntrospection;
use Packman\Modules\Internal\Registry\RepositoryModuleRegistryCache;
use Packman\Modules\Internal\Support\ModulesOptions;
use WeakMap;
use WeakReference;

#[Spi(kind: SpiKind::Call, since: '1.0')]
final class RegistryRegistrar implements PackageRegistrar
{
    use RegistersNothingOnBoot;

    /** @var WeakMap<Application, array<class-string, WeakReference<object>>>|null */
    private static ?WeakMap $ownedRegistries = null;

    #[Override]
    public function register(Application $app): void
    {
        $app->singletonIf(ModulesOptions::class, static fn (Application $app): ModulesOptions => self::resolveOptions($app));
        $app->alias(ModulesOptions::class, ModuleStorage::class);

        ConfigSectionRegistration::registerValidator(
            $app,
            ModulesOptions::class,
            static function () use ($app): void {
                self::resolveOptions($app);
            },
        );

        $app->singletonIf(FieldCastRegistry::class, FieldCastMap::class);
        $app->bindIf(ModuleCompilation::class, RegistryCompiler::class);
        $app->when(RegistryCompiler::class)->needs('$sections')->giveTagged(ManifestSectionCompiler::class);
        $app->when(RegistryCompiler::class)->needs('$installedJsonPath')->give(static fn (Application $app): string => $app->basePath($app->make(ModulesOptions::class)->installedJsonPath));
        $app->when(RegistryCompiler::class)->needs('$compilerPackage')->give(static fn (Application $app): string => $app->make(ModulesOptions::class)->compilerPackage);

        // Bind the concrete singleton first so module providers can resolve
        // it directly to call register() (not part of the read-only contract),
        // then alias the contract to the same instance.
        $app->singletonIf(InMemoryEntityRegistry::class, static fn (Application $app): InMemoryEntityRegistry => new InMemoryEntityRegistry(
            moduleActive: static fn (string $module, ContextScopeInterface $ctx): bool => $app
                ->make(ModuleRegistry::class)
                ->isActive($module, $ctx),
            activeModules: static fn (ContextScopeInterface $ctx): array => array_map(
                static fn (CompiledModule $module): string => $module->composerName,
                $app->make(ModuleRegistry::class)->active($ctx),
            ),
        ));
        self::registrySingleton(
            $app,
            EntityRegistry::class,
            static fn (Application $app): InMemoryEntityRegistry => $app->make(InMemoryEntityRegistry::class),
        );

        // No fallback modules by default — real deploys scan installed.json + local_modules;
        // tests/testbench rebind this with an injected class list.
        $app->singletonIf(ModuleDiscovery::class, static function (Application $app): ModuleDiscovery {
            $options = $app->make(ModulesOptions::class);

            return new ModuleDiscovery(
                installedJsonPath: $app->basePath($options->installedJsonPath),
                packageTypes: $options->packageTypes,
                extraKeys: $options->extraKeys,
                localModules: $options->localModules,
                source: $app->bound(ModuleClassSource::class) ? $app->make(ModuleClassSource::class) : null,
            );
        });

        if (! $app->bound(ModuleDiscoveryContract::class)) {
            $app->alias(ModuleDiscovery::class, ModuleDiscoveryContract::class);
        }

        // Explicit host gates take precedence. Without one, all tagged gates must agree.
        $app->singletonIf(ModuleActivationGate::class, TaggedModuleActivationGate::class);

        // Registry cache WITHOUT tags: store/ttl/prefix from Options.
        $app->singletonIf(ModuleRegistryCache::class, static fn (Application $app): RepositoryModuleRegistryCache => new RepositoryModuleRegistryCache(
            store: static fn (): CacheRepository => $app->make(CacheFactory::class)->store($app->make(ModulesOptions::class)->cacheStore),
            options: $app->make(ModulesOptions::class),
        ));

        $app->singletonIf(CompiledRegistryStore::class, static fn (Application $app): PhpFileCompiledRegistryStore => new PhpFileCompiledRegistryStore(
            path: static fn (): string => $app->basePath($app->make(ModulesOptions::class)->cachePath),
        ));

        self::registrySingleton($app, ModuleRegistry::class, static function (Application $app): CompiledModuleRegistry {
            $options = $app->make(ModulesOptions::class);

            return new CompiledModuleRegistry(
                cachePath: $app->basePath($options->cachePath),
                stateReader: static fn (): ModuleStateReader => $app->make(ModuleStateReader::class),
                cache: static fn (): ModuleRegistryCache => $app->make(ModuleRegistryCache::class),
                failIfMissing: $app->environment('production'),
                compileCommand: $options->compileCommand,
                store: $app->make(CompiledRegistryStore::class),
            );
        });

        self::registrySingleton($app, RegistryIntrospection::class, static function (Application $app): ReadRegistryIntrospection {
            $options = $app->make(ModulesOptions::class);

            return new ReadRegistryIntrospection(
                registry: $app->make(ModuleRegistry::class),
                activationGate: $app->make(ModuleActivationGate::class),
                cachePath: $app->basePath($options->cachePath),
                failIfMissing: $app->environment('production'),
                installedJsonPath: $app->basePath($options->installedJsonPath),
                store: $app->make(CompiledRegistryStore::class),
                defaultEdition: $options->defaultEdition,
            );
        });
    }

    private static function resolveOptions(Application $app): ModulesOptions
    {
        if (! $app->bound(Repository::class)) {
            return ModulesOptions::fromArray([]);
        }

        $config = $app->make(Repository::class);
        $primary = (array) $config->get('modules', []);
        $scoped = (array) $config->get('packman.modules', []);

        // Lists replace the complete discovery policy, including each path's segments.
        $discovery = array_intersect_key($scoped, array_flip(['package_types', 'extra_keys', 'local_modules']));

        return ModulesOptions::fromArray($discovery + array_replace_recursive($primary, $scoped));
    }

    /**
     * Forced provider registration after compilation must discard projections built from the old
     * file or environment. Invalidate only the exact singleton created by this registrar.
     *
     * @param  class-string  $contract
     * @param  Closure(Application): object  $factory
     */
    private static function registrySingleton(Application $app, string $contract, Closure $factory): void
    {

        if ($app->bound($contract)) {
            $previous = (self::$ownedRegistries[$app][$contract] ?? null)?->get();

            if ($previous !== null && $app instanceof FoundationApplication && ! $app->isAlias($contract)
                && $app->resolved($contract) && $app->isShared($contract) && $app->make($contract) === $previous) {
                $app->forgetInstance($contract);
            }

            return;
        }

        $app->singleton($contract, static function (Application $app) use ($contract, $factory): object {
            $instance = $factory($app);
            self::$ownedRegistries ??= new WeakMap;
            self::$ownedRegistries[$app] = [...(self::$ownedRegistries[$app] ?? []), $contract => WeakReference::create($instance)];

            return $instance;
        });
    }
}
