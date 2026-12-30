<?php

declare(strict_types=1);

namespace FlexCMS\Operations\Definition\Laravel;

use FlexCMS\Operations\Definition\Contracts\OperationRegistry;
use FlexCMS\Operations\Definition\Internal\OperationRegistry as CompiledOperations;
use FlexCMS\Operations\Errors\Contracts\ErrorMapping;
use FlexCMS\Operations\Errors\Internal\ErrorMapper;
use FlexCMS\Operations\Invocation\Contracts\EffectiveCapabilities;
use FlexCMS\Operations\Invocation\Internal\CapabilityResolver;
use FlexCMS\Operations\OpenApi\Contracts\OpenApiDocuments;
use FlexCMS\Operations\OpenApi\Internal\OpenApiDocumentGenerator;
use FlexCMS\Operations\Versioning\Contracts\ApiProfiles;
use FlexCMS\Operations\Versioning\Internal\ApiProfileFactory;
use Illuminate\Contracts\Foundation\Application;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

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
        $app->scoped(OperationRegistry::class, CompiledOperations::class);

    }
}
