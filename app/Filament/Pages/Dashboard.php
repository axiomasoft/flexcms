<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Filament\Widgets\SiteOverviewWidget;
use BackedEnum;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use FlexCMS\Sites\Admin\Contracts\RequiresSiteRight;
use Packman\Filament\Concerns\Authorization\AuthorizesPage;

final class Dashboard extends Page implements RequiresSiteRight
{
    use AuthorizesPage;

    protected static ?string $slug = '/';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedHome;

    protected static ?int $navigationSort = -10;

    protected string $view = 'filament.pages.dashboard';

    public static function siteRight(): string
    {
        return 'panel';
    }

    public static function getNavigationLabel(): string
    {
        return self::trans('admin.dashboard.title');
    }

    public function getTitle(): string
    {
        return self::trans('admin.dashboard.title');
    }

    public function getSubheading(): string
    {
        return self::trans('admin.dashboard.subtitle');
    }

    /** @return list<class-string<SiteOverviewWidget>> */
    protected function getHeaderWidgets(): array
    {
        return [
            SiteOverviewWidget::class,
        ];
    }

    private static function trans(string $key): string
    {
        $value = __($key);

        return is_string($value) ? $value : $key;
    }
}
