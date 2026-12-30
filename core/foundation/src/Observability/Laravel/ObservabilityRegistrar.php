<?php

declare(strict_types=1);

namespace FlexCMS\Foundation\Observability\Laravel;

use FlexCMS\Foundation\Observability\Contracts\OperationObserver;
use FlexCMS\Foundation\Observability\Contracts\TracePropagation;
use FlexCMS\Foundation\Observability\Internal\NullOperationObserver;
use FlexCMS\Foundation\Observability\Internal\OpenTelemetryBridge;
use Illuminate\Contracts\Foundation\Application;
use Override;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Packman\Foundation\Contracts\PackageRegistrar;

/** Composition of the kernel module; the public provider delegates here. */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final class ObservabilityRegistrar implements PackageRegistrar
{
    #[Override]
    public function register(Application $app): void
    {
        $app->bind(TracePropagation::class, static fn (Application $app): TracePropagation => $app->make(OpenTelemetryBridge::class));
        $app->instance(OperationObserver::class, new NullOperationObserver);
    }

    #[Override]
    public function boot(Application $app): void {}
}
