<?php

declare(strict_types=1);

namespace FlexCMS\AdminKit\Foundation;

use AzGuard\Filament\Concerns\AuthorizesPage;
use Filament\Pages\Page;

/**
 * Base class for declarative AdminKit pages (ADR-007, K09, K10).
 * Navigation is registered declaratively via `NavigationRegistry` (`shouldRegisterNavigation(): false`)
 * so sidebar groups never duplicate.
 */
abstract class FlexPage extends Page
{
    use AuthorizesPage;

    protected static bool $shouldRegisterNavigation = false;

    public static function shouldRegisterNavigation(): bool
    {
        return false;
    }
}
