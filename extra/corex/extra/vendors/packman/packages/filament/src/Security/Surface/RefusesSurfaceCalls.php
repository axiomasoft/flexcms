<?php

declare(strict_types=1);

namespace Packman\Filament\Security\Surface;

use Filament\Pages\Page;
use Filament\Resources\Pages\Page as ResourcePage;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Widgets\Widget;
use Packman\Attributes\Internal;
use Packman\Filament\Concerns\Authorization\AuthorizesPage;
use Packman\Filament\Concerns\Authorization\AuthorizesRelationManager;
use Packman\Filament\Concerns\Authorization\AuthorizesWidget;
use Packman\Filament\Internal\Reflection\ClassTraits;
use Packman\Filament\Internal\Surface\FilamentContext;
use Packman\Filament\Security\Authorization\FilamentGate;

/**
 * Refuses direct Livewire method calls against unauthorized relation managers, widgets, and pages.
 */
#[Internal]
final class RefusesSurfaceCalls
{
    public static function refuseRelationManager(RelationManager $component): void
    {
        $context = FilamentContext::serving();

        if ($context?->enforced() !== true) {
            return;
        }

        $owner = FilamentContext::ownerOf($component);

        abort_unless(is_array($owner), 403);

        if ($context->excludes('resources', $owner[0])) {
            return;
        }

        abort_unless(
            ClassTraits::keepsMethods($component, AuthorizesRelationManager::class, ['canViewForRecord', 'getAuthorizationResponse', 'makeTable']),
            403,
        );
        abort_unless(FilamentContext::relationResource($component::class) !== null, 403);
        abort_unless($owner[1]::class === $owner[0]::getModel() && $owner[1]->getKey() !== null, 403);
        abort_unless(FilamentGate::resource($owner[0], 'view', $owner[1])->allowed(), 403);
        abort_unless($component::canViewForRecord($owner[1], $component->getPageClass()), 403);
    }

    public function __invoke(object $component): void
    {
        if ($component instanceof RelationManager) {
            self::refuseRelationManager($component);

            return;
        }

        $context = FilamentContext::serving();

        if ($context?->enforced() !== true) {
            return;
        }

        if ($component instanceof Widget) {
            if ($context->excludes('widgets', $component::class)) {
                return;
            }

            abort_unless(ClassTraits::keepsMethods($component, AuthorizesWidget::class, ['canView']), 403);
            abort_unless(FilamentGate::widget($component::class)->allowed(), 403);

            return;
        }

        if ($component instanceof Page && ! $component instanceof ResourcePage) {
            if ($context->excludes('pages', $component::class)) {
                return;
            }

            abort_unless(ClassTraits::keepsMethods($component, AuthorizesPage::class, ['canAccess']), 403);
            abort_unless(FilamentGate::page($component::class)->allowed(), 403);
        }
    }
}
