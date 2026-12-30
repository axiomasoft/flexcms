<?php

declare(strict_types=1);

namespace AzGuard\Filament\Pages;

use AzGuard\Diagnostics\PanelOverview;
use AzGuard\Filament\AzGuardPlugin;
use AzGuard\Filament\Concerns\AuthorizesPage;
use Filament\Pages\Page;
use Livewire\Attributes\Locked;
use Override;
use Packman\Attributes\Api;
use UnitEnum;

/**
 * Every AzGuard panel with its effective settings and where each value came from, its sources and plugins, and the
 * schema of its permissions. It shows what `azguard:panels:list --settings --sources --schema` prints and changes
 * nothing; a panel without a database source is listed here though no editor offers it.
 *
 * Its permission is `pages.azguard-panels` in the guard panel.
 */
#[Api(since: '1.0')]
final class PanelsPage extends Page
{
    use AuthorizesPage;

    #[Override]
    protected static ?string $slug = 'azguard-panels';

    #[Override]
    protected static ?string $title = 'Panels';

    #[Override]
    protected static string|UnitEnum|null $navigationGroup = 'AzGuard';

    #[Override]
    protected string $view = 'azguard-filament::pages.panels';

    /** @var list<array<string, mixed>> */
    #[Locked]
    public array $panels = [];

    public static function getNavigationGroup(): string|UnitEnum|null
    {
        return AzGuardPlugin::resolvedNavigationGroup();
    }

    public static function getNavigationSort(): ?int
    {
        return AzGuardPlugin::resolvedNavigationSort(4);
    }

    public function mount(): void
    {
        $this->panels = app(PanelOverview::class)->all(settings: true, sources: true, schema: true);
    }
}
