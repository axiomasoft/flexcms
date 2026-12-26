<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Filament\Widgets\SiteOverviewWidget;
use BackedEnum;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use FlexCMS\Sites\Admin\Contracts\RequiresSiteRight;
use Illuminate\Contracts\Support\Htmlable;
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

    public static function getNavigationLabel(): string|Htmlable
    {
        return __('admin.dashboard.title');
    }

    public function getTitle(): string|Htmlable
    {
        return __('admin.dashboard.title');
    }

    public function getSubheading(): string|Htmlable|null
    {
        return __('admin.dashboard.subtitle');
    }

    /** @return list<class-string> */
    protected function getHeaderWidgets(): array
    {
        return [
            SiteOverviewWidget::class,
        ];
    }
}
