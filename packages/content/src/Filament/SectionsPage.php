<?php

declare(strict_types=1);

namespace Flex\Content\Filament;

use AzGuard\Filament\Concerns\AuthorizesPage;
use BackedEnum;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Flex\Panels\Registries\NavigationRegistry;

final class SectionsPage extends Page
{
    use AuthorizesPage;

    #[\Override]
    protected static ?string $slug = 'sections';

    protected static ?string $azguardKey = 'sections';

    #[\Override]
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedSquares2x2;

    #[\Override]
    protected static ?int $navigationSort = 13;

    #[\Override]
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
