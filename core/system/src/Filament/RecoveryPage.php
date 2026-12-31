<?php

declare(strict_types=1);

namespace Flex\System\Filament;

use AzGuard\Filament\Concerns\AuthorizesPage;
use BackedEnum;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Flex\Panels\Clusters\DeveloperCluster;

final class RecoveryPage extends Page
{
    use AuthorizesPage;

    protected static ?string $cluster = DeveloperCluster::class;

    protected static ?string $slug = 'recovery';

    protected static ?string $azguardKey = 'developer.recovery';

    protected static bool $isLazy = false;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedShieldCheck;

    protected static ?int $navigationSort = 40;

    protected string $view = 'flexcms-system::filament.recovery-page';

    public static function getNavigationLabel(): string
    {
        return 'Recovery';
    }

    public function getTitle(): string
    {
        return 'PITR Recovery';
    }
}
