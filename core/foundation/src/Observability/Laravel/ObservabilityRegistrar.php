<?php

declare(strict_types=1);

namespace Flex\Foundation\Observability\Laravel;

use Flex\Foundation\Observability\Contracts\OperationObserver;
use Flex\Foundation\Observability\Contracts\TracePropagation;
use Flex\Foundation\Observability\Internal\NullOperationObserver;
use Flex\Foundation\Observability\Internal\OpenTelemetryBridge;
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
