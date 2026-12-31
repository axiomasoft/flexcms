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

    protected static ?string $cluster = DeveloperCluster::class;

    protected static ?string $slug = 'doctor';

    protected static ?string $azguardKey = 'developer.doctor';

    protected static bool $isLazy = false;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedHeart;

    protected static ?int $navigationSort = 10;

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
