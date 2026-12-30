<?php

declare(strict_types=1);

namespace FlexCMS\System\Filament;

use AzGuard\Filament\Concerns\AuthorizesPage;
use BackedEnum;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use FlexCMS\Panels\Clusters\DeveloperCluster;

final class UpdatesPage extends Page
{
    use AuthorizesPage;

    protected static ?string $cluster = DeveloperCluster::class;

    protected static ?string $slug = 'updates';

    protected static ?string $azguardKey = 'developer.updates';

    protected static bool $isLazy = false;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowUpCircle;

    protected static ?int $navigationSort = 30;

    protected string $view = 'flexcms-system::filament.updates-page';

    public static function getNavigationLabel(): string
    {
        return 'Updates';
    }

    public function getTitle(): string
    {
        return 'Release Updates';
    }
}
