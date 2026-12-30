<?php

declare(strict_types=1);

namespace Packman\Filament\Laravel;

use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Container\BindingResolutionException;
use Illuminate\Contracts\Encryption\StringEncrypter;
use Illuminate\Contracts\Foundation\Application;
use Override;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Packman\Config\Laravel\ConfigSectionRegistration;
use Packman\Filament\Contracts\FilamentSurfaceGate;
use Packman\Filament\Forms\BindingEditor;
use Packman\Filament\Internal\Configuration\FilamentOptions;
use Packman\Filament\Internal\Surface\DefaultFilamentSurfaceGate;
use Packman\Filament\PackmanFilamentPlugin;
use Packman\Foundation\Contracts\PackageRegistrar;
use Packman\Panels\Contracts\Admission\PanelAdmitter;
use Packman\Panels\Contracts\Registry\PanelRegistry;
use Packman\Panels\Contracts\Subjects\PanelFormProjector;
use Packman\Panels\Contracts\Subjects\SubjectChainResolver;
use Psr\Clock\ClockInterface;

/**
 * Service container composition for `axiomasoft/packman-filament`.
 */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final class FilamentBindingsRegistrar implements PackageRegistrar
{
    #[Override]
    public function register(Application $app): void
    {
        $app->singletonIf(FilamentOptions::class, static fn (Application $app): FilamentOptions => self::resolveOptions($app));

        ConfigSectionRegistration::registerValidator(
            $app,
            FilamentOptions::class,
            static function () use ($app): void {
                self::resolveOptions($app);
            },
        );

        $app->scopedIf(FilamentSurfaceGate::class, static fn (Application $app): FilamentSurfaceGate => new DefaultFilamentSurfaceGate(
            gate: $app->make(Gate::class),
            panels: $app->bound(PanelRegistry::class) ? $app->make(PanelRegistry::class) : null,
            admission: self::resolvePanelAdmitter($app),
            container: $app,
        ));

        $app->bindIf(PackmanFilamentPlugin::class, static fn (Application $app): PackmanFilamentPlugin => new PackmanFilamentPlugin(
            options: $app->make(FilamentOptions::class),
        ));

        $app->bindIf(BindingEditor::class, static fn (Application $app): BindingEditor => new BindingEditor(
            panels: $app->make(PanelRegistry::class),
            projector: $app->make(PanelFormProjector::class),
            subjects: $app->make(SubjectChainResolver::class),
            clock: $app->bound(ClockInterface::class) ? $app->make(ClockInterface::class) : null,
            encrypter: $app->bound(StringEncrypter::class) ? $app->make(StringEncrypter::class) : null,
        ));
    }

    #[Override]
    public function boot(Application $app): void
    {
        $app->make(FilamentOptions::class);
    }

    private static function resolveOptions(Application $app): FilamentOptions
    {
        if (! $app->bound(Repository::class)) {
            return FilamentOptions::fromArray([]);
        }

        $config = $app->make(Repository::class);
        $primary = (array) $config->get('packman-filament', []);
        $scoped = (array) $config->get('packman.filament', []);
        /** @var array<string, mixed> $merged */
        $merged = array_replace_recursive($primary, $scoped);

        return FilamentOptions::fromArray($merged);
    }

    private static function resolvePanelAdmitter(Application $app): ?PanelAdmitter
    {
        if (! $app->bound(PanelAdmitter::class)) {
            return null;
        }

        try {
            return $app->make(PanelAdmitter::class);
        } catch (BindingResolutionException) {
            return null;
        }
    }
}
