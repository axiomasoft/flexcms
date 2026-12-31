<?php

declare(strict_types=1);

namespace Flex\Panels\Security;

use Filament\Facades\Filament;
use Illuminate\Contracts\Auth\Access\Authorizable;

/**
 * Decides the permission strings that panel contributions declare (`NavItemContribution::$requiredPermission`,
 * `SlotContribution::$permission`, `ScopedSearchProvider::requiredPermission()`) for the user signed in to the
 * current panel. Denies when there is no panel, no user, or a user that cannot be authorized.
 */
final class PanelPermissions
{
    public static function allows(string $permission): bool
    {
        if (! app()->bound('auth')) {
            return false;
        }

        $user = Filament::getCurrentOrDefaultPanel()?->auth()->user();

        return $user instanceof Authorizable && $user->can($permission);
    }
}
