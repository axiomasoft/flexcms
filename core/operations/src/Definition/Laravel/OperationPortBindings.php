<?php

declare(strict_types=1);

namespace Flex\Operations\Definition\Laravel;

use Flex\Foundation\Modules\Compiler\CompiledRegistryStore;
use Flex\Foundation\Modules\Discovery\ModuleDiscoverer;
use Flex\Operations\Definition\Contracts\OperationRegistry;
use Flex\Operations\Definition\Internal\OperationRegistry as CompiledOperations;
use Flex\Operations\Errors\Contracts\ErrorMapping;
use Flex\Operations\Errors\Internal\ErrorMapper;
use Flex\Operations\Invocation\Contracts\EffectiveCapabilities;
use Flex\Operations\Invocation\Internal\CapabilityResolver;
use Flex\Operations\OpenApi\Contracts\OpenApiDocuments;
use Flex\Operations\OpenApi\Internal\OpenApiDocumentGenerator;
use Flex\Operations\Versioning\Contracts\ApiProfiles;
use Flex\Operations\Versioning\Internal\ApiProfileFactory;
use Illuminate\Contracts\Foundation\Application;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Packman\Modules\Contracts\Registry\ModuleRegistry;

/** Registers the owning package's call ports with their private implementations. */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final class OperationPortBindings
{
    public static function register(Application $app): void
    {
        $app->bind(OpenApiDocuments::class, static fn (Application $app): OpenApiDocuments => $app->make(OpenApiDocumentGenerator::class));
        $app->bind(EffectiveCapabilities::class, static fn (Application $app): EffectiveCapabilities => $app->make(CapabilityResolver::class));
        $app->bind(ApiProfiles::class, static fn (Application $app): ApiProfiles => $app->make(ApiProfileFactory::class));
        $app->bind(ErrorMapping::class, static fn (Application $app): ErrorMapping => $app->make(ErrorMapper::class));
        $app->scoped(OperationRegistry::class, static fn (Application $app): CompiledOperations => new CompiledOperations(
            modules: $app->make(ModuleRegistry::class),
            compiledModules: $app->bound(CompiledRegistryStore::class) ? $app->make(CompiledRegistryStore::class) : null,
            discoverer: $app->bound(ModuleDiscoverer::class) ? $app->make(ModuleDiscoverer::class) : null,
        ));

    }
}
