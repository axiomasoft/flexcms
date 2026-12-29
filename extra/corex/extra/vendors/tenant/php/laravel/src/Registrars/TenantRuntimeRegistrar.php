<?php

declare(strict_types=1);

namespace Tenant\Laravel\Registrars;

use Closure;
use Illuminate\Container\Container;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Foundation\Application;
use Override;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Packman\Config\Laravel\ConfigSectionRegistration;
use Packman\Errors\Laravel\ProblemDefinitions;
use Packman\Extensions\Laravel\ExtensionFacetRegistrar;
use Packman\Foundation\Contracts\PackageRegistrar;
use Tenant\Contracts\Context\ContextCodec;
use Tenant\Contracts\Runtime\TenantRuntime;
use Tenant\Errors\TenantProblemDefinitions;
use Tenant\Exceptions\TenantFailure;
use Tenant\Laravel\Codec\JsonContextCodec;
use Tenant\Laravel\Configuration\TenantOptions;
use Tenant\Laravel\Diagnostics\TenantDoctorCheck;
use Tenant\Laravel\Internal\Boundary\ProcessBoundary;
use Tenant\Laravel\Internal\Configuration\BindingGuard;
use Tenant\Laravel\Internal\Configuration\FrameworkConfig;
use Tenant\Laravel\Internal\Configuration\TenantOptionsLoader;
use Tenant\Laravel\Internal\Console\ConsoleCommandProbe;
use Tenant\Laravel\Internal\Facilities\SessionGeneration;
use Tenant\Laravel\Internal\Runtime\LaravelRuntimeFactory;
use Tenant\Laravel\Laravel\StorageDriverRegistry;
use Tenant\Laravel\Laravel\TenantLaravelExtension;
use Tenant\Laravel\Queue\QueueRegistry;
use Tenant\Runtime\SafeTenantRuntime;
use Tenant\Tenant;

/**
 * Registers the core Tenant runtime, compiled options, codec, and doctor diagnostic check.
 */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final class TenantRuntimeRegistrar implements PackageRegistrar
{
    #[Override]
    public function register(Application $app): void
    {
        if ($app->bound(TenantRuntime::class) || $app->bound(SafeTenantRuntime::class)) {
            throw new TenantFailure('exclusive_slot_conflict');
        }

        $app->singleton(TenantOptions::class, static fn (Container $app): TenantOptions => TenantOptionsLoader::load(
            FrameworkConfig::service($app, 'config', Repository::class),
        ));

        ConfigSectionRegistration::own($app, 'tenant', static function (array $section): void {
            TenantOptions::fromArray($section, 'tenant');
        });

        $coreManifest = dirname(__DIR__, 3).'/core/composer.json';
        $tenantManifest = ExtensionFacetRegistrar::discoverComposerManifest(TenantProblemDefinitions::class)
            ?? (is_file($coreManifest) ? $coreManifest : dirname(__DIR__, 3).'/tenant/composer.json');
        ProblemDefinitions::register($app, $tenantManifest, TenantProblemDefinitions::class);

        $app->singleton(SessionGeneration::class, static fn (Container $app): SessionGeneration => new SessionGeneration(
            static fn (): SafeTenantRuntime => FrameworkConfig::service($app, SafeTenantRuntime::class, SafeTenantRuntime::class),
        ));

        $app->singleton(SafeTenantRuntime::class, static fn (Container $app): SafeTenantRuntime => LaravelRuntimeFactory::build($app));

        $app->singleton(TenantRuntime::class, static function (Container $app): TenantRuntime {
            $owner = FrameworkConfig::service($app, SafeTenantRuntime::class, SafeTenantRuntime::class);
            $decorate = $app->bound('tenant.decorate') ? $app->make('tenant.decorate') : null;

            if ($decorate !== null && ! $decorate instanceof Closure) {
                throw new TenantFailure('replacement_incompatible');
            }

            $runtime = $decorate !== null ? $decorate($owner) : $owner;

            if (! $runtime instanceof TenantRuntime) {
                throw new TenantFailure('replacement_incompatible');
            }

            return $runtime;
        });

        $app->singleton(Tenant::class, static fn (Container $app): Tenant => new Tenant(
            FrameworkConfig::service($app, TenantRuntime::class, TenantRuntime::class),
        ));

        $app->singleton(ProcessBoundary::class, static fn (Container $app): ProcessBoundary => new ProcessBoundary(
            FrameworkConfig::service($app, TenantRuntime::class, TenantRuntime::class),
        ));

        $app->singletonIf(ContextCodec::class, static fn (): JsonContextCodec => new JsonContextCodec);

        $app->singleton(TenantDoctorCheck::class, static fn (Container $app): TenantDoctorCheck => new TenantDoctorCheck(
            FrameworkConfig::service($app, 'config', Repository::class),
            $app->resolved(TenantOptions::class)
                ? FrameworkConfig::service($app, TenantOptions::class, TenantOptions::class)
                : null,
            static fn (): TenantOptions => FrameworkConfig::service($app, TenantOptions::class, TenantOptions::class),
            queueManaged: $app->bound(QueueRegistry::class),
            storageDrivers: $app->bound(StorageDriverRegistry::class)
                ? FrameworkConfig::service($app, StorageDriverRegistry::class, StorageDriverRegistry::class)
                : null,
        ));

        $app->singletonIf(TenantLaravelExtension::class);
        ExtensionFacetRegistrar::register($app, TenantLaravelExtension::class, dirname(__DIR__, 2).'/composer.json');
    }

    #[Override]
    public function boot(Application $app): void
    {
        if (ConsoleCommandProbe::isDiagnosticCommand($app)) {
            return;
        }

        // Validate before altering default framework access. Explicit central names remain fixed.
        $runtime = FrameworkConfig::service($app, TenantRuntime::class, TenantRuntime::class);
        $owner = FrameworkConfig::service($app, SafeTenantRuntime::class, SafeTenantRuntime::class);

        BindingGuard::freeze($app, SafeTenantRuntime::class, $owner);
        BindingGuard::freeze($app, TenantRuntime::class, $runtime);
    }
}
