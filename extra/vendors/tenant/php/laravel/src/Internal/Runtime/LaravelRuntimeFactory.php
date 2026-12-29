<?php

declare(strict_types=1);

namespace Tenant\Laravel\Internal\Runtime;

use Illuminate\Container\Container;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Container\Container as ContainerContract;
use InvalidArgumentException;
use Packman\Attributes\Internal;
use Tenant\Contracts\Context\ContextResolver;
use Tenant\Contracts\Runtime\DiagnosticSink;
use Tenant\Contracts\Runtime\ObservationSink;
use Tenant\Contracts\Verification\BindingVerifier;
use Tenant\Contracts\Verification\FacetAccessFactory;
use Tenant\Contracts\Verification\RuntimeConnectionVerifier;
use Tenant\Data\Verification\BindingVerificationInput;
use Tenant\Laravel\Configuration\TenantOptions;
use Tenant\Laravel\Contracts\Facilities\ResourceScope;
use Tenant\Laravel\Internal\Configuration\FrameworkConfig;
use Tenant\Laravel\Internal\Facilities\FacilitiesValidator;
use Tenant\Laravel\Laravel\StorageDriverRegistry;
use Tenant\Runtime\SafeTenantRuntime;

/** @internal Single owner assembly; facilities are eagerly validated and acyclic. */
#[Internal]
final class LaravelRuntimeFactory
{
    public static function build(Container $app): SafeTenantRuntime
    {
        $configRepo = FrameworkConfig::service($app, 'config', Repository::class);
        $options = FrameworkConfig::service($app, TenantOptions::class, TenantOptions::class);
        $storageDrivers = $app->bound(StorageDriverRegistry::class)
            ? FrameworkConfig::service($app, StorageDriverRegistry::class, StorageDriverRegistry::class)->drivers()
            : ['local'];
        new FacilitiesValidator($configRepo, $options, $storageDrivers)->assertValid();

        $composition = FacilityComposer::compose($app, $options);
        $observers = $app->bound('tenant.observers') ? $app->make('tenant.observers') : [];
        if (! is_array($observers) || ! array_is_list($observers)) {
            throw new InvalidArgumentException('Invalid observers');
        }
        foreach ($observers as $observer) {
            if (! $observer instanceof ObservationSink) {
                throw new InvalidArgumentException('Invalid observer');
            }
        }
        $diagnostics = $app->bound('tenant.diagnostics')
            ? FrameworkConfig::service($app, 'tenant.diagnostics', DiagnosticSink::class)
            : null;

        return new SafeTenantRuntime(
            FrameworkConfig::service($app, ContextResolver::class, ContextResolver::class),
            $composition,
            $observers,
            $diagnostics,
        );
    }

    public static function runtimeVerifier(ContainerContract $app): BindingVerifier
    {
        return VerifierResolver::runtimeVerifier($app);
    }

    public static function connectionVerifier(ContainerContract $app): RuntimeConnectionVerifier
    {
        return VerifierResolver::connectionVerifier($app);
    }

    public static function adaptVerificationInput(BindingVerificationInput $input, FacetAccessFactory $accessFactory): BindingVerificationInput
    {
        return VerifierResolver::adaptVerificationInput($input, $accessFactory);
    }

    public static function descriptor(ContainerContract $app): ResourceScope
    {
        return ActiveScopeResolver::resolve($app);
    }
}
