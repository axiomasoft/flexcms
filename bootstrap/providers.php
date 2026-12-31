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
use Flex\Access\AccessServiceProvider;
use Flex\Blocks\BlocksServiceProvider;
use Flex\Bundle\BundleServiceProvider;
use Flex\Chat\ChatServiceProvider;
use Flex\Content\ContentServiceProvider;
use Flex\Dam\MediaServiceProvider as CoreMediaServiceProvider;
use Flex\Extensions\ExtensionsServiceProvider;
use Flex\Forms\FormsServiceProvider as CmsFormsServiceProvider;
use Flex\Foundation\CoreServiceProvider;
use Flex\Foundation\Modules\ModulesServiceProvider;
use Flex\Identity\AzGuard\AdminAzGuardPanelProvider;
use Flex\Identity\IdentityServiceProvider;
use Flex\Media\MediaServiceProvider as CmsMediaServiceProvider;
use Flex\Operations\OperationsServiceProvider;
use Flex\Panels\PanelsServiceProvider;
use Flex\Publication\PublicationServiceProvider;
use Flex\Render\RenderServiceProvider;
use Flex\Runtime\RuntimeServiceProvider;
use Flex\Schema\SchemaServiceProvider;
use Flex\Seo\SeoServiceProvider;
use Flex\Setup\SetupServiceProvider;
use Flex\Site\SiteServiceProvider;
use Flex\System\SystemServiceProvider;
use Flex\Tools\ToolsServiceProvider;
use Flex\Trust\TrustServiceProvider;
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
    SeoServiceProvider::class,
    BundleServiceProvider::class,
    CmsFormsServiceProvider::class,
    ExtensionsServiceProvider::class,
    ChatServiceProvider::class,
];

return array_values(array_filter(
    $candidates,
    static fn (string $provider): bool => class_exists($provider),
));
