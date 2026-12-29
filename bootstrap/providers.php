<?php

declare(strict_types=1);

use App\Providers\Filament\AdminPanelProvider;
use AzGuard\Audit\AuditServiceProvider;
use AzGuard\AzGuardServiceProvider;
use AzGuard\Filament\AzGuardFilamentServiceProvider;
use AzGuard\Scopes\ScopesServiceProvider;
use BladeUI\Icons\BladeIconsServiceProvider;
use CoreX\CoreServiceProvider;
use CoreX\Modules\ModulesServiceProvider;
use CoreX\Panels\PanelsServiceProvider;
use CoreX\Schema\SchemaServiceProvider;
use Filament\Actions\ActionsServiceProvider;
use Filament\FilamentServiceProvider;
use Filament\Forms\FormsServiceProvider;
use Filament\Notifications\NotificationsServiceProvider;
use Filament\Schemas\SchemasServiceProvider;
use Filament\Support\SupportServiceProvider;
use Filament\Tables\TablesServiceProvider;
use Filament\Widgets\WidgetsServiceProvider;
use FlexCMS\Extensions\ExtensionsServiceProvider;
use FlexCMS\Site\AzGuard\AdminAzGuardPanelProvider;
use FlexCMS\Site\SiteServiceProvider;
use Livewire\LivewireServiceProvider;
use Packman\Filament\PackmanFilamentServiceProvider;

return [
    BladeIconsServiceProvider::class,
    LivewireServiceProvider::class,
    SupportServiceProvider::class,
    ActionsServiceProvider::class,
    SchemasServiceProvider::class,
    FormsServiceProvider::class,
    NotificationsServiceProvider::class,
    TablesServiceProvider::class,
    WidgetsServiceProvider::class,
    FilamentServiceProvider::class,
    CoreServiceProvider::class,
    ModulesServiceProvider::class,
    SchemaServiceProvider::class,
    PanelsServiceProvider::class,
    PackmanFilamentServiceProvider::class,
    AzGuardServiceProvider::class,
    AuditServiceProvider::class,
    ScopesServiceProvider::class,
    AzGuardFilamentServiceProvider::class,
    SiteServiceProvider::class,
    AdminAzGuardPanelProvider::class,
    AdminPanelProvider::class,
    ExtensionsServiceProvider::class,
];
