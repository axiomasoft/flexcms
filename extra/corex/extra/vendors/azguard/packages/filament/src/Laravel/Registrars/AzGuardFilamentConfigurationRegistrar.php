<?php

declare(strict_types=1);

namespace AzGuard\Filament\Laravel\Registrars;

use AzGuard\Filament\Authorization\AzGuardFilamentSurfaceGate;
use AzGuard\Filament\Internal\Exports\RefusesUnverifiableDownload;
use Closure;
use Filament\Actions\Exports\Http\Controllers\DownloadExport;
use Illuminate\Container\Container;
use Illuminate\Contracts\Foundation\Application;
use Packman\Attributes\Internal;
use Packman\Filament\Contracts\FilamentSurfaceGate;
use Packman\Foundation\Contracts\PackageRegistrar;

#[Internal('Registers AzGuard Filament surface gate and export download guard.')]
final class AzGuardFilamentConfigurationRegistrar implements PackageRegistrar
{
    public const string FALLBACK_GATE = 'azguard.filament.packman_surface_gate';

    public function register(Application $app): void
    {
        // Preserve Packman's default surface gate registered by FilamentBindingsRegistrar so standalone
        // Packman panels without an AzGuard binding keep Packman's own Gate and policy enforcement.
        if ($app instanceof Container && ! $app->bound(self::FALLBACK_GATE)) {
            $previous = self::previousSurfaceGate($app);

            if ($previous !== null) {
                $app->scoped(self::FALLBACK_GATE, $previous);
            }
        }

        // Replace an earlier Packman fallback; its scopedIf also preserves this binding when discovered later.
        $app->scoped(FilamentSurfaceGate::class, AzGuardFilamentSurfaceGate::class);
        $app->bindIf(DownloadExport::class, RefusesUnverifiableDownload::class);
    }

    public function boot(Application $app): void {}

    /** @return (Closure(mixed...): mixed)|null */
    private static function previousSurfaceGate(Container $container): ?Closure
    {
        $binding = $container->getBindings()[FilamentSurfaceGate::class] ?? null;
        $previous = is_array($binding) ? ($binding['concrete'] ?? null) : null;

        return $previous instanceof Closure ? $previous : null;
    }
}
