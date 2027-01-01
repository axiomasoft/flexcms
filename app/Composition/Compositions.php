<?php

declare(strict_types=1);

namespace App\Composition;

use App\Composition\Search\PublishedSearchServiceProvider;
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
                ExtensionsServiceProvider::class,
            ],
            optionalCapabilities: [
                'webhooks',
                'search',
                'custom-fields',
                'import-export',
                'intl',
                'chat',
                'tenancy',
            ],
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
                optionalCapabilities: [
                    'custom-fields',
                    'import-export',
                    'intl',
                    'notifications',
                    'scheduler',
                    'search',
                    'tenancy',
                    'tools',
                    'webhooks',
                    'workflow',
                ],
            ),
            Edition::Cms => self::cmsComposition(Edition::Cms),
            Edition::Agency => self::cmsComposition(Edition::Agency),
        };
    }

    /** @return array<string, Composition> */
    public static function optionalCapabilities(): array
    {
        /** @var class-string<ServiceProvider> $tenancyProvider */
        $tenancyProvider = 'Flex\\Tenancy\\TenancyServiceProvider';

        return [
            'webhooks' => new Composition('webhooks', ['flexcms/webhooks'], [WebhooksServiceProvider::class]),
            'search' => new Composition('search', ['flexcms/search'], [SearchServiceProvider::class]),
            'custom-fields' => new Composition('custom-fields', ['flexcms/custom-fields'], [CustomFieldsServiceProvider::class]),
            'import-export' => new Composition('import-export', ['flexcms/import-export'], [ImportExportServiceProvider::class]),
            'intl' => new Composition('intl', ['flexcms/intl'], [IntlServiceProvider::class]),
            'chat' => new Composition('chat', ['flexcms/chat'], [ChatServiceProvider::class]),
            'tenancy' => new Composition('tenancy', ['flexcms/tenancy'], [$tenancyProvider]),
        ];
    }

    /** @return list<Composition> */
    public static function all(): array
    {
        return [
            self::forEdition(Edition::PlatformCore),
            self::forEdition(Edition::Cms),
            self::forEdition(Edition::Agency),
            ...array_values(self::optionalCapabilities()),
        ];
    }

    /**
     * @param  list<string>  $capabilities
     * @return list<class-string<ServiceProvider>>
     */
    public static function providersFor(Edition $edition, array $capabilities = []): array
    {
        $providers = self::forEdition($edition)->providers;
        $optional = self::optionalCapabilities();

        foreach ($capabilities as $capability) {
            if (! isset($optional[$capability])) {
                throw new InvalidArgumentException("Unknown optional capability: {$capability}");
            }
            array_push($providers, ...$optional[$capability]->providers);
        }

        $deduped = [];
        foreach ($providers as $provider) {
            if (! in_array($provider, $deduped, true) && class_exists($provider)) {
                $deduped[] = $provider;
            }
        }

        // The bridge needs both modules. A platform-only Search installation has no CMS projections.
        if (in_array(PublicationServiceProvider::class, $deduped, true)
            && in_array(SearchServiceProvider::class, $deduped, true)) {
            $deduped[] = PublishedSearchServiceProvider::class;
        }

        return $deduped;
    }

    /**
     * Providers booted by the monorepo root `bootstrap/providers.php`.
     * Includes `chat` and `RuntimeServiceProvider` when present so full-monorepo tests keep
     * exercising runtime isolation; stripped edition archives omit absent classes automatically.
     *
     * @return list<class-string<ServiceProvider>>
     */
    public static function providersForBootstrap(): array
    {
        $providers = self::providersFor(Edition::Cms, ['chat']);

        if (class_exists(RuntimeServiceProvider::class) && ! in_array(RuntimeServiceProvider::class, $providers, true)) {
            $pos = array_search(OperationsServiceProvider::class, $providers, true);
            if ($pos !== false) {
                array_splice($providers, $pos + 1, 0, [RuntimeServiceProvider::class]);
            } else {
                $providers[] = RuntimeServiceProvider::class;
            }
        }

        return $providers;
    }
}
