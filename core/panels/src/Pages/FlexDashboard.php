<?php

declare(strict_types=1);

namespace Flex\Panels\Pages;

use AzGuard\Filament\Concerns\AuthorizesPage;
use BackedEnum;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;

final class FlexDashboard extends Page
{
    use AuthorizesPage;

    #[\Override]
    protected static ?string $slug = '/';

    protected static ?string $azguardKey = 'dashboard';

    protected static bool $isLazy = false;

    #[\Override]
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedHome;

    #[\Override]
    protected static ?int $navigationSort = -10;

    #[\Override]
    protected string $view = 'flex-panels::pages.flex-dashboard';

    public static function getNavigationLabel(): string
    {
        return self::trans('admin.dashboard.title', 'Dashboard');
    }

    public function getTitle(): string
    {
        return self::trans('admin.dashboard.title', 'Dashboard');
    }

    public function getSubheading(): string
    {
        return self::trans('admin.dashboard.subtitle', 'Workspace overview');
    }

    private static function trans(string $key, string $fallback): string
    {
        if (! function_exists('app') || ! app()->bound('translator')) {
            return $fallback;
        }
        $value = __($key);

        return is_string($value) && $value !== $key ? $value : $fallback;
    }
}
