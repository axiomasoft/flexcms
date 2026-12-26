<?php

declare(strict_types=1);

namespace App\Bridge\Admin;

use App\Bridge\Boot\ProfileBootPlan;
use App\Providers\Filament\AdminPanelProvider;
use Filament\Panel;
use FlexCMS\Content\ContentServiceProvider;
use FlexCMS\Content\Editing\PageMetadataInput;
use FlexCMS\Content\Exceptions\ContentException;
use FlexCMS\Extensions\ExtensionsServiceProvider;
use FlexCMS\Forms\FormsServiceProvider;
use FlexCMS\Publication\Exceptions\PublicationException;
use FlexCMS\Publication\Routes\CompileRoutes;

/**
 * Compatibility delegator forwarding host panel configuration to
 * {@see AdminPanelProvider::configurePanel()} and binding optional module wiring.
 */
final class SitePanel
{
    public static function configure(Panel $panel): Panel
    {
        if (isset(app(ProfileBootPlan::class)->schemaModules['flexcms/content'])
            && app()->getProvider(ContentServiceProvider::class) === null) {
            app()->register(ContentServiceProvider::class);
        }

        if (class_exists(PageMetadataInput::class)
            && class_exists(CompileRoutes::class)) {
            app()->bind(PageMetadataInput::class, static function (): PageMetadataInput {
                return new PageMetadataInput(static function (string $slug): string {
                    try {
                        return CompileRoutes::normalizeCmsSegment($slug);
                    } catch (PublicationException $error) {
                        throw new ContentException('invalid_slug', 422, $error->getMessage(), previous: $error);
                    }
                });
            });
        }

        if (is_dir(base_path('packages/extensions/src'))
            && app()->getProvider(ExtensionsServiceProvider::class) === null) {
            app()->register(ExtensionsServiceProvider::class);
        }

        if (isset(app(ProfileBootPlan::class)->schemaModules['flexcms/forms'])
            && app()->getProvider(FormsServiceProvider::class) === null) {
            app()->register(FormsServiceProvider::class);
        }

        return AdminPanelProvider::configurePanel($panel);
    }
}
