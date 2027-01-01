<?php

declare(strict_types=1);

namespace Flex\Foundation\Foundation\Laravel;

use Closure;
use Flex\Foundation\Audit\Internal\CurrentActor;
use Flex\Foundation\Audit\Internal\ModuleAuditHook;
use Flex\Foundation\Config\Laravel\Configuration;
use Flex\Foundation\Context\Contracts\CurrentWorkScope;
use Flex\Foundation\Context\Internal\LocalWorkTransactions;
use Flex\Foundation\Context\Laravel\DatabaseScopeControl;
use Flex\Foundation\Foundation\Contracts\LifecycleInventory;
use Flex\Foundation\Foundation\Contracts\LifecyclePlans;
use Flex\Foundation\Foundation\Contracts\ModuleReferences;
use Flex\Foundation\Foundation\Contracts\ProviderRemovalGate;
use Flex\Foundation\Foundation\Contracts\ReferenceAdmission;
use Flex\Foundation\Foundation\Internal\BoxedLifecycleInventory;
use Flex\Foundation\Foundation\Internal\CoreModuleReferences;
use Flex\Foundation\Foundation\Internal\DatabaseLifecyclePlans;
use Flex\Foundation\Foundation\Internal\DatabaseReferenceAdmission;
use Flex\Foundation\Foundation\Internal\GuardedModuleLifecycle;
use Flex\Foundation\Foundation\Internal\HostProviderRemoval;
use Flex\Foundation\Foundation\Internal\LifecycleCatalogue;
use Flex\Foundation\Foundation\Internal\LifecycleFrame;
use Flex\Foundation\Foundation\Internal\PackmanActorResolver;
use Flex\Foundation\Foundation\Internal\PackmanContextResolver;
use Flex\Foundation\Foundation\Internal\PackmanFeatureFlags;
use Flex\Foundation\Invocation\Internal\OperationSectionCompiler;
use Flex\Foundation\Modules\Data\ModuleDiscoveryOptions;
use Flex\Foundation\Modules\Discovery\ModuleDiscoverer;
use Flex\Foundation\Modules\Discovery\ModuleDiscoverySection;
use Flex\Foundation\Modules\Discovery\ModuleInventory;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Foundation\Application as LaravelApplication;
use InvalidArgumentException;
use Override;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Packman\Context\Contracts\ActorResolverInterface;
use Packman\Context\Contracts\ContextResolverInterface;
use Packman\Context\Data\ActorRef;
use Packman\Features\Contracts\FeatureFlagsInterface;
use Packman\Foundation\Concerns\RegistersNothingOnBoot;
use Packman\Foundation\Contracts\PackageRegistrar;
use Packman\Modules\Contracts\Compiler\ManifestSectionCompiler;
use Packman\Modules\Contracts\Definition\ModuleClassSource;
use Packman\Modules\Contracts\Entities\EntityRegistryHook;
use Packman\Modules\Contracts\Lifecycle\ModuleLifecycle;

/** Flex's domain adapters for the Packman module runtime. */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final class PackmanRegistrar implements PackageRegistrar
{
    use RegistersNothingOnBoot;

    #[Override]
    public function register(Application $app): void
    {
        $app->scoped(CoreModuleReferences::class);
        $app->tag(CoreModuleReferences::class, ModuleReferences::class);

        $app->scoped(ReferenceAdmission::class, static fn (Application $app): DatabaseReferenceAdmission => new DatabaseReferenceAdmission(
            current: $app->make(CurrentWorkScope::class), ticketFor: $app->make(LocalWorkTransactions::class)->localTicket(...),
            control: $app->make(DatabaseScopeControl::class), catalogue: $app->make(LifecycleCatalogue::class),
        ));
        $app->when(DatabaseLifecyclePlans::class)->needs(Closure::class)->give(static fn (Application $app): Closure => $app->make(LocalWorkTransactions::class)->commitConfirmation(...));
        $app->when(DatabaseLifecyclePlans::class)->needs('$packmanConnection')->give(static fn (Application $app): ?string => self::packmanConnection($app->make(Repository::class)));
        $app->scoped(DatabaseLifecyclePlans::class);
        $app->alias(DatabaseLifecyclePlans::class, LifecyclePlans::class);
        $app->singletonIf(LifecycleInventory::class, BoxedLifecycleInventory::class);
        $app->scoped(ProviderRemovalGate::class, HostProviderRemoval::class);
        $app->scoped(LifecycleFrame::class);

        if ($app instanceof LaravelApplication) {
            $app->beforeResolving(function (string $binding, array $_, LaravelApplication $app): void {
                $this->decorateLifecycle($binding, $app);
            });
        } else {
            $app->extend(ModuleLifecycle::class, static fn (ModuleLifecycle $host): GuardedModuleLifecycle => new GuardedModuleLifecycle(inner: $host, app: $app, origin: $app->make(LifecycleFrame::class), booted: true));
        }

        $app->singleton(ContextResolverInterface::class, PackmanContextResolver::class);
        $app->scoped(ActorResolverInterface::class, static fn (Application $app): PackmanActorResolver => new PackmanActorResolver(
            static fn (): ActorRef => self::actorRef($app->make(CurrentActor::class)),
        ));
        $app->singleton(FeatureFlagsInterface::class, PackmanFeatureFlags::class);
        $app->tag([ModuleAuditHook::class], EntityRegistryHook::class);
        $app->tag([OperationSectionCompiler::class], ManifestSectionCompiler::class);

        Configuration::register($app, new ModuleDiscoverySection);
        $app->singletonIf(ModuleInventory::class, static fn (Application $app): ModuleInventory => new ModuleInventory(
            installedJsonPath: $app->basePath('vendor/composer/installed.json'),
            basePath: $app->basePath(),
            options: $app->make(ModuleDiscoveryOptions::class),
            bundled: $app->tagged(ModuleInventory::BUNDLED),
        ));
        $app->singletonIf(ModuleClassSource::class, static fn (Application $app): ModuleInventory => $app->make(ModuleInventory::class));
        $app->singletonIf(ModuleDiscoverer::class);
    }

    /** @var array<string,true> */
    private array $transient = [];

    private function decorateLifecycle(string $binding, LaravelApplication $app): void
    {
        if ($binding !== $app->getAlias(ModuleLifecycle::class) || ! $app->bound($binding)) {
            return;
        }
        $frame = $app->make(LifecycleFrame::class);

        if ($frame->attaching) {
            return;
        }
        $decorate = static fn (ModuleLifecycle $host, LaravelApplication $app): ModuleLifecycle => $host instanceof GuardedModuleLifecycle
            ? $host : new GuardedModuleLifecycle(inner: $host, app: $app, origin: $app->make(LifecycleFrame::class), booted: $app->isBooted());

        if (! $app->isShared($binding)) {
            if (! isset($this->transient[$binding])) {
                $this->transient[$binding] = true;
                $app->extend($binding, $decorate);
            }

            return;
        }
        $frame->attaching = true;

        try {
            $resolved = $app->make($binding);
            if (! $resolved instanceof GuardedModuleLifecycle) {
                $app->extend($binding, $decorate);
            }
        } finally {
            $frame->attaching = false;
        }
    }

    private static function packmanConnection(Repository $config): ?string
    {
        $section = $config->get('packman.modules', []);
        $name = is_array($section) && array_key_exists('connection', $section)
            ? $section['connection'] : $config->get('modules.connection');

        return $name === null || is_string($name) ? $name : throw new InvalidArgumentException('Invalid Packman owner connection.');
    }

    private static function actorRef(CurrentActor $actor): ActorRef
    {
        return new ActorRef(type: $actor->type()->value, id: $actor->id());
    }
}
