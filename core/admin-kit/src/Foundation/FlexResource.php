<?php

declare(strict_types=1);

namespace FlexCMS\AdminKit\Foundation;

use AzGuard\Filament\Concerns\AuthorizesResource;
use Filament\Resources\Resource;
use FlexCMS\Panels\Concerns\ScopesToActiveScope;

/**
 * Base class for AdminKit Filament 5 resources (ADR-007, K09, K10).
 * Uses `AuthorizesResource` + `ScopesToActiveScope` and disables auto-navigation by default
 * so navigation is governed strictly by `NavigationRegistry`.
 */
abstract class FlexResource extends Resource
{
    use AuthorizesResource, ScopesToActiveScope {
        ScopesToActiveScope::modifyEloquentQuery insteadof AuthorizesResource;
    }

    protected static bool $shouldRegisterNavigation = false;

    public static function shouldRegisterNavigation(): bool
    {
        return false;
    }

    public static function slotRegion(): ?string
    {
        return null;
    }

    public static function entityType(): string
    {
        $slug = static::getSlug();

        return $slug !== '' ? $slug : strtolower(class_basename(static::class));
    }
}
