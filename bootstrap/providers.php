<?php

declare(strict_types=1);

use App\Providers\Filament\AdminPanelProvider;
use AzGuard\Audit\AuditServiceProvider;
use AzGuard\AzGuardServiceProvider;
use AzGuard\Filament\AzGuardFilamentServiceProvider;
use AzGuard\Scopes\ScopesServiceProvider;
use BladeUI\Icons\BladeIconsServiceProvider;
use Filament\Actions\ActionsServiceProvider;
use Filament\FilamentServiceProvider;
use Filament\Forms\FormsServiceProvider;
use Filament\Notifications\NotificationsServiceProvider;
use Filament\Schemas\SchemasServiceProvider;
use Filament\Support\SupportServiceProvider;
use Filament\Tables\TablesServiceProvider;
use Filament\Widgets\WidgetsServiceProvider;
use FlexCMS\Access\AccessServiceProvider;
use FlexCMS\Blocks\BlocksServiceProvider;
use FlexCMS\Content\ContentServiceProvider;
use FlexCMS\Dam\MediaServiceProvider as CoreMediaServiceProvider;
use FlexCMS\Extensions\ExtensionsServiceProvider;
use FlexCMS\Forms\FormsServiceProvider as CmsFormsServiceProvider;
use FlexCMS\Foundation\CoreServiceProvider;
use FlexCMS\Foundation\Modules\ModulesServiceProvider;
use FlexCMS\Identity\AzGuard\AdminAzGuardPanelProvider;
use FlexCMS\Identity\IdentityServiceProvider;
use FlexCMS\Media\MediaServiceProvider as CmsMediaServiceProvider;
use FlexCMS\Migrate\MigrateServiceProvider;
use FlexCMS\Operations\OperationsServiceProvider;
use FlexCMS\Panels\PanelsServiceProvider;
use FlexCMS\Publication\PublicationServiceProvider;
use FlexCMS\Render\RenderServiceProvider;
use FlexCMS\Runtime\RuntimeServiceProvider;
use FlexCMS\Schema\SchemaServiceProvider;
use FlexCMS\Setup\SetupServiceProvider;
use FlexCMS\Site\SiteServiceProvider;
use FlexCMS\System\SystemServiceProvider;
use FlexCMS\Tools\ToolsServiceProvider;
use FlexCMS\Trust\TrustServiceProvider;
use Illuminate\Support\ServiceProvider;
use Livewire\LivewireServiceProvider;
use Packman\Filament\PackmanFilamentServiceProvider;
use Vaulter\Media\VaulterMediaServiceProvider;
use Vaulter\VaulterServiceProvider;

/** @var list<class-string<ServiceProvider>> $candidates */
$candidates = [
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
    AccessServiceProvider::class,
    OperationsServiceProvider::class,
    RuntimeServiceProvider::class,
    ToolsServiceProvider::class,
    VaulterServiceProvider::class,
    VaulterMediaServiceProvider::class,
    CoreMediaServiceProvider::class,
    PanelsServiceProvider::class,
    PackmanFilamentServiceProvider::class,
    AzGuardServiceProvider::class,
    AuditServiceProvider::class,
    ScopesServiceProvider::class,
    AzGuardFilamentServiceProvider::class,
    IdentityServiceProvider::class,
    SiteServiceProvider::class,
    AdminAzGuardPanelProvider::class,
    AdminPanelProvider::class,
    TrustServiceProvider::class,
    SetupServiceProvider::class,
    SystemServiceProvider::class,
    BlocksServiceProvider::class,
    RenderServiceProvider::class,
    CmsMediaServiceProvider::class,
    ContentServiceProvider::class,
    PublicationServiceProvider::class,
    CmsFormsServiceProvider::class,
    ExtensionsServiceProvider::class,
    MigrateServiceProvider::class,
];

return array_values(array_filter(
    $candidates,
    static fn (string $provider): bool => class_exists($provider),
));
