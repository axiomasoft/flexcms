<?php

declare(strict_types=1);

namespace FlexCMS\Access\Laravel;

use AzGuard\AzGuard;
use AzGuard\Panels\PanelBuilder;
use FlexCMS\Access\Sources\ModuleManifestPermissionSource;
use Illuminate\Contracts\Foundation\Application;
use Override;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Packman\Foundation\Contracts\PackageRegistrar;

#[Spi(kind: SpiKind::Call, since: '1.0')]
final class AccessIntegrationRegistrar implements PackageRegistrar
{
    #[Override]
    public function register(Application $app): void {}

    #[Override]
    public function boot(Application $app): void
    {
        $options = $app->make(AuthOptions::class);
        if (! $app->bound(AzGuard::class)) {
            return;
        }

        $source = $app->make(ModuleManifestPermissionSource::class);
        $app->make(AzGuard::class)->configurePanel($options->panel, static function (PanelBuilder $builder) use ($source): void {
            $builder->permissions([$source]);
        });
    }
}
