<?php

declare(strict_types=1);

namespace FlexCMS\Foundation\Data\Laravel;

use FlexCMS\Foundation\Config\Data\CoreOptions;
use FlexCMS\Foundation\Data\Contracts\DataScopeAuthorizer;
use FlexCMS\Foundation\Data\Contracts\DataScopeCodec;
use FlexCMS\Foundation\Data\Contracts\FieldUsePolicy;
use FlexCMS\Foundation\Data\Internal\ArrayDataScopeCodec;
use FlexCMS\Foundation\Data\Internal\DenyDataScopeAuthorizer;
use Illuminate\Contracts\Foundation\Application;
use Override;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Packman\Config\Laravel\ConfiguredImplementation;
use Packman\Foundation\Contracts\PackageRegistrar;

/** Composition of the kernel module; the public provider delegates here. */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final class DataRegistrar implements PackageRegistrar
{
    #[Override]
    public function register(Application $app): void
    {
        $app->scoped(FieldUsePolicy::class, DenyDataScopeAuthorizer::class);
        $app->scoped(DataScopeAuthorizer::class, static fn (Application $app): DataScopeAuthorizer => ConfiguredImplementation::resolve(app: $app, contract: DataScopeAuthorizer::class, implementation: $app->make(CoreOptions::class)->dataScopeAuthorizer));
        $app->singleton(DataScopeCodec::class, ArrayDataScopeCodec::class);
    }

    #[Override]
    public function boot(Application $app): void {}
}
