<?php

declare(strict_types=1);

namespace App\Bridge\Admin;

use App\Providers\Filament\AdminPanelProvider;
use Filament\Panel;

/**
 * Compatibility delegator forwarding host panel configuration to
 * {@see AdminPanelProvider::configurePanel()} and binding optional module wiring.
 */
final class SitePanel
{
    public static function configure(Panel $panel): Panel
    {
        if (isset(app(\App\Bridge\Boot\ProfileBootPlan::class)->schemaModules['flexcms/content'])
            && app()->getProvider(\FlexCMS\Content\ContentServiceProvider::class) === null) {
            app()->register(\FlexCMS\Content\ContentServiceProvider::class);
        }

        if (class_exists(\FlexCMS\Content\Editing\PageMetadataInput::class)
            && class_exists(\FlexCMS\Publication\Routes\CompileRoutes::class)) {
            app()->bind(\FlexCMS\Content\Editing\PageMetadataInput::class, static function () {
                return new \FlexCMS\Content\Editing\PageMetadataInput(static function (string $slug): string {
                    try {
                        return \FlexCMS\Publication\Routes\CompileRoutes::normalizeCmsSegment($slug);
                    } catch (\FlexCMS\Publication\Exceptions\PublicationException $error) {
                        throw new \FlexCMS\Content\Exceptions\ContentException('invalid_slug', 422, $error->getMessage());
                    }
                });
            });
        }

        if (is_dir(base_path('packages/extensions/src'))
            && app()->getProvider(\FlexCMS\Extensions\ExtensionsServiceProvider::class) === null) {
            app()->register(\FlexCMS\Extensions\ExtensionsServiceProvider::class);
        }

        if (isset(app(\App\Bridge\Boot\ProfileBootPlan::class)->schemaModules['flexcms/forms'])
            && app()->getProvider(\FlexCMS\Forms\FormsServiceProvider::class) === null) {
            app()->register(\FlexCMS\Forms\FormsServiceProvider::class);
        }

        return AdminPanelProvider::configurePanel($panel);
    }
}
