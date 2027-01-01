<?php

declare(strict_types=1);

namespace Flex\System\Filament;

use AzGuard\Filament\Concerns\AuthorizesPage;
use BackedEnum;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Flex\Panels\Clusters\DeveloperCluster;

final class DoctorPage extends Page
{
    use AuthorizesPage;

    #[\Override]
    protected static ?string $cluster = DeveloperCluster::class;

    #[\Override]
    protected static ?string $slug = 'doctor';

    protected static ?string $azguardKey = 'developer.doctor';

    protected static bool $isLazy = false;

    #[\Override]
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedHeart;

    #[\Override]
    protected static ?int $navigationSort = 10;

    #[\Override]
    protected string $view = 'flexcms-system::filament.doctor-page';

    public static function getNavigationLabel(): string
    {
        return 'Doctor';
    }

    public function getTitle(): string
    {
        return 'System Doctor';
    }
}
