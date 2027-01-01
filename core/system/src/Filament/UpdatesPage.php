<?php

declare(strict_types=1);

namespace Flex\System\Filament;

use AzGuard\Filament\Concerns\AuthorizesPage;
use BackedEnum;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Flex\Panels\Clusters\DeveloperCluster;

final class UpdatesPage extends Page
{
    use AuthorizesPage;

    #[\Override]
    protected static ?string $cluster = DeveloperCluster::class;

    #[\Override]
    protected static ?string $slug = 'updates';

    protected static ?string $azguardKey = 'developer.updates';

    protected static bool $isLazy = false;

    #[\Override]
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowUpCircle;

    #[\Override]
    protected static ?int $navigationSort = 30;

    #[\Override]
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
