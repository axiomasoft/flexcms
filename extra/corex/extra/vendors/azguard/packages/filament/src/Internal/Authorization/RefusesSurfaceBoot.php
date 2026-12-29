<?php

declare(strict_types=1);

namespace AzGuard\Filament\Internal\Authorization;

use AzGuard\Filament\Authorization\FilamentGate;
use AzGuard\Filament\Concerns\AuthorizesPage;
use AzGuard\Filament\Concerns\AuthorizesWidget;
use AzGuard\Filament\Internal\Reflection\ClassTraits;
use Filament\Pages\Page;
use Filament\Resources\Pages\Page as ResourcePage;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Widgets\Widget;
use Illuminate\Contracts\Foundation\Application;
use Livewire\ComponentHook;
use Livewire\EventBus;
use Packman\Attributes\Internal;
use Packman\Filament\PackmanFilamentServiceProvider;
use WeakMap;

/**
 * Runs before Livewire's own lifecycle hook, so a refused component does not execute its boot().
 *
 * @internal
 */
#[Internal]
final class RefusesSurfaceBoot extends ComponentHook
{
    /** @var WeakMap<object, bool>|null */
    private static ?WeakMap $owned = null;

    /**
     * Fixes whether AzGuard owns the Livewire surface boot hook for an application during initial boot so a later
     * PackmanFilamentServiceProvider registration after Livewire booted cannot disable this active hook.
     */
    public static function fixOwner(Application $app, bool $azguardOwns): bool
    {
        self::$owned ??= new WeakMap;

        self::$owned[$app] ??= $azguardOwns;

        return self::$owned[$app];
    }

    /**
     * Propagates the fixed owner to Livewire's shared EventBus singleton so cloned request sandboxes keep the same
     * boot hook ownership without re-checking providers dynamically.
     */
    public static function bindEventBus(Application $app, bool $azguardOwns): void
    {
        if (! $app->bound(EventBus::class)) {
            return;
        }

        $bus = $app->make(EventBus::class);
        self::$owned ??= new WeakMap;

        self::$owned[$bus] ??= $azguardOwns;
    }

    public function mount(): void
    {
        $this->refuse();
    }

    public function hydrate(): void
    {
        $this->refuse();
    }

    private function refuse(): void
    {
        if (! self::owns(app())) {
            return;
        }

        $component = $this->component;

        if ($component instanceof RelationManager) {
            RefusesSurfaceCalls::refuseRelationManager($component);

            return;
        }

        if ($component instanceof Page && ! $component instanceof ResourcePage) {
            $context = FilamentContext::serving();

            if ($context?->enforced() !== true || $context->excludes('pages', $component::class)) {
                return;
            }
            abort_unless(ClassTraits::keepsMethods($component, AuthorizesPage::class, ['canAccess']), 403);
            abort_unless(FilamentGate::page($component::class)->allowed(), 403);

            return;
        }

        if (! $component instanceof Widget) {
            return;
        }
        $context = FilamentContext::serving();

        if ($context?->enforced() !== true || $context->excludes('widgets', $component::class)) {
            return;
        }
        abort_unless(ClassTraits::has($component, AuthorizesWidget::class), 403);
        abort_unless(FilamentGate::widget($component::class)->allowed(), 403);
    }

    private static function owns(Application $app): bool
    {
        self::$owned ??= new WeakMap;

        if (isset(self::$owned[$app])) {
            return self::$owned[$app];
        }

        if ($app->bound(EventBus::class)) {
            $bus = $app->make(EventBus::class);

            if (isset(self::$owned[$bus])) {
                return self::$owned[$app] = self::$owned[$bus];
            }
        }

        return self::$owned[$app] = $app->getProviders(PackmanFilamentServiceProvider::class) === [];
    }
}
