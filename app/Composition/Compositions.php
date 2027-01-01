<?php

declare(strict_types=1);

namespace App\Composition;

use App\Composition\Search\PublishedSearchServiceProvider;
use App\Composition\Tenancy\AccountAuthorizationServiceProvider;
use App\Providers\ExtensionsProfileProvider;
use App\Providers\Filament\AdminPanelProvider;
use AzGuard\Audit\AuditServiceProvider;
use AzGuard\AzGuardServiceProvider;
use AzGuard\Filament\AzGuardFilamentServiceProvider;
use AzGuard\Scopes\ScopesServiceProvider;
use BladeUI\Heroicons\BladeHeroiconsServiceProvider;
use BladeUI\Icons\BladeIconsServiceProvider;
use Filament\Actions\ActionsServiceProvider;
use Filament\FilamentServiceProvider;
use Filament\Forms\FormsServiceProvider;
use Filament\Notifications\NotificationsServiceProvider as FilamentNotificationsServiceProvider;
use Filament\Schemas\SchemasServiceProvider;
use Filament\Support\SupportServiceProvider;
use Filament\Tables\TablesServiceProvider;
use Filament\Widgets\WidgetsServiceProvider;
use Flex\Access\AccessServiceProvider;
use Flex\AdminKit\AdminKitServiceProvider;
use Flex\Blocks\BlocksServiceProvider;
use Flex\Bundle\BundleServiceProvider;
use Flex\Chat\ChatServiceProvider;
use Flex\Content\ContentServiceProvider;
use Flex\CustomFields\CustomFieldsServiceProvider;
use Flex\Dam\MediaServiceProvider as CoreMediaServiceProvider;
use Flex\Extensions\ExtensionsServiceProvider;
use Flex\Forms\FormsServiceProvider as CmsFormsServiceProvider;
use Flex\Foundation\CoreServiceProvider;
use Flex\Foundation\Modules\ModulesServiceProvider;
use Flex\Identity\AzGuard\AdminAzGuardPanelProvider;
use Flex\Identity\IdentityServiceProvider;
use Flex\ImportExport\ImportExportServiceProvider;
use Flex\Intl\IntlDeferredServiceProvider;
use Flex\Intl\IntlServiceProvider;
use Flex\Media\MediaServiceProvider as CmsMediaServiceProvider;
use Flex\Notifications\NotificationsServiceProvider;
use Flex\Operations\OperationsServiceProvider;
use Flex\Panels\PanelsServiceProvider;
use Flex\Publication\PublicationServiceProvider;
use Flex\Render\RenderServiceProvider;
use Flex\Runtime\RuntimeServiceProvider;
use Flex\Scheduler\SchedulerServiceProvider;
use Flex\Schema\SchemaServiceProvider;
use Flex\Search\SearchServiceProvider;
use Flex\Seo\SeoServiceProvider;
use Flex\Setup\SetupServiceProvider;
use Flex\Site\SiteServiceProvider;
use Flex\System\SystemServiceProvider;
use Flex\Tenancy\TenancyServiceProvider;
use Flex\Tools\ToolsServiceProvider;
use Flex\Trust\TrustServiceProvider;
use Flex\Webhooks\WebhooksServiceProvider;
use Flex\Workflow\WorkflowServiceProvider;
use Illuminate\Support\ServiceProvider;
use InvalidArgumentException;
use Livewire\LivewireServiceProvider;
use Packman\Filament\PackmanFilamentServiceProvider;
use Vaulter\Media\VaulterMediaServiceProvider;
use Vaulter\VaulterServiceProvider;

final class Compositions
{
    /** @return list<class-string<ServiceProvider>> */
    private static function uiProviders(): array
    {
        return [
            BladeIconsServiceProvider::class,
            BladeHeroiconsServiceProvider::class,
            LivewireServiceProvider::class,
            SupportServiceProvider::class,
            ActionsServiceProvider::class,
            SchemasServiceProvider::class,
            FormsServiceProvider::class,
            FilamentNotificationsServiceProvider::class,
            TablesServiceProvider::class,
            WidgetsServiceProvider::class,
            FilamentServiceProvider::class,
        ];
    }

    /** @return list<class-string<ServiceProvider>> */
    private static function authAndMediaVendorProviders(): array
    {
        return [
            VaulterServiceProvider::class,
            VaulterMediaServiceProvider::class,
            CoreMediaServiceProvider::class,
            PanelsServiceProvider::class,
            AdminKitServiceProvider::class,
            PackmanFilamentServiceProvider::class,
            AzGuardServiceProvider::class,
            AuditServiceProvider::class,
            ScopesServiceProvider::class,
            AzGuardFilamentServiceProvider::class,
        ];
    }

    private static function cmsComposition(Edition $edition): Composition
    {
        return new Composition(
            name: $edition->value,
            modules: [
                'flexcms/foundation',
                'flexcms/schema',
                'flexcms/access',
                'flexcms/operations',
                'flexcms/panels',
                'flexcms/admin-kit',
                'flexcms/dam',
                'flexcms/tools',
                'flexcms/scheduler',
                'flexcms/notifications',
                'flexcms/workflow',
                'flexcms/identity',
                'flexcms/trust',
                'flexcms/setup',
                'flexcms/system',
                'flexcms/extensions',
                'flexcms/site',
                'flexcms/blocks',
                'flexcms/render',
                'flexcms/media',
                'flexcms/content',
                'flexcms/publication',
                'flexcms/seo',
                'flexcms/forms',
                'flexcms/bundle',
            ],
            providers: [
                ...self::uiProviders(),
                CoreServiceProvider::class,
                ModulesServiceProvider::class,
                SchemaServiceProvider::class,
                AccessServiceProvider::class,
                OperationsServiceProvider::class,
                ToolsServiceProvider::class,
                SchedulerServiceProvider::class,
                NotificationsServiceProvider::class,
                WorkflowServiceProvider::class,
                ...self::authAndMediaVendorProviders(),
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
                ExtensionsProfileProvider::class,
                ExtensionsServiceProvider::class,
            ],
            optionalCapabilities: Capability::forEdition($edition),
        );
    }

    public static function forEdition(Edition $edition): Composition
    {
        return match ($edition) {
            Edition::PlatformCore => new Composition(
                name: Edition::PlatformCore->value,
                modules: [
                    'flexcms/foundation',
                    'flexcms/schema',
                    'flexcms/access',
                    'flexcms/operations',
                    'flexcms/runtime',
                    'flexcms/panels',
                    'flexcms/admin-kit',
                    'flexcms/dam',
                ],
                providers: [
                    ...self::uiProviders(),
                    CoreServiceProvider::class,
                    ModulesServiceProvider::class,
                    SchemaServiceProvider::class,
                    AccessServiceProvider::class,
                    OperationsServiceProvider::class,
                    RuntimeServiceProvider::class,
                    ...self::authAndMediaVendorProviders(),
                ],
                optionalCapabilities: Capability::forEdition($edition),
            ),
            Edition::Cms => self::cmsComposition(Edition::Cms),
            Edition::Agency => self::cmsComposition(Edition::Agency),
        };
    }

    private static function optional(Capability $capability): Composition
    {
        $providers = match ($capability) {
            Capability::Chat => [ChatServiceProvider::class],
            Capability::CustomFields => [CustomFieldsServiceProvider::class],
            Capability::ImportExport => [ImportExportServiceProvider::class],
            Capability::Intl => [IntlServiceProvider::class, IntlDeferredServiceProvider::class],
            Capability::Notifications => [NotificationsServiceProvider::class],
            Capability::Runtime => [RuntimeServiceProvider::class],
            Capability::Scheduler => [SchedulerServiceProvider::class],
            Capability::Search => [SearchServiceProvider::class],
            Capability::Tenancy => [TenancyServiceProvider::class],
            Capability::Tools => [ToolsServiceProvider::class],
            Capability::Webhooks => [WebhooksServiceProvider::class],
            Capability::Workflow => [WorkflowServiceProvider::class],
        };

        return new Composition($capability->value, ['flexcms/'.$capability->value], $providers);
    }

    /** @return list<Composition> */
    public static function all(): array
    {
        return [
            ...array_map(self::forEdition(...), Edition::cases()),
            ...array_map(self::optional(...), Capability::cases()),
        ];
    }

    /** @return list<class-string<ServiceProvider>> */
    public static function providersFor(Edition $edition, Capability ...$capabilities): array
    {
        $providers = self::forEdition($edition)->activeProviders();
        foreach ($capabilities as $capability) {
            if (! $capability->availableFor($edition)) {
                throw new InvalidArgumentException("{$capability->value} is not optional for {$edition->value}.");
            }
            array_push($providers, ...self::optional($capability)->activeProviders());
        }

        $deduped = array_values(array_unique($providers));
        // The bridge needs both modules. A platform-only Search installation has no CMS projections.
        if (in_array(PublicationServiceProvider::class, $deduped, true)
            && in_array(SearchServiceProvider::class, $deduped, true)) {
            $deduped[] = PublishedSearchServiceProvider::class;
        }

        if (in_array(IdentityServiceProvider::class, $deduped, true)
            && in_array(TenancyServiceProvider::class, $deduped, true)) {
            $deduped[] = AccountAuthorizationServiceProvider::class;
        }

        return $deduped;
    }

    /** @return list<class-string<ServiceProvider>> */
    public static function providersForBootstrap(): array
    {
        $manifest = EditionManifest::read(dirname(__DIR__, 2).'/edition.json');

        return self::providersFor($manifest->edition, ...$manifest->enabledCapabilities);
    }
}
