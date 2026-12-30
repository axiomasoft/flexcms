<?php

declare(strict_types=1);

namespace FlexCMS\Content\Filament;

use AzGuard\Filament\Concerns\AuthorizesPage;
use BackedEnum;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use FlexCMS\Panels\Registries\NavigationRegistry;

final class SectionsPage extends Page
{
    use AuthorizesPage;

    protected static ?string $slug = 'sections';

    protected static ?string $azguardKey = 'sections';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedSquares2x2;

    protected static ?int $navigationSort = 13;

    protected string $view = 'content::filament.sections-page';

    public static function getNavigationGroup(): string
    {
        return NavigationRegistry::GROUP_CONTENT;
    }

    public static function getNavigationLabel(): string
    {
        return 'Shared Sections';
    }

    public function getTitle(): string
    {
        return 'Shared Sections';
    }
}
